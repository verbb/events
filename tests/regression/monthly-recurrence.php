<?php

use verbb\events\elements\Session;
use verbb\events\frequencies\Monthly;
use verbb\events\models\FrequencyRepeatEnd;

$appPath = getenv('VERBB_TEST_APP');

if (!$appPath) {
    throw new RuntimeException('Set VERBB_TEST_APP to a populated Craft installation.');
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

// Generates the dates of a monthly series, including the first session, without saving anything.
$series = static function(string $start, string $end, string $repeatDay, int $count, int $repeatCount = 1, string $timeZone = 'America/Los_Angeles'): array {
    $zone = new DateTimeZone($timeZone);
    $frequency = new Monthly([
        'repeatCount' => $repeatCount,
        'repeatDay' => $repeatDay,
        'repeatEnd' => new FrequencyRepeatEnd(['type' => 'after', 'count' => $count]),
    ]);
    $dates = $frequency->getRecurringSessionDates(new Session([
        'startDate' => new DateTime($start, $zone),
        'endDate' => new DateTime($end, $zone),
    ]));

    return array_merge([$start . ' – ' . $end], array_map(static fn(array $date) => $date['startDate']->format('Y-m-d H:i') . ' – ' . $date['endDate']->format('Y-m-d H:i'), $dates));
};
$expect = static function(array $actual, array $expected, string $message) use ($check): void {
    $check($actual === $expected, $message . "\nExpected: " . implode(', ', $expected) . "\nActual:   " . implode(', ', $actual));
};

// "On the 31st" uses the last day of shorter months, so each month gets one session.
$expect($series('2026-01-31 10:00', '2026-01-31 12:00', 'onDate', 6), [
    '2026-01-31 10:00 – 2026-01-31 12:00',
    '2026-02-28 10:00 – 2026-02-28 12:00',
    '2026-03-31 10:00 – 2026-03-31 12:00',
    '2026-04-30 10:00 – 2026-04-30 12:00',
    '2026-05-31 10:00 – 2026-05-31 12:00',
    '2026-06-30 10:00 – 2026-06-30 12:00',
], 'A monthly series on the 31st must not overflow into the next month.');

$expect($series('2027-01-30 10:00', '2027-01-30 12:00', 'onDate', 4), [
    '2027-01-30 10:00 – 2027-01-30 12:00',
    '2027-02-28 10:00 – 2027-02-28 12:00',
    '2027-03-30 10:00 – 2027-03-30 12:00',
    '2027-04-30 10:00 – 2027-04-30 12:00',
], 'A monthly series on the 30th must use the last day of February.');

$expect($series('2027-12-29 18:00', '2027-12-29 20:00', 'onDate', 4), [
    '2027-12-29 18:00 – 2027-12-29 20:00',
    '2028-01-29 18:00 – 2028-01-29 20:00',
    '2028-02-29 18:00 – 2028-02-29 20:00',
    '2028-03-29 18:00 – 2028-03-29 20:00',
], 'A monthly series on the 29th keeps the 29th in a leap-year February.');

$expect($series('2026-01-31 10:00', '2026-01-31 12:00', 'onDate', 4, 3), [
    '2026-01-31 10:00 – 2026-01-31 12:00',
    '2026-04-30 10:00 – 2026-04-30 12:00',
    '2026-07-31 10:00 – 2026-07-31 12:00',
    '2026-10-31 10:00 – 2026-10-31 12:00',
], 'Repeating every three months from the 31st lands in every third month.');

// A session that runs past midnight keeps its length when its start day is moved back.
$expect($series('2026-01-31 22:00', '2026-02-01 01:00', 'onDate', 3), [
    '2026-01-31 22:00 – 2026-02-01 01:00',
    '2026-02-28 22:00 – 2026-03-01 01:00',
    '2026-03-31 22:00 – 2026-04-01 01:00',
], 'An overnight session on the 31st keeps its duration.');

// Days that every month has are unchanged.
$expect($series('2026-01-16 10:00', '2026-01-16 12:00', 'onDate', 3), [
    '2026-01-16 10:00 – 2026-01-16 12:00',
    '2026-02-16 10:00 – 2026-02-16 12:00',
    '2026-03-16 10:00 – 2026-03-16 12:00',
], 'A monthly series on the 16th is unchanged.');

// "On the fifth Friday" uses the last Friday of months without a fifth one.
$expect($series('2026-01-30 19:00', '2026-01-30 21:00', 'onDay', 6), [
    '2026-01-30 19:00 – 2026-01-30 21:00',
    '2026-02-27 19:00 – 2026-02-27 21:00',
    '2026-03-27 19:00 – 2026-03-27 21:00',
    '2026-04-24 19:00 – 2026-04-24 21:00',
    '2026-05-29 19:00 – 2026-05-29 21:00',
    '2026-06-26 19:00 – 2026-06-26 21:00',
], 'A monthly series on the fifth Friday must not roll into the next month.');

// Earlier ordinals are unchanged, including the time of day.
$expect($series('2026-01-19 09:30', '2026-01-19 11:00', 'onDay', 4), [
    '2026-01-19 09:30 – 2026-01-19 11:00',
    '2026-02-16 09:30 – 2026-02-16 11:00',
    '2026-03-16 09:30 – 2026-03-16 11:00',
    '2026-04-20 09:30 – 2026-04-20 11:00',
], 'A monthly series on the third Monday is unchanged.');

$expect($series('2026-01-31 10:00', '2026-01-31 12:00', 'onDay', 3, 2), [
    '2026-01-31 10:00 – 2026-01-31 12:00',
    '2026-03-28 10:00 – 2026-03-28 12:00',
    '2026-05-30 10:00 – 2026-05-30 12:00',
], 'Repeating every two months on the fifth Saturday uses the last Saturday when there is no fifth.');

// A start that falls in the spring-forward gap (02:00–03:00 on Sun 14 March 2027 in Los Angeles) is moved past it, and
// keeps its length rather than ending before it starts.
$expect($series('2027-02-14 02:30', '2027-02-14 03:00', 'onDay', 3), [
    '2027-02-14 02:30 – 2027-02-14 03:00',
    '2027-03-14 03:30 – 2027-03-14 04:00',
    '2027-04-11 02:30 – 2027-04-11 03:00',
], 'A monthly start on the second Sunday in the spring-forward gap keeps its length.');

echo "Monthly recurrence regression checks passed: $checks\n";
