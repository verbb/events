<?php

use craft\elements\User;
use craft\events\DeleteElementEvent;
use craft\services\Elements;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\actions\DeleteSessions;
use yii\base\Event as YiiEvent;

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
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$admin = User::find()->admin()->status(null)->one();
$check($admin !== null, 'An admin user is required.');
$app->user->setIdentity($admin);
// Measurements use larger values, such as VERBB_TEST_SERIES_SIZE=200 VERBB_TEST_SELECTED=20.
$count = (int)(getenv('VERBB_TEST_SERIES_SIZE') ?: 30);
$selectedCount = (int)(getenv('VERBB_TEST_SELECTED') ?: 5);

// A daily series created the way the CP creates one, returned in date order.
$series = static function() use ($type, $siteId, $save, $count): array {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Delete selection', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('2027-04-01 10:00:00'), 'endDate' => new DateTime('2027-04-01 11:00:00')]);
    $session->setScenario(Session::SCENARIO_LIVE);
    $session->setAttributesFromRequest(['frequencyData' => ['type' => 'daily', 'daily' => ['repeatCount' => 1, 'repeatEnd' => ['type' => 'after', 'count' => $count]]]]);
    $session->setScenario(Session::SCENARIO_DEFAULT);
    $session->setIsFresh();
    $save($session);

    return array_map('intval', Session::find()->ownerId($event->id)->siteId($siteId)->status(null)->orderBy(['events_sessions.startDate' => SORT_ASC])->ids());
};
$deletes = [];
YiiEvent::on(Elements::class, Elements::EVENT_BEFORE_DELETE_ELEMENT, static function(DeleteElementEvent $event) use (&$deletes): void {
    if ($event->element instanceof Session) {
        $deletes[] = (int)$event->element->id;
    }
});
$run = static function(string $contentAction, array $selected) use (&$deletes, $siteId): array {
    $deletes = [];
    // MySQL's per-connection statement count, for the recorded measurements.
    $questions = static fn(): int => Craft::$app->getDb()->getIsMysql() ? (int)Craft::$app->getDb()->createCommand("SHOW SESSION STATUS LIKE 'Questions'")->queryOne()['Value'] : 0;
    $before = $questions();
    $start = microtime(true);
    $action = new DeleteSessions(['contentAction' => $contentAction]);
    $result = $action->performAction(Session::find()->id($selected)->siteId($siteId)->status(null));

    return ['result' => $result, 'message' => $action->getMessage(), 'deletes' => $deletes, 'queries' => $questions() - $before - 1, 'seconds' => round(microtime(true) - $start, 2)];
};
$trashed = static fn(array $ids): array => array_map('intval', Session::find()->id($ids)->siteId($siteId)->status(null)->trashed()->ids());
$transaction = $app->db->beginTransaction();

try {
    // "All occurrences" with the first rows selected.
    $ids = $series();
    $check(count($ids) === $count, "The series has $count sessions: " . count($ids));
    $outcome = $run('all', array_slice($ids, 0, $selectedCount));
    $counts = array_count_values($outcome['deletes']);
    fwrite(STDERR, json_encode(['all' => ['series' => $count, 'selected' => $selectedCount, 'deleteCalls' => count($outcome['deletes']), 'maxPerSession' => $counts ? max($counts) : 0, 'queries' => $outcome['queries'], 'seconds' => $outcome['seconds']]]) . "\n");
    $check($outcome['result'] && $outcome['message'] === 'Sessions deleted.', 'All occurrences: the action succeeds: ' . json_encode($outcome['message']));
    $check(count($outcome['deletes']) === $count && max($counts) === 1, "All occurrences: each of the $count sessions is deleted once, not " . count($outcome['deletes']) . ' times in all.');
    $sorted = $trashed($ids);
    sort($sorted);
    $check($sorted === $ids, 'All occurrences: the whole series is trashed.');

    // "This and future" with three rows selected from the middle.
    $ids = $series();
    $outcome = $run('future', [$ids[10], $ids[12], $ids[14]]);
    $counts = array_count_values($outcome['deletes']);
    $expected = array_slice($ids, 10);
    fwrite(STDERR, json_encode(['future' => ['series' => $count, 'selected' => 3, 'deleteCalls' => count($outcome['deletes']), 'maxPerSession' => $counts ? max($counts) : 0, 'queries' => $outcome['queries'], 'seconds' => $outcome['seconds']]]) . "\n");
    $check($outcome['result'] && $outcome['message'] === 'Sessions deleted.', 'This and future: the action succeeds.');
    $check(count($outcome['deletes']) === count($expected) && max($counts) === 1, 'This and future: each session from the earliest selected on is deleted once, not ' . count($outcome['deletes']) . ' times in all.');
    $sorted = $trashed($ids);
    sort($sorted);
    $check($sorted === $expected, 'This and future: earlier sessions are kept.');
} finally {
    $transaction->rollBack();
}

echo "Passed $checks session selection delete checks on PHP " . PHP_VERSION . ".\n";
