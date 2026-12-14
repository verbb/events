<?php

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;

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
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$storedIcsTimezone = $type->icsTimezone;

// The DTSTART and DTEND lines of each VEVENT, without the calendar's VTIMEZONE block.
$eventDates = static function(string $ics): array {
    preg_match_all('/^BEGIN:VEVENT.*?^END:VEVENT/ms', $ics, $events);
    preg_match_all('/^(DTSTART|DTEND)\b.*$/m', implode("\n", $events[0]), $lines);

    return array_map('trim', $lines[0]);
};

$transaction = $app->db->beginTransaction();

try {
    // A session at 10:00–12:00 in a zone other than UTC, so floating and absolute times differ.
    $zone = new DateTimeZone('America/New_York');
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'ICS time zone regression', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('2027-03-10 10:00', $zone), 'endDate' => new DateTime('2027-03-10 12:00', $zone)]);
    $save($session);
    $event = Event::find()->id($event->id)->one();
    $session = Session::find()->id($session->id)->one();
    $expected = ['DTSTART:20270310T150000Z', 'DTEND:20270310T170000Z'];

    foreach ([null, 'Europe/London', 'Australia/Sydney'] as $icsTimezone) {
        $label = $icsTimezone ? "forced ICS time zone $icsTimezone" : 'no forced ICS time zone';
        $type->icsTimezone = $icsTimezone;
        $session = Session::find()->id($session->id)->one();
        $sessionStart = $session->startDate->format('Y-m-d H:i e');

        $check($eventDates(Events::$plugin->getIcs()->getCalendar([$session])) === $expected, "Session ICS dates must be absolute UTC times ($label): " . implode(', ', $eventDates(Events::$plugin->getIcs()->getCalendar([$session]))));
        $check($eventDates(Events::$plugin->getIcs()->getCalendar([$event])) === $expected, "Event ICS dates must be absolute UTC times ($label).");
        $check($session->startDate->format('Y-m-d H:i e') === $sessionStart, "Exporting must not change the session’s own start date ($label): $sessionStart became " . $session->startDate->format('Y-m-d H:i e'));
    }
} finally {
    $type->icsTimezone = $storedIcsTimezone;
    $transaction->rollBack();
}

echo "ICS time zone regression checks passed: $checks\n";
