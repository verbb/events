<?php

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use yii\log\Logger;

// A calendar feed looks up which of its events are all-day together, so the number of queries doesn't grow with the feed.
// Each event's entry is the same as when it's exported by itself. Uses a second site for the event type when there is one.
// Fixtures roll back.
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
$_SERVER['HTTP_ACCEPT'] = 'application/json';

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
$siteIds = array_map('intval', array_keys($type->getSiteSettings()));
$siteId = $siteIds[0];
$app->sites->setCurrentSite($siteId);
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$ics = Events::$plugin->getIcs();

// The dates of each entry in a calendar
$dates = static function(string $calendar): array {
    preg_match_all('/^BEGIN:VEVENT.*?^END:VEVENT/ms', $calendar, $entries);

    return array_map(static function(string $entry): string {
        preg_match_all('/^(?:DTSTART|DTEND)\b.*$/m', $entry, $lines);

        return implode(' ', array_map('trim', $lines[0]));
    }, $entries[0]);
};

// Builds a calendar, and returns it with the queries it took
$build = static function(array $elements) use ($app, $ics): array {
    $logger = Yii::getLogger();
    $logger->flushInterval = PHP_INT_MAX;
    $logger->messages = [];
    $app->db->enableProfiling = $app->db->enableLogging = true;
    $calendar = $ics->getCalendar($elements);
    $app->db->enableProfiling = $app->db->enableLogging = false;
    $queries = array_filter($logger->messages, static fn($message) => $message[1] === Logger::LEVEL_PROFILE_BEGIN && $message[2] === 'yii\db\Command::query');
    $logger->messages = [];

    return [$calendar, count($queries)];
};
$descriptionHandle = $type->icsDescriptionFieldHandle;
$locationHandle = $type->icsLocationFieldHandle;
$transaction = $app->db->beginTransaction();

try {
    // Fields for the description or location could add queries of their own
    $type->icsDescriptionFieldHandle = $type->icsLocationFieldHandle = null;

    // Creates an event from sessions of [start, end, all-day, enabled]
    $create = static function(string $title, array $sessions) use ($type, $siteId, $save): Event {
        $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-1 day')]);
        $save($event);

        foreach ($sessions as [$start, $end, $allDay, $enabled]) {
            $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'allDay' => $allDay, 'enabled' => $enabled, 'startDate' => new DateTime($start), 'endDate' => new DateTime($end)]));
        }

        return $event;
    };
    $day = ['2031-03-10 00:00', '2031-03-10 00:00', true, true];
    $nextDay = ['2031-03-11 00:00', '2031-03-12 00:00', true, true];
    $timed = ['2031-03-09 10:00', '2031-03-09 12:00', false, true];
    $fixtures = [
        'all-day' => $create('All-day', [$day]),
        'timed' => $create('Timed', [$timed]),
        'two all-day sessions' => $create('Two all-day', [$day, $nextDay]),
        'both kinds' => $create('Both kinds', [$timed, $day, $nextDay]),
        'a disabled timed session' => $create('Disabled timed', [$day, ['2031-03-09 10:00', '2031-03-09 12:00', false, false]]),
        'a disabled all-day session' => $create('Disabled all-day', [$timed, ['2031-03-20 00:00', '2031-03-20 00:00', true, false]]),
        'no sessions' => $create('None', []),
    ];
    $trashed = $create('Trashed timed', [$day, $timed]);
    $app->elements->deleteElement(Session::find()->eventId($trashed->id)->status(null)->startDate('< 2031-03-10')->one());
    $fixtures['a trashed timed session'] = $trashed;
    $ids = array_map(static fn(Event $event) => $event->id, $fixtures);
    $load = static fn(array $ids, mixed $sites = null) => Event::find()->id($ids)->siteId($sites ?? $siteId)->endDate(null)->orderBy(['elements.id' => SORT_ASC, 'elements_sites.siteId' => SORT_ASC])->all();
    $events = $load($ids);
    $check(count($events) === count($fixtures), 'Every fixture event is live.');

    // Each entry matches the event's own export
    [$feed, $queries] = $build($events);
    $alone = array_merge(...array_map(static fn(Event $event) => $dates($ics->getCalendar([$event])), $events));
    $check($dates($feed) === $alone, 'A feed has the same dates as each event’s own export: ' . json_encode([$dates($feed), $alone]));
    $entries = array_combine(array_diff(array_keys($fixtures), ['no sessions']), $dates($feed));
    $isAllDay = array_map(static fn(string $entry) => str_contains($entry, 'VALUE=DATE'), $entries);
    $check($isAllDay === [
        'all-day' => true,
        'timed' => false,
        'two all-day sessions' => true,
        'both kinds' => false,
        'a disabled timed session' => true,
        'a disabled all-day session' => false,
        'a trashed timed session' => true,
    ], 'The right events are all-day in a feed: ' . json_encode($isAllDay));
    $check($entries['two all-day sessions'] === 'DTSTART;VALUE=DATE:20310310 DTEND;VALUE=DATE:20310313', 'An all-day event runs from its first day to its last: ' . $entries['two all-day sessions']);

    foreach ($events as $event) {
        $name = array_search($event->id, $ids, true);
        $check($event->getIcsEvent()?->isAllDay() === ($isAllDay[$name] ?? null), "getIcsEvent() agrees with the feed for the event with $name.");
    }

    // The number of queries doesn't grow with the feed
    [, $twoQueries] = $build(array_slice($events, 0, 2));
    $check($queries === $twoQueries, 'A feed of ' . count($events) . " events takes $queries queries, and one of two takes $twoQueries.");

    // A feed can mix events and sessions
    $session = Session::find()->eventId($ids['two all-day sessions'])->startDate('2031-03-10')->one();
    [$feed] = $build([$events[1], $session, $events[0]]);
    $check($dates($feed) === [$entries['timed'], 'DTSTART;VALUE=DATE:20310310 DTEND;VALUE=DATE:20310311', $entries['all-day']], 'A feed can mix events and sessions: ' . json_encode($dates($feed)));
    [$feed, $noQueries] = $build([]);
    $check($dates($feed) === [] && $noQueries === 0, 'An empty feed has no entries and runs no queries.');

    // A change is picked up by the next export, in the same process
    $save(new Session(['primaryOwner' => $fixtures['all-day'], 'owner' => $fixtures['all-day'], 'siteId' => $siteId, 'allDay' => false, 'startDate' => new DateTime('2031-03-10 10:00'), 'endDate' => new DateTime('2031-03-10 12:00')]));
    $event = $load([$ids['all-day']])[0];
    $check($event->getIcsEvent()->isAllDay() === false && !str_contains($dates($ics->getCalendar([$event]))[0], 'VALUE=DATE'), 'A session added after an export counts in the next one.');

    // The same event on two sites, with a session that's only disabled on the second
    if (isset($siteIds[1])) {
        $event = $create('Two sites', [$day, $timed]);
        $session = Session::find()->eventId($event->id)->startDate('< 2031-03-10')->siteId($siteIds[1])->status(null)->one();
        $check($session !== null, 'The session is on the second site.');
        $session->setEnabledForSite(false);
        $save($session);
        $events = $load([$event->id, $ids['timed'], $ids['two all-day sessions']], array_slice($siteIds, 0, 2));
        $check(count($events) === 6, 'The events load from both sites.');
        [$feed] = $build($events);
        $alone = array_merge(...array_map(static fn(Event $event) => $dates($ics->getCalendar([$event])), $events));
        $check($dates($feed) === $alone, 'A feed for two sites has the same dates as each event’s own export: ' . json_encode([$dates($feed), $alone]));
    }
} finally {
    $type->icsDescriptionFieldHandle = $descriptionHandle;
    $type->icsLocationFieldHandle = $locationHandle;

    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks ICS feed query checks on PHP " . PHP_VERSION . ".\n";
