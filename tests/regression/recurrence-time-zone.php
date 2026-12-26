<?php

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\fieldlayoutelements\SessionStartDateTimeField;

// Recurring occurrences keep the session's time of day in the system time zone, whoever creates the series. Craft
// switches CP requests to the user's preferred time zone, which is simulated here as in session-title-time-zone.php.
// A time zone chosen with the session's own time zone picker wins. Needs a disposable application with an event type
// and a system time zone with daylight saving. Fixtures roll back.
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
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};

$systemTimeZone = $app->getTimeZone();
$inSystemTimeZone = new DateTimeZone($systemTimeZone);
$require($systemTimeZone === 'America/Los_Angeles', 'The fixtures assume the America/Los_Angeles system time zone, not ' . $systemTimeZone . '.');
// Sydney's daylight saving runs the other way, so Los Angeles times drift by up to two hours there.
$userTimeZone = 'Australia/Sydney';
$inUserTimeZone = new DateTimeZone($userTimeZone);
// What Craft does for a CP request by a user with a Time Zone preference.
$useTimeZone = static function(string $timeZone) use ($app): void {
    $app->setTimeZone($timeZone);
    $app->getFormatter()->timeZone = $timeZone;
};
// Every session in the series, as [start, end] in the given time zone.
$series = static function(Session $first, DateTimeZone $timeZone) use ($siteId): array {
    // The first session's group is written straight to the database after it saves.
    $groupUid = (new craft\db\Query())->select('groupUid')->from('{{%events_sessions}}')->where(['id' => $first->id])->scalar();
    if (!$groupUid) {
        return [];
    }
    $sessions = Session::find()->groupUid($groupUid)->siteId($siteId)->status(null)->orderBy(['events_sessions.startDate' => SORT_ASC])->all();
    return array_map(static fn(Session $session) => [
        (clone $session->startDate)->setTimezone($timeZone)->format('D Y-m-d H:i'),
        (clone $session->endDate)->setTimezone($timeZone)->format('D Y-m-d H:i'),
    ], $sessions);
};
// The distinct values of a format across the series, in the given time zone.
$distinct = static fn(array $rows, int $index, int $from, int $length): array => array_values(array_unique(array_map(static fn(array $row) => substr($row[$index], $from, $length), $rows)));
$create = static function(Event $event, DateTime $start, DateTime $end, array $frequencyData, array $request = []) use ($save, $siteId): Session {
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => $start, 'endDate' => $end]);
    $session->setAttributesFromRequest($request + ['frequencyData' => $frequencyData]);
    // As the CP's `fresh` param does, so the series is generated
    $session->setIsFresh();
    $save($session);
    return $session;
};
$weekly = static fn(array $days, array $end) => ['type' => 'weekly', 'weekly' => ['repeatCount' => 1, 'repeatDays' => $days, 'repeatEnd' => $end]];
$after = static fn(int $count) => ['type' => 'after', 'count' => $count];

$transaction = $app->db->beginTransaction();

try {
    $event = new Event(['title' => 'Recurrence time zone', 'typeId' => $type->id, 'siteId' => $siteId, 'postDate' => new DateTime('-1 day')]);
    $save($event);

    // Monday 4 January 2027, 10:00–11:00 in Los Angeles, which a Sydney editor sees and enters as Tuesday 05:00–06:00.
    // The series crosses US daylight saving (14 March) and Sydney's (4 April and 3 October).
    $start = new DateTime('2027-01-04 10:00', $inSystemTimeZone);
    $end = new DateTime('2027-01-04 11:00', $inSystemTimeZone);
    $inUser = static fn(DateTime $date) => (clone $date)->setTimezone($inUserTimeZone);

    // Created by the Sydney editor, who picks Tuesday because that's the day they see.
    $useTimeZone($userTimeZone);
    $first = $create($event, $inUser($start), $inUser($end), $weekly(['tuesday'], $after(40)));
    $require($app->getTimeZone() === $userTimeZone, 'Saving leaves the request’s time zone alone.');
    $rows = $series($first, $inSystemTimeZone);
    $check(count($rows) === 40, 'A weekly series of 40 is created: ' . count($rows));
    $check($distinct($rows, 0, 0, 3) === ['Mon'], 'Weekly occurrences stay on Monday in the system time zone: ' . json_encode($distinct($rows, 0, 0, 3)));
    $check($distinct($rows, 0, 15, 5) === ['10:00'] && $distinct($rows, 1, 15, 5) === ['11:00'], 'Weekly occurrences stay at 10:00–11:00 in the system time zone: ' . json_encode([$distinct($rows, 0, 15, 5), $distinct($rows, 1, 15, 5)]));
    $check(($rows[39][0] ?? null) === 'Mon 2027-10-04 10:00', 'The last weekly occurrence is Monday 4 October: ' . json_encode(end($rows)));

    // Two days a week: Tuesday and Thursday in Sydney are Monday and Wednesday in Los Angeles.
    $first = $create($event, $inUser($start), $inUser($end), $weekly(['tuesday', 'thursday'], $after(30)));
    $rows = $series($first, $inSystemTimeZone);
    $check(count($rows) === 30 && $distinct($rows, 0, 0, 3) === ['Mon', 'Wed'] && $distinct($rows, 0, 15, 5) === ['10:00'], 'Two repeat days keep their weekdays and time in the system time zone: ' . json_encode([count($rows), $distinct($rows, 0, 0, 3), $distinct($rows, 0, 15, 5)]));

    // Daily and Monthly follow the system time zone too.
    $first = $create($event, $inUser($start), $inUser($end), ['type' => 'daily', 'daily' => ['repeatCount' => 7, 'repeatEnd' => $after(30)]]);
    $rows = $series($first, $inSystemTimeZone);
    $check(count($rows) === 30 && $distinct($rows, 0, 0, 3) === ['Mon'] && $distinct($rows, 0, 15, 5) === ['10:00'], 'Daily occurrences stay at 10:00 in the system time zone: ' . json_encode([count($rows), $distinct($rows, 0, 15, 5)]));
    $first = $create($event, $inUser($start), $inUser($end), ['type' => 'monthly', 'monthly' => ['repeatCount' => 1, 'repeatDay' => 'onDate', 'repeatEnd' => $after(12)]]);
    $rows = $series($first, $inSystemTimeZone);
    $check(count($rows) === 12 && $distinct($rows, 0, 12, 2) === ['04'] && $distinct($rows, 0, 15, 5) === ['10:00'], 'Monthly occurrences stay on the 4th at 10:00 in the system time zone: ' . json_encode([count($rows), $distinct($rows, 0, 12, 2), $distinct($rows, 0, 15, 5)]));

    // An end date is the date the editor picked, as before: the Sydney editor's 2 February is Monday 1 February here.
    $first = $create($event, $inUser($start), $inUser($end), $weekly(['tuesday'], ['type' => 'until', 'date' => new DateTime('2027-02-02 00:00', $inUserTimeZone)]));
    $rows = $series($first, $inSystemTimeZone);
    $check(array_column($rows, 0) === ['Mon 2027-01-04 10:00', 'Mon 2027-01-11 10:00', 'Mon 2027-01-18 10:00', 'Mon 2027-01-25 10:00', 'Mon 2027-02-01 10:00'], 'An end date includes the occurrence on the editor’s end date: ' . json_encode(array_column($rows, 0)));

    // An editor west of the system time zone: Monday 00:30 in Los Angeles is Sunday 22:30 in Honolulu, so their Sunday
    // repeat day is Monday here, and their end date of Sunday 31 January includes Monday 1 February here.
    $useTimeZone('Pacific/Honolulu');
    $inHonolulu = new DateTimeZone('Pacific/Honolulu');
    $lateStart = new DateTime('2027-01-04 00:30', $inSystemTimeZone);
    $first = $create($event, (clone $lateStart)->setTimezone($inHonolulu), (clone $lateStart)->modify('+1 hour')->setTimezone($inHonolulu), $weekly(['sunday'], ['type' => 'until', 'date' => new DateTime('2027-01-31 00:00', $inHonolulu)]));
    $rows = $series($first, $inSystemTimeZone);
    $check(array_column($rows, 0) === ['Mon 2027-01-04 00:30', 'Mon 2027-01-11 00:30', 'Mon 2027-01-18 00:30', 'Mon 2027-01-25 00:30', 'Mon 2027-02-01 00:30'], 'A west-of-system editor’s repeat day and end date follow what they picked: ' . json_encode(array_column($rows, 0)));
    $useTimeZone($userTimeZone);

    // CP date inputs post the editor's time zone even without a time zone picker, which isn't a choice.
    $posted = static fn(DateTime $date) => ['date' => $date->format('Y-m-d'), 'time' => $date->format('H:i'), 'timezone' => $date->getTimezone()->getName()];
    $first = $create($event, $inUser($start), $inUser($end), $weekly(['tuesday'], $after(40)), ['startDate' => $posted($inUser($start)), 'endDate' => $posted($inUser($end))]);
    $rows = $series($first, $inSystemTimeZone);
    $check(count($rows) === 40 && $distinct($rows, 0, 0, 3) === ['Mon'] && $distinct($rows, 0, 15, 5) === ['10:00'], 'A CP post without a time zone picker repeats in the system time zone: ' . json_encode([count($rows), $distinct($rows, 0, 15, 5)]));

    // A time zone chosen with the start date's own picker wins. Craft converts the posted date to the editor's time zone.
    $startDateField = $first->getFieldLayout()?->getFirstElementByType(SessionStartDateTimeField::class);
    $require($startDateField !== null, 'The session field layout must have a start date field.');
    $inLondon = new DateTimeZone('Europe/London');
    $londonStart = new DateTime('2027-01-04 10:00', $inLondon);
    $londonEnd = new DateTime('2027-01-04 11:00', $inLondon);

    try {
        $startDateField->showTimeZone = true;
        $first = $create($event, $inUser($londonStart), $inUser($londonEnd), $weekly(['monday'], $after(20)), ['startDate' => $posted($londonStart), 'endDate' => $posted($londonEnd)]);

        // Repeat days and the end date go with the start date as it was typed, even when that's another day for the editor or
        // the system. Monday 08:00 in Tokyo is Sunday in Los Angeles, and Tuesday 18:00 in New York is Wednesday in Sydney.
        $picked = [];
        $until = static fn(string $date) => ['type' => 'until', 'date' => new DateTime($date, new DateTimeZone($app->getTimeZone()))];
        $daily = static fn(array $end) => ['type' => 'daily', 'daily' => ['repeatCount' => 1, 'repeatEnd' => $end]];

        foreach (['Asia/Tokyo' => [$systemTimeZone, '2027-01-04 08:00'], 'America/New_York' => [$userTimeZone, '2027-01-05 18:00']] as $timeZone => [$editor, $date]) {
            $useTimeZone($editor);
            $pickedStart = new DateTime($date, new DateTimeZone($timeZone));
            $pickedEnd = (clone $pickedStart)->modify('+1 hour');
            $inEditor = static fn(DateTime $date) => (clone $date)->setTimezone(new DateTimeZone($editor));

            foreach ($timeZone === 'Asia/Tokyo' ? [
                'days' => $weekly(['monday'], $after(4)),
                'weekly' => $weekly(['monday', 'tuesday'], $until('2027-01-18')),
                'daily' => $daily($until('2027-01-06')),
            ] : [
                'days' => $weekly(['tuesday', 'thursday'], $after(6)),
                'weekly' => $weekly(['tuesday', 'thursday'], $until('2027-01-19')),
                'daily' => $daily($until('2027-01-08')),
            ] as $label => $frequencyData) {
                $session = $create($event, $inEditor($pickedStart), $inEditor($pickedEnd), $frequencyData, ['startDate' => $posted($pickedStart), 'endDate' => $posted($pickedEnd)]);
                $picked[$timeZone][$label] = implode(', ', array_map(static fn(array $row) => substr($row[0], 0, 3) . ' ' . substr($row[0], 12), $series($session, new DateTimeZone($timeZone))));
            }
        }

        $useTimeZone($userTimeZone);

        // The picker starts on the editor's own time zone, so leaving it there isn't a choice
        $untouched = $create($event, $inUser($start), $inUser($end), $weekly(['tuesday'], $after(40)), ['startDate' => $posted($inUser($start)), 'endDate' => $posted($inUser($end))]);
    } finally {
        $startDateField->showTimeZone = false;
    }

    $check($picked['Asia/Tokyo']['days'] === 'Mon 04 08:00, Mon 11 08:00, Mon 18 08:00, Mon 25 08:00', 'A chosen time zone a day ahead keeps its repeat day: ' . $picked['Asia/Tokyo']['days']);
    $check($picked['Asia/Tokyo']['weekly'] === 'Mon 04 08:00, Tue 05 08:00, Mon 11 08:00, Tue 12 08:00, Mon 18 08:00', 'A weekly series in a time zone a day ahead stops on its end date: ' . $picked['Asia/Tokyo']['weekly']);
    $check($picked['Asia/Tokyo']['daily'] === 'Mon 04 08:00, Tue 05 08:00, Wed 06 08:00', 'A daily series in a time zone a day ahead stops on its end date: ' . $picked['Asia/Tokyo']['daily']);
    $check($picked['America/New_York']['days'] === 'Tue 05 18:00, Thu 07 18:00, Tue 12 18:00, Thu 14 18:00, Tue 19 18:00, Thu 21 18:00', 'A chosen time zone a day behind keeps its repeat days: ' . $picked['America/New_York']['days']);
    $check($picked['America/New_York']['weekly'] === 'Tue 05 18:00, Thu 07 18:00, Tue 12 18:00, Thu 14 18:00, Tue 19 18:00', 'A weekly series in a time zone a day behind includes its end date: ' . $picked['America/New_York']['weekly']);
    $check($picked['America/New_York']['daily'] === 'Tue 05 18:00, Wed 06 18:00, Thu 07 18:00, Fri 08 18:00', 'A daily series in a time zone a day behind includes its end date: ' . $picked['America/New_York']['daily']);

    $rows = $series($untouched, $inSystemTimeZone);
    $check(count($rows) === 40 && $distinct($rows, 0, 0, 3) === ['Mon'] && $distinct($rows, 0, 15, 5) === ['10:00'], 'An untouched time zone picker repeats in the system time zone: ' . json_encode([count($rows), $distinct($rows, 0, 0, 3), $distinct($rows, 0, 15, 5)]));

    $rows = $series($first, $inLondon);
    $check(count($rows) === 20 && $distinct($rows, 0, 0, 3) === ['Mon'] && $distinct($rows, 0, 15, 5) === ['10:00'] && $distinct($rows, 1, 15, 5) === ['11:00'], 'A chosen time zone keeps 10:00–11:00 there: ' . json_encode([count($rows), $distinct($rows, 0, 15, 5), $distinct($rows, 1, 15, 5)]));

    // An editor in the system time zone gets the same series as before.
    $useTimeZone($systemTimeZone);
    $first = $create($event, clone $start, clone $end, $weekly(['monday'], $after(40)));
    $rows = $series($first, $inSystemTimeZone);
    $check(count($rows) === 40 && $distinct($rows, 0, 0, 3) === ['Mon'] && $distinct($rows, 0, 15, 5) === ['10:00'], 'A series created in the system time zone is unchanged.');

    // A plain PHP save (console, queue or front end) in the system time zone with a Sydney date keeps the system time.
    $first = $create($event, $inUser($start), $inUser($end), $weekly(['tuesday'], $after(20)));
    $rows = $series($first, $inSystemTimeZone);
    $check($distinct($rows, 0, 0, 3) === ['Mon'] && $distinct($rows, 0, 15, 5) === ['10:00'], 'Dates in another time zone still repeat in the system time zone.');
} finally {
    $useTimeZone($systemTimeZone);

    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

foreach ($failures as $failure) {
    echo "FAIL $failure\n";
}

if ($failures) {
    echo count($failures) . " of $checks recurrence time zone checks failed on PHP " . PHP_VERSION . ".\n";
    exit(1);
}

echo "Passed $checks recurrence time zone checks on PHP " . PHP_VERSION . ".\n";
