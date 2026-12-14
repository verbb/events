<?php

use craft\db\Query;
use craft\elements\User;
use craft\helpers\StringHelper;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\actions\DeleteSessions;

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
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0];
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$admin = User::find()->admin()->status(null)->one();
$check($admin !== null, 'An admin user is required.');
$app->user->setIdentity($admin);
$utc = new DateTimeZone('UTC');

// An event with a one-off session on 2030-03-01 and a daily series from 2030-03-10 to 2030-03-14.
$fixture = static function() use ($type, $siteId, $save, $utc): array {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Delete range regression']);
    $save($event);
    $oneOff = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('2030-03-01 10:00', $utc), 'endDate' => new DateTime('2030-03-01 12:00', $utc)]);
    $save($oneOff);
    $group = StringHelper::UUID();
    $series = [];

    foreach ([10, 11, 12, 13, 14] as $day) {
        $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'groupUid' => $group, 'startDate' => new DateTime("2030-03-$day 10:00", $utc), 'endDate' => new DateTime("2030-03-$day 12:00", $utc)]);
        $save($session);
        $series[] = $session->id;
    }

    return [$oneOff->id, $series];
};
$deleted = static fn(array $ids): array => array_map(static fn(int $id) => (new Query())->from('{{%elements}}')->where(['id' => $id])->select('dateDeleted')->scalar() !== null, $ids);
$run = static function(array $selectedIds, array $config) use ($siteId): array {
    $action = new DeleteSessions($config);
    $result = $action->performAction(Session::find()->id($selectedIds)->siteId($siteId)->status(null));

    return [$result, $action->getMessage()];
};

$transaction = $app->db->beginTransaction();

try {
    // A one-off session and a recurring occurrence selected together, deleted with a custom range covering both.
    [$oneOff, $series] = $fixture();
    [$result, $message] = $run([$oneOff, $series[0]], [
        'contentAction' => 'custom',
        'contentActionStartDate' => new DateTime('2030-02-28 00:00', $utc),
        'contentActionEndDate' => new DateTime('2030-03-15 00:00', $utc),
    ]);
    $check($deleted([$oneOff]) === [true], "A selected one-off session is deleted with a custom range (result: " . json_encode($result) . ", message: $message).");
    $check($deleted($series) === [true, true, true, true, true], 'The recurring occurrences in the range are deleted.');
    $check($result === true, 'The action reports success.');

    // A custom range that doesn't cover the one-off session's date still deletes it, as it was selected.
    [$oneOff, $series] = $fixture();
    [$result] = $run([$oneOff, $series[0]], [
        'contentAction' => 'custom',
        'contentActionStartDate' => new DateTime('2030-03-12 00:00', $utc),
        'contentActionEndDate' => new DateTime('2030-03-15 00:00', $utc),
    ]);
    $check($deleted([$oneOff]) === [true], 'A selected one-off session outside the range is deleted too.');
    $check($deleted($series) === [false, false, true, true, true], 'Only the recurring occurrences in the range are deleted, the selected one outside it isn’t.');

    // Controls: a custom range with only recurring occurrences selected, and "all occurrences" with a mixed selection.
    [$oneOff, $series] = $fixture();
    $run([$series[0]], [
        'contentAction' => 'custom',
        'contentActionStartDate' => new DateTime('2030-03-11 00:00', $utc),
        'contentActionEndDate' => new DateTime('2030-03-13 00:00', $utc),
    ]);
    $check($deleted(array_merge([$oneOff], $series)) === [false, false, true, true, false, false], 'A custom range deletes only the occurrences in it.');

    [$oneOff, $series] = $fixture();
    [$result] = $run([$oneOff, $series[2]], ['contentAction' => 'all']);
    $check($result === true && $deleted(array_merge([$oneOff], $series)) === [true, true, true, true, true, true], 'All occurrences with a mixed selection deletes everything selected.');

    echo "Passed $checks session range deletion checks on PHP " . PHP_VERSION . ".\n";
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}
