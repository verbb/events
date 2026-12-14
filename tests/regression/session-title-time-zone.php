<?php

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// A session's stored title (the default `{dateSummary}`) must show its dates in the system time zone, whoever saves it.
// Craft switches CP requests to the user's preferred time zone, which is simulated here by switching the app and
// formatter time zones, as Craft does when it starts a CP request.

$appPath = getenv('VERBB_TEST_APP');
$database = getenv('VERBB_TEST_DISPOSABLE_DATABASE');

if (!$appPath || !$database) {
    throw new RuntimeException('Set VERBB_TEST_APP and VERBB_TEST_DISPOSABLE_DATABASE to a disposable, populated Craft installation.');
}

$_SERVER['SCRIPT_FILENAME'] = $appPath . '/web/index.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_PORT'] = 80;
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';

require $appPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';

$checks = 0;
$check = static function(bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'An explicitly named disposable database is required.');
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};

$systemTimeZone = $app->getTimeZone();
$userTimeZone = $systemTimeZone === 'Pacific/Auckland' ? 'Europe/London' : 'Pacific/Auckland';
// What Craft does for a CP request by a user with a Time Zone preference.
$useTimeZone = static function(string $timeZone) use ($app): void {
    $app->setTimeZone($timeZone);
    $app->getFormatter()->timeZone = $timeZone;
};
$storedTitle = static fn(Session $session): string => (string)(new craft\db\Query())->select('title')->from(craft\db\Table::ELEMENTS_SITES)->where(['elementId' => $session->id, 'siteId' => $session->siteId])->scalar();
$inSystemTimeZone = new DateTimeZone($systemTimeZone);
$userMidnight = (new DateTime('2027-01-21 00:00', new DateTimeZone($userTimeZone)))->setTimezone($inSystemTimeZone);
// [start, end, whether the title leaves out the end date]. The end date is left out when the session ends on the same
// day or at the midnight that ends it, both in the system time zone.
$cases = [
    'a late session on the next day in the user’s time zone' => [new DateTime('2027-01-10 23:00', $inSystemTimeZone), new DateTime('2027-01-10 23:30', $inSystemTimeZone), true],
    'a session ending at midnight' => [new DateTime('2027-01-15 20:00', $inSystemTimeZone), new DateTime('2027-01-16 00:00', $inSystemTimeZone), true],
    'an overnight session ending at midnight only in the user’s time zone' => [(clone $userMidnight)->modify('-15 hours'), $userMidnight, false],
];
$failures = [];
$transaction = $app->db->beginTransaction();

try {
    $event = new Event(['title' => 'Session title time zone', 'typeId' => $type->id, 'siteId' => $siteId]);
    $save($event);
    $expected = [];
    $sessions = [];

    foreach ($cases as $name => [$start, $end, $withoutEndDate]) {
        $formatter = $app->getFormatter();
        $check(($formatter->asDate($start, 'short') === $formatter->asDate($end, 'short')) === ($name === array_key_first($cases)), "Fixture: only the first session starts and ends on one day ($name).");
        $expected[$name] = implode(' ', array_filter([$formatter->asDate($start, 'short'), $formatter->asTime($start, 'short'), '—', $withoutEndDate ? null : $formatter->asDate($end, 'short'), $formatter->asTime($end, 'short')]));

        // Saved by a user whose preferred time zone differs from the system's, as posted and loaded dates are in it.
        $useTimeZone($userTimeZone);
        $inUserTimeZone = new DateTimeZone($userTimeZone);
        $session = $sessions[$name] = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => (clone $start)->setTimezone($inUserTimeZone), 'endDate' => (clone $end)->setTimezone($inUserTimeZone)]);
        $save($session);
        $check($app->getTimeZone() === $userTimeZone && $app->getFormatter()->timeZone === $userTimeZone, 'Saving a session leaves the request’s time zone as it was.');
        $title = $storedTitle($session);

        // Saved again from the system time zone (console, queue or front end).
        $useTimeZone($systemTimeZone);
        $save(Session::find()->id($session->id)->siteId($siteId)->status(null)->one());
        $systemTitle = $storedTitle($session);

        if ($title !== $expected[$name] || $session->title !== $title || $systemTitle !== $expected[$name]) {
            $failures[] = "$name: expected “{$expected[$name]}”, got “{$title}” when saved in $userTimeZone and “{$systemTitle}” when saved in $systemTimeZone";
        } else {
            $checks += 3;
        }
    }

    $check(!$failures, "Session titles show the system time zone, whoever saves them.\n- " . implode("\n- ", $failures));

    // The ticket title built from it shows the same time.
    $useTimeZone($userTimeZone);
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'General Admission', 'price' => 10, 'capacity' => 10]));
    $event->updateTickets();

    foreach ($sessions as $name => $session) {
        $ticket = Ticket::find()->sessionId($session->id)->status(null)->one();
        $check($ticket !== null && str_ends_with((string)$ticket->title, $expected[$name]), "The ticket title shows the session’s time in the system time zone ($name): " . ($ticket?->title ?? 'no ticket'));
    }
} finally {
    $useTimeZone($systemTimeZone);

    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks session title time zone checks on PHP " . PHP_VERSION . ".\n";
