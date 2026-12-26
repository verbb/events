<?php

use verbb\events\elements\Session;
use verbb\events\frequencies\Daily;
use verbb\events\frequencies\Monthly;
use verbb\events\frequencies\Weekly;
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

// Generates the dates of a series, including the first session, without saving anything. US daylight saving time
// starts on Sun 14 March 2027 and ends on Sun 7 November 2027.
$series = static function(string $frequencyClass, array $config, string $start, string $end, int $count): array {
    $zone = new DateTimeZone('America/Los_Angeles');
    $frequency = new $frequencyClass($config + [
        'repeatCount' => 1,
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

// An overnight session that spans the spring change keeps its end time.
$expect($series(Weekly::class, ['repeatDays' => ['saturday']], '2027-03-13 22:00', '2027-03-14 03:00', 3), [
    '2027-03-13 22:00 – 2027-03-14 03:00',
    '2027-03-20 22:00 – 2027-03-21 03:00',
    '2027-03-27 22:00 – 2027-03-28 03:00',
], 'A weekly overnight session that spans the spring change keeps its end time.');

// The same for the fall change.
$expect($series(Weekly::class, ['repeatDays' => ['saturday']], '2027-11-06 22:00', '2027-11-07 03:00', 3), [
    '2027-11-06 22:00 – 2027-11-07 03:00',
    '2027-11-13 22:00 – 2027-11-14 03:00',
    '2027-11-20 22:00 – 2027-11-21 03:00',
], 'A weekly overnight session that spans the fall change keeps its end time.');

// A weekend session over several days.
$expect($series(Weekly::class, ['repeatDays' => ['friday']], '2027-03-12 18:00', '2027-03-14 12:00', 3), [
    '2027-03-12 18:00 – 2027-03-14 12:00',
    '2027-03-19 18:00 – 2027-03-21 12:00',
    '2027-03-26 18:00 – 2027-03-28 12:00',
], 'A weekly weekend session that spans the spring change keeps its end time.');

// Several days a week, with a later occurrence spanning the change.
$expect($series(Weekly::class, ['repeatDays' => ['friday', 'saturday']], '2027-03-05 22:00', '2027-03-06 03:00', 4), [
    '2027-03-05 22:00 – 2027-03-06 03:00',
    '2027-03-06 22:00 – 2027-03-07 03:00',
    '2027-03-12 22:00 – 2027-03-13 03:00',
    '2027-03-13 22:00 – 2027-03-14 03:00',
], 'A weekly series whose later occurrence spans the change keeps its end time.');

// A series that crosses the change without spanning it is unchanged.
$expect($series(Weekly::class, ['repeatDays' => ['saturday']], '2027-03-06 10:00', '2027-03-06 11:00', 3), [
    '2027-03-06 10:00 – 2027-03-06 11:00',
    '2027-03-13 10:00 – 2027-03-13 11:00',
    '2027-03-20 10:00 – 2027-03-20 11:00',
], 'A weekly daytime series across the change is unchanged.');

// Monthly on a date.
$expect($series(Monthly::class, ['repeatDay' => 'onDate'], '2027-03-13 22:00', '2027-03-14 03:00', 3), [
    '2027-03-13 22:00 – 2027-03-14 03:00',
    '2027-04-13 22:00 – 2027-04-14 03:00',
    '2027-05-13 22:00 – 2027-05-14 03:00',
], 'A monthly overnight session on a date that spans the spring change keeps its end time.');

// Monthly on a weekday (the second Saturday).
$expect($series(Monthly::class, ['repeatDay' => 'onDay'], '2027-03-13 22:00', '2027-03-14 03:00', 3), [
    '2027-03-13 22:00 – 2027-03-14 03:00',
    '2027-04-10 22:00 – 2027-04-11 03:00',
    '2027-05-08 22:00 – 2027-05-09 03:00',
], 'A monthly overnight session on the second Saturday that spans the spring change keeps its end time.');

// Monthly into the fall change, where the later occurrence spans it.
$expect($series(Monthly::class, ['repeatDay' => 'onDate'], '2027-10-06 22:00', '2027-10-07 03:00', 3), [
    '2027-10-06 22:00 – 2027-10-07 03:00',
    '2027-11-06 22:00 – 2027-11-07 03:00',
    '2027-12-06 22:00 – 2027-12-07 03:00',
], 'A monthly series whose later occurrence spans the fall change keeps its end time.');

// A start that falls in the spring-forward gap (02:00–03:00 on 14 March) is moved past it, and keeps its length
// rather than ending before it starts.
$expect($series(Weekly::class, ['repeatDays' => ['sunday']], '2027-02-28 02:30', '2027-02-28 03:00', 3), [
    '2027-02-28 02:30 – 2027-02-28 03:00',
    '2027-03-07 02:30 – 2027-03-07 03:00',
    '2027-03-14 03:30 – 2027-03-14 04:00',
], 'A weekly start in the spring-forward gap keeps its length.');

$expect($series(Monthly::class, ['repeatDay' => 'onDay'], '2027-02-14 02:30', '2027-02-14 03:00', 3), [
    '2027-02-14 02:30 – 2027-02-14 03:00',
    '2027-03-14 03:30 – 2027-03-14 04:00',
    '2027-04-11 02:30 – 2027-04-11 03:00',
], 'A monthly start on the second Sunday in the spring-forward gap keeps its length.');

// Daily already keeps the end time, and still does.
$expect($series(Daily::class, ['repeatCount' => 7], '2027-03-13 22:00', '2027-03-14 03:00', 3), [
    '2027-03-13 22:00 – 2027-03-14 03:00',
    '2027-03-20 22:00 – 2027-03-21 03:00',
    '2027-03-27 22:00 – 2027-03-28 03:00',
], 'A daily series every seven days keeps its end time.');

// A daily start in the spring-forward gap keeps its length too, whether its end would fall before, at or after the new start.
$expect($series(Daily::class, [], '2027-03-12 02:30', '2027-03-12 03:00', 4), [
    '2027-03-12 02:30 – 2027-03-12 03:00',
    '2027-03-13 02:30 – 2027-03-13 03:00',
    '2027-03-14 03:30 – 2027-03-14 04:00',
    '2027-03-15 02:30 – 2027-03-15 03:00',
], 'A daily start in the spring-forward gap doesn’t end before it starts.');

$expect($series(Daily::class, [], '2027-03-12 02:00', '2027-03-12 03:00', 4), [
    '2027-03-12 02:00 – 2027-03-12 03:00',
    '2027-03-13 02:00 – 2027-03-13 03:00',
    '2027-03-14 03:00 – 2027-03-14 04:00',
    '2027-03-15 02:00 – 2027-03-15 03:00',
], 'A daily start in the spring-forward gap doesn’t end when it starts.');

$expect($series(Daily::class, ['repeatCount' => 2], '2027-03-12 02:00', '2027-03-12 05:00', 3), [
    '2027-03-12 02:00 – 2027-03-12 05:00',
    '2027-03-14 03:00 – 2027-03-14 06:00',
    '2027-03-16 02:00 – 2027-03-16 05:00',
], 'A daily start in the spring-forward gap isn’t shortened.');

// Daily and Weekly agree when only the end is in the gap, and in the hour that repeats in the fall.
foreach ([['2027-03-13 23:00', '2027-03-14 02:30'], ['2027-03-07 01:00', '2027-03-07 02:30'], ['2027-10-31 01:30', '2027-10-31 02:30']] as [$start, $end]) {
    $day = strtolower((new DateTime($start))->format('l'));
    $expect($series(Daily::class, ['repeatCount' => 7], $start, $end, 3), $series(Weekly::class, ['repeatDays' => [$day]], $start, $end, 3), "Daily every seven days matches Weekly from $start.");
}

echo "Recurrence daylight saving checks passed: $checks\n";
