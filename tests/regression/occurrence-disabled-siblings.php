<?php

use craft\db\Query;
use craft\elements\User;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\actions\DeleteSessions;

// "All occurrences" edits and deletes must reach every occurrence in the series, including disabled ones.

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

$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0];
$siteId = $app->getSites()->getPrimarySite()->id;

// A daily series of 5, built the way the CP does (request attributes, then a fresh save).
$series = static function(string $title) use ($type, $siteId, $save): array {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title]);
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('2031-03-01 10:00:00 UTC'), 'endDate' => new DateTime('2031-03-01 12:00:00 UTC')]);
    $session->setScenario(Session::SCENARIO_LIVE);
    $session->setAttributesFromRequest(['frequencyData' => ['type' => 'daily', 'daily' => ['repeatCount' => 1, 'repeatEnd' => ['type' => 'after', 'count' => 5]]]]);
    $session->setScenario(Session::SCENARIO_DEFAULT);
    $session->setIsFresh(true);
    $save($session);

    return [$event, $session];
};
$rows = static fn(Event $event): array => (new Query())
    ->select(['s.id', 's.startDate', 'e.enabled', 'e.dateDeleted'])
    ->from(['s' => '{{%events_sessions}}'])
    ->innerJoin(['e' => '{{%elements}}'], '[[e.id]] = [[s.id]]')
    ->innerJoin(['eo' => '{{%elements_owners}}'], '[[eo.elementId]] = [[s.id]]')
    ->where(['eo.ownerId' => $event->id, 'e.draftId' => null, 'e.revisionId' => null])
    ->orderBy(['s.id' => SORT_ASC])
    ->all();
$edit = static function(int $id, string $range, array $attributes, int $offset = 0) use ($save): void {
    $session = Session::find()->id($id)->status(null)->one();
    $session->setScenario(Session::SCENARIO_LIVE);
    $session->setAttributesFromRequest(['occurrenceRange' => ['type' => $range, 'startDateOffset' => $offset, 'endDateOffset' => $offset]]);
    $session->setScenario(Session::SCENARIO_DEFAULT);

    foreach ($attributes as $name => $value) {
        $session->$name = $value;
    }

    if ($offset) {
        $session->startDate = (clone $session->startDate)->modify("+$offset seconds");
        $session->endDate = (clone $session->endDate)->modify("+$offset seconds");
    }

    $save($session);
};

$transaction = $app->db->beginTransaction();

try {
    $app->getUser()->setIdentity(User::find()->admin()->one());

    // Disable the whole series, then enable it again with "All occurrences".
    [$event, $first] = $series('Occurrence disabled siblings: enable');
    $ids = array_column($rows($event), 'id');
    $check(count($ids) === 5, 'The series has 5 occurrences.');
    $edit($first->id, 'all', ['enabled' => false]);
    $check(array_sum(array_column($rows($event), 'enabled')) === 0, 'Disabling with "All occurrences" disables every occurrence.');
    $edit($first->id, 'all', ['enabled' => true]);
    $enabled = array_column($rows($event), 'enabled', 'id');
    $check(array_sum($enabled) === 5, 'Enabling with "All occurrences" enables every occurrence: ' . json_encode($enabled));

    // Disable occurrence 3 only, then move "All occurrences" by an hour from occurrence 1.
    [$event, $first] = $series('Occurrence disabled siblings: move');
    $ids = array_column($rows($event), 'id');
    $edit($ids[2], 'single', ['enabled' => false]);
    $before = array_column($rows($event), 'startDate', 'id');
    $edit($first->id, 'all', [], 3600);
    $after = array_column($rows($event), 'startDate', 'id');
    $check(array_reduce($ids, fn($moved, $id) => $moved && strtotime($after[$id]) - strtotime($before[$id]) === 3600, true), 'Moving "All occurrences" moves the disabled occurrence too: ' . json_encode(['before' => $before, 'after' => $after]));
    $check(!(bool)$rows($event)[2]['enabled'], 'The disabled occurrence stays disabled when other attributes change.');

    // Clearing a disabled occurrence's dates with "This and future" changes only that one, as nothing can be said to come after it.
    foreach (['both dates' => ['startDate' => null, 'endDate' => null], 'its start date' => ['startDate' => null]] as $label => $cleared) {
        [$event] = $series('Occurrence disabled siblings: cleared');
        $ids = array_column($rows($event), 'id');
        $edit($ids[2], 'single', ['enabled' => false]);
        $before = array_column($rows($event), 'startDate', 'id');
        $edit($ids[2], 'future', $cleared);
        $after = array_column($rows($event), 'startDate', 'id');
        $check($after === array_replace($before, [$ids[2] => null]), "Clearing $label with \"This and future\" leaves the others alone: " . json_encode(['before' => $before, 'after' => $after]));
    }

    // A disabled occurrence can have its dates cleared, such as a postponed one. The others still move, and it stays as it is.
    foreach (['both dates' => ['startDate' => null, 'endDate' => null], 'its start date' => ['startDate' => null]] as $label => $cleared) {
        [$event, $first] = $series('Occurrence disabled siblings: undated');
        $ids = array_column($rows($event), 'id');
        $edit($ids[2], 'single', ['enabled' => false] + $cleared);
        $undated = Session::find()->id($ids[2])->status(null)->one();
        $check($undated->startDate === null, "Occurrence 3 has $label cleared.");
        $before = array_column($rows($event), 'startDate', 'id');
        $edit($first->id, 'all', [], 3600);
        $after = array_column($rows($event), 'startDate', 'id');
        $check(array_reduce(array_diff($ids, [$ids[2]]), fn($moved, $id) => $moved && strtotime($after[$id]) - strtotime($before[$id]) === 3600, true), "The other occurrences move when one has $label cleared: " . json_encode(['before' => $before, 'after' => $after]));
        $check($after[$ids[2]] === null, 'The occurrence without a start date still has none.');

        // There's no telling which occurrences come after one without a start date
        $action = new DeleteSessions(['contentAction' => 'future']);
        $check($action->performAction(Session::find()->id($ids[2])->status(null)), "Deleting an occurrence with $label cleared works with \"This and future\".");
        $trashed = array_keys(array_filter(array_column($rows($event), 'dateDeleted', 'id')));
        $check($trashed == [$ids[2]], 'Only that occurrence is deleted: ' . json_encode($trashed));
    }

    // Disable occurrence 3, then delete "All occurrences" from occurrence 1.
    [$event, $first] = $series('Occurrence disabled siblings: delete');
    $ids = array_column($rows($event), 'id');
    $edit($ids[2], 'single', ['enabled' => false]);
    $action = new DeleteSessions(['contentAction' => 'all']);
    $check($action->performAction(Session::find()->id($first->id)->status(null)), 'The Delete Sessions action succeeds.');
    $trashed = array_map(fn($row) => $row['dateDeleted'] !== null, array_column($rows($event), null, 'id'));
    $check(!in_array(false, $trashed, true), 'Deleting "All occurrences" deletes the disabled occurrence too: ' . json_encode($trashed));

    // "This and future" still leaves earlier occurrences alone, disabled or not.
    [$event, $first] = $series('Occurrence disabled siblings: future');
    $ids = array_column($rows($event), 'id');
    $edit($ids[0], 'single', ['enabled' => false]);
    $edit($ids[1], 'single', ['enabled' => false]);
    $edit($ids[3], 'single', ['enabled' => false]);
    $edit($ids[1], 'future', ['enabled' => true]);
    $enabled = array_column($rows($event), 'enabled', 'id');
    $check(!(bool)$enabled[$ids[0]] && (bool)$enabled[$ids[1]] && (bool)$enabled[$ids[3]], '"This and future" enables later disabled occurrences only: ' . json_encode($enabled));
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks disabled occurrence checks on PHP " . PHP_VERSION . ".\n";
