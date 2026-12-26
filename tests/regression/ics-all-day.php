<?php

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;

// All Day sessions export as all-day ICS entries (date values, with the exclusive end date RFC 5545 uses), and their
// date summary and default title show dates without times. Stored dates and timed sessions are unchanged. Needs a
// disposable application with an event type and the America/Los_Angeles system time zone. Fixtures roll back.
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
$failures = [];
$check = static function(bool $condition, string $message) use (&$checks, &$failures): void {
    $checks++;
    if (!$condition) {
        $failures[] = $message;
    }
};
$require = static function(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$require($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'An explicitly named disposable database is required.');
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$require($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$systemTimeZone = $app->getTimeZone();
$require($systemTimeZone === 'America/Los_Angeles', 'The fixtures assume the America/Los_Angeles system time zone, not ' . $systemTimeZone . '.');
$inSystemTimeZone = new DateTimeZone($systemTimeZone);
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
// The DTSTART and DTEND lines of each VEVENT, without the calendar's VTIMEZONE block.
$eventDates = static function(string $ics): array {
    preg_match_all('/^BEGIN:VEVENT.*?^END:VEVENT/ms', $ics, $events);
    preg_match_all('/^(DTSTART|DTEND)\b.*$/m', implode("\n", $events[0]), $lines);

    return array_map('trim', $lines[0]);
};
$useTimeZone = static function(string $timeZone) use ($app): void {
    $app->setTimeZone($timeZone);
    $app->getFormatter()->timeZone = $timeZone;
};
$date = static fn(string $value) => $app->getFormatter()->asDate(new DateTime($value, $inSystemTimeZone), 'short');
$time = static fn(string $value) => $app->getFormatter()->asTime(new DateTime($value, $inSystemTimeZone), 'short');
$storedTitleFormat = $type->sessionTitleFormat;
$storedIcsTimezone = $type->icsTimezone;
$transaction = $app->db->beginTransaction();

try {
    $type->sessionTitleFormat = '{dateSummary}';
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'ICS all day', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $create = static function(string $start, string $end, bool $allDay, ?Event $owner = null, bool $enabled = true) use ($event, $siteId, $save, $inSystemTimeZone): Session {
        $owner ??= $event;
        $session = new Session(['primaryOwner' => $owner, 'owner' => $owner, 'siteId' => $siteId, 'allDay' => $allDay, 'enabled' => $enabled, 'startDate' => new DateTime($start, $inSystemTimeZone), 'endDate' => new DateTime($end, $inSystemTimeZone)]);
        $save($session);

        return Session::find()->id($session->id)->status(null)->one();
    };
    $ics = static fn(Session $session) => $eventDates(Events::$plugin->getIcs()->getCalendar([$session]));

    // What the docs' All Day workflow stores: the dates with no times, so midnight to midnight.
    $oneDay = $create('2027-03-10 00:00', '2027-03-10 00:00', true);
    $check($ics($oneDay) === ['DTSTART;VALUE=DATE:20270310', 'DTEND;VALUE=DATE:20270311'], 'A one-day All Day session exports as one all-day date: ' . json_encode($ics($oneDay)));
    $check($oneDay->getDateSummary() === $date('2027-03-10'), 'A one-day All Day session’s summary is its date: ' . $oneDay->getDateSummary());
    $check($oneDay->title === $date('2027-03-10'), 'A one-day All Day session’s default title is its date: ' . $oneDay->title);
    $check($oneDay->getIcsEvent()?->isAllDay() === true, 'getIcsEvent() marks an All Day session as all-day for custom exports.');
    $check($oneDay->startDate->format('Y-m-d H:i') === '2027-03-10 00:00' && $oneDay->endDate->format('Y-m-d H:i') === '2027-03-10 00:00', 'Exporting doesn’t change the stored dates: ' . $oneDay->startDate->format('c') . ' ' . $oneDay->endDate->format('c'));

    // Two dates picked: the last day is included, and the ICS end date is the day after it.
    $twoDays = $create('2027-03-10 00:00', '2027-03-11 00:00', true);
    $check($ics($twoDays) === ['DTSTART;VALUE=DATE:20270310', 'DTEND;VALUE=DATE:20270312'], 'A two-day All Day session exports both days: ' . json_encode($ics($twoDays)));
    $check($twoDays->getDateSummary() === $date('2027-03-10') . ' — ' . $date('2027-03-11'), 'A two-day All Day session’s summary shows both dates: ' . $twoDays->getDateSummary());
    $check($twoDays->title !== $oneDay->title, 'One-day and two-day All Day sessions get different titles.');

    // All Day with times typed, as the CP saves them while #185 is open.
    $typed = $create('2027-03-10 09:00', '2027-03-10 17:00', true);
    $check($ics($typed) === ['DTSTART;VALUE=DATE:20270310', 'DTEND;VALUE=DATE:20270311'], 'An All Day session with times exports as an all-day date: ' . json_encode($ics($typed)));
    $check($typed->getDateSummary() === $date('2027-03-10'), 'An All Day session with times has a date-only summary: ' . $typed->getDateSummary());

    // The forced ICS time zone doesn't move the dates.
    foreach (['Australia/Sydney', 'Pacific/Honolulu'] as $icsTimezone) {
        $type->icsTimezone = $icsTimezone;
        $session = Session::find()->id($oneDay->id)->status(null)->one();
        $check($ics($session) === ['DTSTART;VALUE=DATE:20270310', 'DTEND;VALUE=DATE:20270311'], "A forced ICS time zone ($icsTimezone) keeps the all-day dates: " . json_encode($ics($session)));
    }

    $type->icsTimezone = $storedIcsTimezone;

    // Downloaded by someone whose requests use another time zone (a CP user's preference): the same dates.
    $useTimeZone('Australia/Sydney');

    try {
        $session = Session::find()->id($oneDay->id)->status(null)->one();
        $check($ics($session) === ['DTSTART;VALUE=DATE:20270310', 'DTEND;VALUE=DATE:20270311'], 'The all-day dates don’t follow the request’s time zone: ' . json_encode($ics($session)));
    } finally {
        $useTimeZone($systemTimeZone);
    }

    // Timed sessions are unchanged: UTC times and a summary with times.
    $timed = $create('2027-03-10 10:00', '2027-03-10 12:00', false);
    $check($ics($timed) === ['DTSTART:20270310T180000Z', 'DTEND:20270310T200000Z'], 'A timed session still exports UTC times: ' . json_encode($ics($timed)));
    $check($timed->getDateSummary() === $date('2027-03-10') . ' ' . $time('2027-03-10 10:00') . ' — ' . $time('2027-03-10 12:00'), 'A timed session’s summary keeps its times: ' . $timed->getDateSummary());
    $check($timed->getIcsEvent()?->isAllDay() === false, 'A timed session isn’t marked all-day.');

    // A feed with both kinds keeps each one's format.
    $feed = $eventDates(Events::$plugin->getIcs()->getCalendar([$oneDay, $timed]));
    $check($feed === ['DTSTART;VALUE=DATE:20270310', 'DTEND;VALUE=DATE:20270311', 'DTSTART:20270310T180000Z', 'DTEND:20270310T200000Z'], 'A feed keeps all-day and timed entries apart: ' . json_encode($feed));

    // Event-level exports: an event is all-day when every enabled session is, from its first day to its last.
    $newEvent = static function(string $title) use ($type, $siteId, $save): Event {
        $owner = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-1 day')]);
        $save($owner);

        return $owner;
    };
    $eventIcs = static fn(Event $owner) => $eventDates(Events::$plugin->getIcs()->getCalendar([Event::find()->id($owner->id)->one()]));
    $allDayEvent = $newEvent('ICS all-day event');
    $create('2027-03-10 00:00', '2027-03-10 00:00', true, $allDayEvent);
    $create('2027-03-11 00:00', '2027-03-12 00:00', true, $allDayEvent);
    $check($eventIcs($allDayEvent) === ['DTSTART;VALUE=DATE:20270310', 'DTEND;VALUE=DATE:20270313'], 'An event whose sessions are all all-day exports as all-day, first day to last: ' . json_encode($eventIcs($allDayEvent)));
    $check(Event::find()->id($allDayEvent->id)->one()->getIcsEvent()?->isAllDay() === true, 'getIcsEvent() marks such an event as all-day.');

    // A disabled timed session isn't one of the event's dates, so it doesn't count.
    $create('2027-03-09 10:00', '2027-03-09 12:00', false, $allDayEvent, false);
    $check($eventIcs($allDayEvent) === ['DTSTART;VALUE=DATE:20270310', 'DTEND;VALUE=DATE:20270313'], 'A disabled timed session doesn’t stop an event being all-day: ' . json_encode($eventIcs($allDayEvent)));

    $mixedEvent = $newEvent('ICS mixed event');
    $create('2027-03-10 00:00', '2027-03-10 00:00', true, $mixedEvent);
    $create('2027-03-11 10:00', '2027-03-11 12:00', false, $mixedEvent);
    $check($eventIcs($mixedEvent) === ['DTSTART:20270310T080000Z', 'DTEND:20270311T200000Z'], 'An event mixing all-day and timed sessions stays timed: ' . json_encode($eventIcs($mixedEvent)));
    $check(Event::find()->id($mixedEvent->id)->one()->getIcsEvent()?->isAllDay() === false, 'getIcsEvent() doesn’t mark a mixed event as all-day.');

    // When its last session is all-day, a mixed event covers that whole day. Daylight saving starts on 14 March, so the day
    // after it starts at 7am UTC rather than 8am.
    $allDayLast = $newEvent('ICS mixed event, all-day last');
    $create('2027-03-13 10:00', '2027-03-13 12:00', false, $allDayLast);
    $create('2027-03-14 00:00', '2027-03-14 00:00', true, $allDayLast);
    $expected = ['DTSTART:20270313T180000Z', 'DTEND:20270315T070000Z'];
    $check($eventIcs($allDayLast) === $expected, 'A mixed event covers its last day when that’s all-day: ' . json_encode($eventIcs($allDayLast)));
    $element = Event::find()->id($allDayLast->id)->one();
    $check($element->getIcsEvent()?->isAllDay() === false, 'It’s still a timed entry.');
    $check($element->endDate->format('Y-m-d H:i') === '2027-03-14 00:00', 'Exporting doesn’t change the event’s dates: ' . $element->endDate->format('c'));

    foreach (['Australia/Sydney', 'Pacific/Honolulu'] as $timeZone) {
        $type->icsTimezone = $timeZone;
        $check($eventIcs($allDayLast) === $expected, "A forced ICS time zone ($timeZone) keeps the end: " . json_encode($eventIcs($allDayLast)));
        $type->icsTimezone = $storedIcsTimezone;
        $useTimeZone($timeZone);

        try {
            $check($eventIcs($allDayLast) === $expected, "The end doesn’t follow the request’s time zone ($timeZone): " . json_encode($eventIcs($allDayLast)));
        } finally {
            $useTimeZone($systemTimeZone);
        }
    }

    $create('2027-03-15 00:00', '2027-03-15 00:00', true, $allDayLast, false);
    $check($eventIcs($allDayLast) === $expected, 'A disabled all-day session doesn’t count: ' . json_encode($eventIcs($allDayLast)));
    $create('2027-03-14 20:00', '2027-03-15 02:00', false, $allDayLast);
    $check($eventIcs($allDayLast) === ['DTSTART:20270313T180000Z', 'DTEND:20270315T090000Z'], 'A timed session that ends later still sets the end: ' . json_encode($eventIcs($allDayLast)));

    // An all-day session over two days, with times typed
    $typedLast = $newEvent('ICS mixed event, typed times');
    $create('2027-03-09 10:00', '2027-03-09 12:00', false, $typedLast);
    $create('2027-03-10 09:00', '2027-03-11 17:00', true, $typedLast);
    $check($eventIcs($typedLast) === ['DTSTART:20270309T180000Z', 'DTEND:20270312T080000Z'], 'An all-day session with times covers its last day too: ' . json_encode($eventIcs($typedLast)));
} finally {
    $type->sessionTitleFormat = $storedTitleFormat;
    $type->icsTimezone = $storedIcsTimezone;
    $useTimeZone($systemTimeZone);

    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

foreach ($failures as $failure) {
    echo "FAIL $failure\n";
}

if ($failures) {
    echo count($failures) . " of $checks all-day ICS checks failed on PHP " . PHP_VERSION . ".\n";
    exit(1);
}

echo "Passed $checks all-day ICS checks on PHP " . PHP_VERSION . ".\n";
