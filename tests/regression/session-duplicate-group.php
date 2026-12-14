<?php

use craft\db\Query;
use craft\elements\User;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\frequencies\Daily;
use verbb\events\models\FrequencyRepeatEnd;
use verbb\events\models\OccurrenceRange;

// A session saved as new from an occurrence leaves the series, and a duplicated event's sessions form a series of their
// own. Drafts, revisions and generated occurrences keep the series they belong to.

$appPath = getenv('VERBB_TEST_APP');
$userId = getenv('VERBB_TEST_CP_USER_ID');
$database = getenv('VERBB_TEST_DISPOSABLE_DATABASE');

if (!$appPath || !$userId || !$database) {
    throw new RuntimeException('Set VERBB_TEST_APP, VERBB_TEST_CP_USER_ID and VERBB_TEST_DISPOSABLE_DATABASE to a disposable, populated Craft test installation.');
}

$_SERVER['SCRIPT_FILENAME'] = $appPath . '/web/index.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_PORT'] = 80;
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ACCEPT'] = 'application/json';
$_SERVER['REQUEST_URI'] = '/' . (getenv('VERBB_TEST_CP_TRIGGER') ?: 'admin') . '/actions/elements/save';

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
$user = User::find()->id($userId)->one();
$check($user !== null && !$user->admin && $user->can('accessCp'), 'Use a non-admin CP user.');
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0];
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$group = static fn(int $id): ?string => (new Query())->select('groupUid')->from('{{%events_sessions}}')->where(['id' => $id])->scalar() ?: null;
$sessions = static fn(Event $event): array => Session::find()->ownerId($event->id)->siteId($siteId)->status(null)->drafts(null)->provisionalDrafts(null)->revisions(null)->orderBy(['events_sessions.startDate' => SORT_ASC, 'elements.id' => SORT_ASC])->all();
$groups = static fn(Event $event): array => array_values(array_unique(array_map(static fn(Session $session) => $group($session->id), $sessions($event))));
$addSeries = static function(Event $owner, string $start, int $count) use ($siteId, $save): void {
    $session = new Session([
        'primaryOwner' => $owner, 'owner' => $owner, 'siteId' => $siteId,
        'startDate' => new DateTime("$start 10:00"), 'endDate' => new DateTime("$start 11:00"),
        'frequency' => new Daily(['repeatCount' => 1, 'repeatEnd' => new FrequencyRepeatEnd(['type' => 'after', 'count' => $count])]),
    ]);
    $session->setIsFresh();
    $save($session);
};
$newEvent = static function(string $title) use ($type, $siteId, $save): Event {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-1 day')]);
    $save($event);

    return $event;
};
$fresh = static fn(int $id): Event => Event::find()->id($id)->siteId($siteId)->status(null)->drafts(null)->provisionalDrafts(null)->revisions(null)->one();
$duplicateAction = static function(Event|Session $source, array $params = []) use ($app): int {
    $app->controller = null;
    $app->request->setQueryParams([]);
    $app->request->setBodyParams($params + [
        $app->request->csrfParam => $app->request->getCsrfToken(),
        'elementId' => $source->id, 'elementType' => $source::class, 'siteId' => $source->siteId,
        'ownerId' => $source instanceof Session ? $source->getOwnerId() : null,
    ]);
    $data = $app->runAction('elements/duplicate')?->data ?? [];

    return $data['element']['id'] ?? throw new RuntimeException('Duplicate failed: ' . json_encode($data));
};
$transaction = $app->db->beginTransaction();

try {
    $app->userPermissions->saveUserPermissions($user->id, array_merge($app->userPermissions->getPermissionsByUserId($user->id), [
        'accessCp', 'accessPlugin-events', 'events-viewEvents:' . $type->uid, 'events-editEvents:' . $type->uid, 'events-createEvents:' . $type->uid,
        'events-viewSessions:' . $type->uid, 'events-editSessions:' . $type->uid, 'events-createSessions:' . $type->uid,
    ], array_map(static fn($site) => 'editSite:' . $app->sites->getSiteById($site)->uid, array_keys($type->getSiteSettings()))));
    $app->user->setIdentity($user);

    // Generated occurrences
    $event = $newEvent('Series');
    $addSeries($event, '2031-01-01', 3);
    $check(count($sessions($event)) === 3, 'Three occurrences are generated, got ' . count($sessions($event)) . '.');
    $series = $groups($event);
    $check(count($series) === 1 && $series[0] !== null, 'Generated occurrences share a group.');
    $group1 = $series[0];

    // Save as a new session
    $occurrences = $sessions($event);
    $newId = $duplicateAction($occurrences[1]);
    $check($group($newId) === null, 'A session saved as new from an occurrence leaves the series, got ' . json_encode($group($newId)) . '.');
    $check(!Session::find()->id($newId)->status(null)->one()->getIsRecurring(), 'It no longer shows as an occurrence.');
    $check(array_map(static fn(Session $session) => $group($session->id), $occurrences) === array_fill(0, 3, $group1), 'The original occurrences keep their group.');

    // From a provisional draft, as the edit page does once something has been changed
    $provisional = $app->drafts->createDraft($occurrences[1], $user->id, null, null, [], true);
    $check($group($provisional->id) === $group1, 'A session draft keeps the group.');
    $check($group($duplicateAction($provisional)) === null, 'A session saved as new from unsaved changes leaves the series.');

    // Bulk changes to the series leave the new session alone
    $startDate = static fn(int $id): string => (string)(new Query())->select('startDate')->from('{{%events_sessions}}')->where(['id' => $id])->scalar();
    $before = [$startDate($newId), $startDate($occurrences[2]->id)];
    $first = Session::find()->id($occurrences[0]->id)->status(null)->one();
    $first->occurrenceRange = new OccurrenceRange(['type' => OccurrenceRange::TYPE_ALL, 'startDateOffset' => 3600, 'endDateOffset' => 3600]);
    $save($first);
    $check($startDate($occurrences[2]->id) !== $before[1], 'Moving all occurrences moves the rest of the series.');
    $check($startDate($newId) === $before[0], 'Moving all occurrences leaves the new session alone.');

    // Applying a session's draft
    $draft = $app->drafts->createDraft(Session::find()->id($occurrences[2]->id)->status(null)->one(), $user->id);
    $app->drafts->applyDraft($draft);
    $check($group($occurrences[2]->id) === $group1, 'Applying a session draft keeps the group.');

    // Duplicating events: two series and a one-off session
    $event = $newEvent('Two series');
    $addSeries($event, '2031-02-01', 3);
    $addSeries($event, '2031-03-01', 2);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('2031-04-01 10:00'), 'endDate' => new DateTime('2031-04-01 11:00')]));
    $layout = static function(Event $event) use ($sessions, $group): string {
        $seen = [];

        return implode('', array_map(static function(Session $session) use ($group, &$seen) {
            $uid = $group($session->id);

            return $uid === null ? '-' : ($seen[$uid] ??= chr(65 + count($seen)));
        }, $sessions($event)));
    };
    $check($layout($event) === 'AAABB-', 'The fixture has two series and a one-off session: ' . $layout($event));
    $original = $groups($event);

    foreach (['a new event' => [], 'an unpublished event draft' => ['asUnpublishedDraft' => '1']] as $label => $params) {
        $copy = $fresh($duplicateAction($fresh($event->id), $params));
        $check($layout($copy) === 'AAABB-', "Saved as $label: the copies keep the shape of the series, got " . $layout($copy) . '.');
        $check(array_filter(array_intersect($groups($copy), $original)) === [], "Saved as $label: the copies aren't tied to the original's series.");
    }

    $provisional = $app->drafts->createDraft($fresh($event->id), $user->id, null, null, [], true);
    $copy = $fresh($duplicateAction($provisional));
    $check($layout($copy) === 'AAABB-' && array_filter(array_intersect($groups($copy), $original)) === [], 'An event saved as new from unsaved changes has its own series, got ' . $layout($copy) . '.');
    $check($layout($fresh($event->id)) === 'AAABB-' && $groups($event) === $original, 'The original event is unchanged.');

    // Event drafts: a changed series, a new series and a session saved as new, then applied
    $draft = $fresh($app->drafts->createDraft($fresh($event->id), $user->id)->id);
    $shared = $sessions($draft);
    $check($groups($draft) === $original, 'An event draft keeps the groups.');
    $start = $shared[0];
    $start->setOwner($draft);
    $start->occurrenceRange = new OccurrenceRange(['type' => OccurrenceRange::TYPE_ALL, 'startDateOffset' => 3600, 'endDateOffset' => 3600]);
    $start->occurrenceRange->updateSessions($start);
    $check($groups($draft) === $original, 'Occurrences copied into an event draft by a bulk change keep the groups.');
    $newInDraft = $duplicateAction($sessions($draft)[4], ['ownerId' => $draft->id]);
    $check($group($newInDraft) === null, 'A session saved as new in an event draft leaves the series.');
    $addSeries($draft, '2031-05-01', 2);
    $check($layout($draft) === 'AAABB--CC', 'The event draft has the new sessions, got ' . $layout($draft) . '.');
    $draftGroups = $groups($draft);
    $app->drafts->applyDraft($fresh($draft->id));
    $check($layout($fresh($event->id)) === 'AAABB--CC', 'Applying the event draft keeps every series, got ' . $layout($fresh($event->id)) . '.');
    $check($groups($event) === $draftGroups, 'Applying the event draft keeps the same groups.');

    // Revisions
    $revisionId = $app->revisions->createRevision($fresh($event->id), $user->id, null, [], true);
    $revision = $fresh($revisionId);
    $check($groups($revision) === $draftGroups, 'A revision keeps the groups.');
} finally {
    $transaction->rollBack();
}

echo "Passed $checks session group checks on PHP " . PHP_VERSION . ".\n";
