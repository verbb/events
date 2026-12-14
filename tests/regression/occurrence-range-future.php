<?php

use craft\db\Query;
use craft\helpers\StringHelper;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\models\OccurrenceRange;

$appPath = getenv('VERBB_TEST_APP');
$database = getenv('VERBB_TEST_DISPOSABLE_DATABASE');

if (!$appPath || !$database) {
    throw new RuntimeException('Set VERBB_TEST_APP and VERBB_TEST_DISPOSABLE_DATABASE to a disposable, populated Craft test installation.');
}

$_SERVER['SCRIPT_FILENAME'] = $appPath . '/web/index.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_PORT'] = 80;
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_ACCEPT'] = 'application/json';
$_SERVER['REQUEST_URI'] = '/';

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

$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());

$save = static function($element) use ($app): void {
    if (!$app->getElements()->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};

// Five daily occurrences, Monday 2030-01-07 to Friday 2030-01-11, 10:00–11:00 UTC.
$series = static function() use ($type, $siteId, $save): array {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Future occurrence regression']);
    $save($event);
    $group = StringHelper::UUID();
    $sessions = [];

    foreach ([7, 8, 9, 10, 11] as $day) {
        $session = new Session([
            'primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId,
            'groupUid' => $group,
            'startDate' => new DateTime(sprintf('2030-01-%02d 10:00:00', $day), new DateTimeZone('UTC')),
            'endDate' => new DateTime(sprintf('2030-01-%02d 11:00:00', $day), new DateTimeZone('UTC')),
        ]);
        $save($session);
        $sessions[] = $session->id;
    }

    return $sessions;
};

$days = static fn(array $ids): string => implode(',', array_map(
    static fn(int $id) => (new DateTime((new Query())->select('startDate')->from('{{%events_sessions}}')->where(['id' => $id])->scalar(), new DateTimeZone('UTC')))->format('d H:i'),
    $ids,
));

// Move one occurrence the way the CP does: new dates on the session, the offset on the range.
$move = static function(int $id, int $offset) use ($siteId, $save): void {
    $session = Session::find()->id($id)->siteId($siteId)->status(null)->one() ?? throw new RuntimeException("Missing session $id.");
    $session->startDate = (clone $session->startDate)->modify("$offset seconds");
    $session->endDate = (clone $session->endDate)->modify("$offset seconds");
    $session->occurrenceRange = new OccurrenceRange(['type' => OccurrenceRange::TYPE_FUTURE, 'startDateOffset' => $offset, 'endDateOffset' => $offset]);
    $save($session);
};

$transaction = $app->db->beginTransaction();

try {
    // Control: an hour's move never crosses a sibling.
    $ids = $series();
    $move($ids[1], 3600);
    $check($days($ids) === '07 10:00,08 11:00,09 11:00,10 11:00,11 11:00', 'Moving the Tuesday occurrence an hour later moves it and the later ones (got ' . $days($ids) . ').');

    // Moving Tuesday a day later moves Wednesday to Friday along with it.
    $ids = $series();
    $move($ids[1], 86400);
    $check($days($ids) === '07 10:00,09 10:00,10 10:00,11 10:00,12 10:00', 'Moving the Tuesday occurrence a day later moves every later occurrence a day (got ' . $days($ids) . ').');

    // Moving Tuesday three days later still moves only the occurrences after the original Tuesday.
    $ids = $series();
    $move($ids[1], 3 * 86400);
    $check($days($ids) === '07 10:00,11 10:00,12 10:00,13 10:00,14 10:00', 'Moving the Tuesday occurrence three days later moves every later occurrence three days (got ' . $days($ids) . ').');

    // Moving Thursday two days earlier leaves Monday to Wednesday alone.
    $ids = $series();
    $move($ids[3], -2 * 86400);
    $check($days($ids) === '07 10:00,08 10:00,09 10:00,08 10:00,09 10:00', 'Moving the Thursday occurrence two days earlier leaves the earlier occurrences alone (got ' . $days($ids) . ').');

    // A move across a daylight saving change and past the next occurrence: Saturday 2027-03-13 10:00 PST to Sunday
    // 2027-03-21 10:00 PDT, as the CP posts it (elapsed seconds, one hour short of eight days). The Saturday 2027-03-20
    // occurrence falls between the old and new dates, so it must move too. The earlier one doesn't. Which hour the moved
    // ones land on is a separate issue, so only their days are compared.
    $zone = new DateTimeZone('America/Los_Angeles');
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Future occurrence regression']);
    $save($event);
    $group = StringHelper::UUID();
    $ids = [];

    foreach (['06', '13', '20', '27'] as $day) {
        $session = new Session([
            'primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'groupUid' => $group,
            'startDate' => new DateTime("2027-03-$day 10:00:00", $zone),
            'endDate' => new DateTime("2027-03-$day 11:00:00", $zone),
        ]);
        $save($session);
        $ids[] = $session->id;
    }

    $session = Session::find()->id($ids[1])->siteId($siteId)->status(null)->one();
    $session->startDate = new DateTime('2027-03-21 10:00:00', $zone);
    $session->endDate = new DateTime('2027-03-21 11:00:00', $zone);
    $session->occurrenceRange = new OccurrenceRange(['type' => OccurrenceRange::TYPE_FUTURE, 'startDateOffset' => 687600, 'endDateOffset' => 687600]);
    $save($session);
    $localDays = implode(',', array_map(
        static fn(int $id) => (new DateTime((new Query())->select('startDate')->from('{{%events_sessions}}')->where(['id' => $id])->scalar(), new DateTimeZone('UTC')))->setTimezone($zone)->format('m-d'),
        $ids,
    ));
    $check($localDays === '03-06,03-21,03-28,04-04', 'Moving an occurrence across a daylight saving change, past the next occurrence, moves every later occurrence (got ' . $localDays . ').');

    // The other range types are unchanged.
    $ids = $series();
    $session = Session::find()->id($ids[1])->siteId($siteId)->status(null)->one();
    $session->startDate = (clone $session->startDate)->modify('+1 day');
    $session->endDate = (clone $session->endDate)->modify('+1 day');
    $session->occurrenceRange = new OccurrenceRange(['type' => OccurrenceRange::TYPE_ALL, 'startDateOffset' => 86400, 'endDateOffset' => 86400]);
    $save($session);
    $check($days($ids) === '08 10:00,09 10:00,10 10:00,11 10:00,12 10:00', 'All occurrences still move together (got ' . $days($ids) . ').');

    echo "Passed $checks future occurrence range checks on PHP " . PHP_VERSION . ".\n";
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}
