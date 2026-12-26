<?php

use craft\helpers\StringHelper;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\models\OccurrenceRange;

// Moving several occurrences keeps their time of day in the system time zone, whoever moves them. Craft switches CP
// requests to the user's preferred time zone, which is simulated here as in recurrence-time-zone.php. Needs a disposable
// application with an event type and the America/Los_Angeles system time zone. Fixtures roll back.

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
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'The connected database must match the explicitly named disposable database.');
$systemTimeZone = $app->getTimeZone();
$check($systemTimeZone === 'America/Los_Angeles', "The fixtures assume the America/Los_Angeles system time zone, not $systemTimeZone.");
$inSystemTimeZone = new DateTimeZone($systemTimeZone);

$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$save = static function($element) use ($app): void {
    if (!$app->getElements()->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
// What Craft does for a CP request by a user with a Time Zone preference
$useTimeZone = static function(string $timeZone) use ($app): void {
    $app->setTimeZone($timeZone);
    $app->getFormatter()->timeZone = $timeZone;
};

// Tuesdays at 19:00–20:00 in Los Angeles, across its daylight saving change on 14 March 2027
$series = static function() use ($type, $siteId, $save, $inSystemTimeZone): array {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Range time zone']);
    $save($event);
    $groupUid = StringHelper::UUID();
    $ids = [];

    foreach (['02-23', '03-02', '03-09', '03-16', '03-23'] as $day) {
        $session = new Session([
            'primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'groupUid' => $groupUid,
            'startDate' => new DateTime("2027-$day 19:00", $inSystemTimeZone),
            'endDate' => new DateTime("2027-$day 20:00", $inSystemTimeZone),
        ]);
        $save($session);
        $ids[] = $session->id;
    }

    return $ids;
};
// Moves a session the way its edit form does, in the editor's time zone, and returns the others' dates in the system one
$move = static function(array $ids, int $index, int $startOffset, int $endOffset, array $range) use ($app, $siteId, $save, $inSystemTimeZone): array {
    $editor = new DateTimeZone($app->getTimeZone());
    $session = Session::find()->id($ids[$index])->siteId($siteId)->status(null)->one();
    $session->startDate = (clone $session->startDate)->setTimezone($editor)->modify("$startOffset seconds");
    $session->endDate = (clone $session->endDate)->setTimezone($editor)->modify("$endOffset seconds");
    $session->occurrenceRange = new OccurrenceRange($range + ['startDateOffset' => $startOffset, 'endDateOffset' => $endOffset]);
    $save($session);
    unset($ids[$index]);

    return array_values(array_map(static function(int $id) use ($siteId, $inSystemTimeZone): string {
        $session = Session::find()->id($id)->siteId($siteId)->status(null)->one();

        return (clone $session->startDate)->setTimezone($inSystemTimeZone)->format('m-d H:i') . '-' . (clone $session->endDate)->setTimezone($inSystemTimeZone)->format('H:i');
    }, $ids));
};

$week = 7 * 86400;
$transaction = $app->db->beginTransaction();

try {
    // Phoenix has no daylight saving, and London's starts two weeks after Los Angeles'
    foreach ([$systemTimeZone, 'America/Phoenix', 'Europe/London'] as $timeZone) {
        $useTimeZone($timeZone);

        $dates = $move($series(), 0, $week, $week, ['type' => OccurrenceRange::TYPE_ALL]);
        $check($dates === ['03-09 19:00-20:00', '03-16 19:00-20:00', '03-23 19:00-20:00', '03-30 19:00-20:00'], "All occurrences keep their time when moved a week later from $timeZone: " . json_encode($dates));

        $dates = $move($series(), 4, -$week, -$week, ['type' => OccurrenceRange::TYPE_ALL]);
        $check($dates === ['02-16 19:00-20:00', '02-23 19:00-20:00', '03-02 19:00-20:00', '03-09 19:00-20:00'], "All occurrences keep their time when moved a week earlier from $timeZone: " . json_encode($dates));

        $dates = $move($series(), 1, $week, $week, ['type' => OccurrenceRange::TYPE_FUTURE]);
        $check($dates === ['02-23 19:00-20:00', '03-16 19:00-20:00', '03-23 19:00-20:00', '03-30 19:00-20:00'], "Future occurrences keep their time from $timeZone: " . json_encode($dates));

        $dates = $move($series(), 0, $week, $week, ['type' => OccurrenceRange::TYPE_CUSTOM, 'startDate' => new DateTime('2027-03-08', $inSystemTimeZone), 'endDate' => new DateTime('2027-03-20', $inSystemTimeZone)]);
        $check($dates === ['03-02 19:00-20:00', '03-16 19:00-20:00', '03-23 19:00-20:00', '03-23 19:00-20:00'], "A custom range keeps its time from $timeZone: " . json_encode($dates));

        // The edited occurrence is saved as it was typed in the editor's time zone. A custom range can include it.
        $inEditorTimeZone = static function(int $id, int $offset = 0) use ($siteId, $timeZone): array {
            $session = Session::find()->id($id)->siteId($siteId)->status(null)->one();

            return array_map(static fn(DateTime $date) => (clone $date)->setTimezone(new DateTimeZone($timeZone))->modify("$offset seconds")->format('Y-m-d H:i'), [$session->startDate, $session->endDate]);
        };

        foreach ([['type' => OccurrenceRange::TYPE_ALL], ['type' => OccurrenceRange::TYPE_CUSTOM, 'startDate' => new DateTime('2027-03-08', $inSystemTimeZone), 'endDate' => new DateTime('2027-03-20', $inSystemTimeZone)]] as $range) {
            $ids = $series();
            $typed = $inEditorTimeZone($ids[2], $week);
            $move($ids, 2, $week, $week, $range);
            $saved = $inEditorTimeZone($ids[2]);
            $check($saved === $typed, "The edited occurrence is saved as typed from $timeZone, applied to {$range['type']}: " . json_encode([$typed, $saved]));
        }

        $dates = $move($series(), 0, 3600, 5400, ['type' => OccurrenceRange::TYPE_ALL]);
        $check($dates === ['03-02 20:00-21:30', '03-09 20:00-21:30', '03-16 20:00-21:30', '03-23 20:00-21:30'], "A change of time applies to every occurrence from $timeZone: " . json_encode($dates));
    }
} finally {
    $useTimeZone($systemTimeZone);

    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks occurrence range time zone checks on PHP " . PHP_VERSION . ".\n";
