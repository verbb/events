<?php

use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\helpers\Db;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use yii\base\Event as YiiEvent;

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
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteIds = array_map('intval', array_keys($type->getSiteSettings()));
$siteId = $siteIds[0];
$app->sites->setCurrentSite($siteId);

$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$session = static function(Event $owner, int $day, array $config = []) use ($siteId, $save): Session {
    $session = new Session($config + [
        'primaryOwner' => $owner, 'owner' => $owner, 'siteId' => $siteId,
        'startDate' => new DateTime("2030-01-$day 10:00:00 UTC"), 'endDate' => new DateTime("2030-01-$day 11:00:00 UTC"),
    ]);
    $save($session);

    return $session;
};
$request = static function(Event $source, string $action, array $params) use ($app): array {
    $app->controller = null;
    $app->request->setQueryParams([]);
    $app->request->setBodyParams($params + [
        $app->request->csrfParam => $app->request->getCsrfToken(),
        'elementId' => $source->id, 'elementType' => Event::class, 'siteId' => $source->siteId,
        'draftId' => $source->draftId, 'provisional' => $source->draftId === null || $source->isProvisionalDraft,
    ]);
    $result = $app->runAction('elements/' . $action)?->data ?? [];

    if (isset($result['errors'])) {
        throw new RuntimeException("$action failed: " . json_encode($result['errors']));
    }

    return $result;
};
$loadDraft = static fn(int $draftElementId): Event => Event::find()->id($draftElementId)->drafts(null)->provisionalDrafts(null)->siteId($siteId)->status(null)->one();
$owned = static fn(int $ownerId): array => (new Query())
    ->select(['eo.elementId', 'eo.sortOrder'])
    ->from(['eo' => Table::ELEMENTS_OWNERS])
    ->innerJoin(['s' => '{{%events_sessions}}'], '[[s.id]] = [[eo.elementId]]')
    ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[s.id]]')
    ->where(['eo.ownerId' => $ownerId, 'e.dateDeleted' => null])
    ->orderBy(['eo.sortOrder' => SORT_ASC])
    ->pairs();
$titles = static fn(array $ids): array => (new Query())->select(['elementId', 'title'])->from(Table::ELEMENTS_SITES)->where(['elementId' => $ids, 'siteId' => $siteId])->orderBy('elementId')->pairs();
$updated = static fn(array $ids): array => (new Query())->select(['id', 'dateUpdated'])->from(Table::ELEMENTS)->where(['id' => $ids])->orderBy('id')->pairs();

$savedIds = [];
YiiEvent::on(Session::class, Session::EVENT_AFTER_SAVE, static function($event) use (&$savedIds): void {
    if (!$event->sender->propagating) {
        $savedIds[] = $event->sender->id;
    }
});

$transaction = $app->db->beginTransaction();

try {
    $app->userPermissions->saveUserPermissions($user->id, array_merge($app->userPermissions->getPermissionsByUserId($user->id), [
        'accessCp', 'accessPlugin-events', 'events-viewEvents:' . $type->uid, 'events-editEvents:' . $type->uid,
        'events-createEvents:' . $type->uid, 'events-viewSessions:' . $type->uid, 'events-editSessions:' . $type->uid,
        'events-createSessions:' . $type->uid, 'events-deleteSessions:' . $type->uid,
    ], array_map(static fn($site) => 'editSite:' . $app->sites->getSiteById($site)->uid, $siteIds)));
    $app->user->setIdentity($user);

    // Session titles can include the event's title, so they show when a session was last saved.
    $type->sessionTitleFormat = '{event.title} {startDate|date("Y-m-d")}';

    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Original', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $first = $session($event, 1);
    $second = $session($event, 2, ['enabled' => false]);
    $third = $session($event, 3, ['capacity' => 5]);
    $fourth = $session($event, 4);
    $ids = [$first->id, $second->id, $third->id, $fourth->id];
    $past = '2020-01-01 00:00:00';
    Db::update(Table::ELEMENTS, ['dateUpdated' => $past], ['id' => $ids], updateTimestamp: false);
    $liveTitles = $titles($ids);

    // The first autosave creates the provisional draft, and Craft posts `*` once a nested session is added or moved.
    $request($event, 'save-draft', ['title' => 'Draft edit 1', 'allSessions' => '*']);
    $draft = Event::find()->draftOf($event->id)->provisionalDrafts()->siteId($siteId)->status(null)->one();
    $check($draft !== null && $draft->title === 'Draft edit 1', 'The autosave must create the provisional draft.');
    $check(array_keys($owned($draft->id)) === $ids, 'The draft must own every session of the event, disabled ones included.');

    foreach (['allSessions', 'sessions'] as $attribute) {
        $savedIds = [];
        $request($loadDraft($draft->id), 'save-draft', ['title' => "Draft edit $attribute", $attribute => '*']);
        $draft = $loadDraft($draft->id);
        $check($draft->title === "Draft edit $attribute", "An autosave posting $attribute must save the draft.");
        $check($draft->isAttributeModified('allSessions') && $draft->isAttributeModified('sessions'), "An autosave posting $attribute must record the session change on the draft.");
        $check($owned($draft->id) === array_combine($ids, [1, 2, 3, 4]), "An autosave posting $attribute must keep the draft's sessions and their order.");
        $check($savedIds === [], "An autosave posting $attribute must not save the event's unchanged sessions; saved " . count($savedIds) . ' of 4.');
    }

    $check(array_unique($updated($ids)) === [$ids[0] => $past] && $titles($ids) === $liveTitles, 'Draft autosaves must leave the live sessions alone.');

    // Sessions added to, moved in and removed from the draft are written by their own requests, between autosaves.
    $added = $session($loadDraft($draft->id), 5);
    Db::update(Table::ELEMENTS_OWNERS, ['sortOrder' => 9], ['ownerId' => $draft->id, 'elementId' => $first->id], updateTimestamp: false);
    Db::delete(Table::ELEMENTS_OWNERS, ['ownerId' => $draft->id, 'elementId' => $third->id]);
    $savedIds = [];
    $request($loadDraft($draft->id), 'save-draft', ['title' => 'Draft edit 3', 'allSessions' => '*']);
    $expected = [$second->id => 1, $fourth->id => 2, $added->id => 3, $first->id => 4];
    $check($owned($draft->id) === $expected, 'An autosave must keep added, moved and removed sessions, and close gaps in their order: ' . json_encode($owned($draft->id)));
    $check($savedIds === [], 'Added and moved sessions must not be saved again by the autosave.');
    $check($owned($event->id) === array_combine($ids, [1, 2, 3, 4]), 'The live event must keep its own sessions and order.');

    // Sessions set on the draft by code are all saved, whether or not the marker is set as well.
    $draft = $loadDraft($draft->id);
    $sessions = $draft->getAllSessions()->values()->all();
    $sessions[] = new Session(['primaryOwner' => $draft, 'owner' => $draft, 'siteId' => $siteId, 'startDate' => new DateTime('2030-01-06 10:00:00 UTC'), 'endDate' => new DateTime('2030-01-06 11:00:00 UTC')]);
    $draft->setAttributes(['allSessions' => '*'], false);
    $draft->setSessions($sessions);
    $savedIds = [];
    $save($draft);
    $check(count($savedIds) === 5 && count($owned($draft->id)) === 5, 'Sessions set in code must all be saved, including a new one; saved ' . count($savedIds) . ' of 5.');

    $draft = $loadDraft($draft->id);
    $draft->setDirtyAttributes(['allSessions']);
    $savedIds = [];
    $save($draft);
    $check(count($savedIds) === 5, 'Marking sessions as changed in code must still save them all.');

    // Applying the draft saves its sessions once more, so titles built from the event match what is published.
    $savedIds = [];
    $request($loadDraft($draft->id), 'apply-draft', ['title' => 'Published', 'allSessions' => '*']);
    $event = Event::find()->id($event->id)->siteId($siteId)->one();
    $published = $owned($event->id);
    $check($event->title === 'Published' && count($published) === 5, 'Applying the draft must publish the event and its five sessions.');
    $check(array_slice(array_keys($published), 0, 2) === [$second->id, $fourth->id] && !isset($published[$third->id]) && Session::find()->id($third->id)->status(null)->one() === null, 'Applying the draft must publish the new order and remove the deleted session.');
    $publishedTitles = $titles(array_keys($published));
    $check(array_filter($publishedTitles, static fn($title) => !str_starts_with($title, 'Published 2030-01-0')) === [], 'Published session titles must use the published event title: ' . json_encode($publishedTitles));
    $check(Session::find()->id($second->id)->status(null)->one()->enabled === false, 'A disabled session must stay disabled.');

    // A new event is an unpublished draft until it is created, with sessions saved before its title is final.
    $new = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Working title', 'postDate' => new DateTime('-1 day')]);
    $check($app->drafts->saveElementAsDraft($new, $user->id, null, null, false), 'The unpublished draft must save.');
    $newSessions = [$session($new, 7), $session($new, 8)];
    $savedIds = [];
    $request($loadDraft($new->id), 'save-draft', ['title' => 'Almost final', 'allSessions' => '*', 'provisional' => false]);
    $check($savedIds === [], 'Autosaving a new event must not save its existing sessions again.');
    $request($loadDraft($new->id), 'apply-draft', ['title' => 'Final', 'allSessions' => '*', 'provisional' => false]);
    $new = Event::find()->id($new->id)->siteId($siteId)->one();
    $check($new !== null && !$new->getIsDraft() && count($owned($new->id)) === 2, 'Creating the event must publish it with its sessions.');
    $check(array_values($titles(array_column($newSessions, 'id'))) === ['Final 2030-01-07', 'Final 2030-01-08'], 'Session titles of a new event must use its final title.');

    // A page reload drops the marker, so the sessions changed before it must still be published with the new title.
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Original', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $ids = [$session($event, 10)->id, $session($event, 11, ['enabled' => false])->id];
    $request($event, 'save-draft', ['title' => 'Original', 'allSessions' => '*']);
    $draft = Event::find()->draftOf($event->id)->provisionalDrafts()->siteId($siteId)->status(null)->one();
    $session($draft, 12);
    $request($loadDraft($draft->id), 'save-draft', ['title' => 'Retitled', 'allSessions' => '*']);
    $request($loadDraft($draft->id), 'apply-draft', ['title' => 'Retitled']);
    $published = array_values($titles(array_keys($owned($event->id))));
    $check($published === ['Retitled 2030-01-10', 'Retitled 2030-01-11', 'Retitled 2030-01-12'], 'Applying the draft after a reload must still update every session title: ' . json_encode($published));

    $new = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Working title', 'postDate' => new DateTime('-1 day')]);
    $check($app->drafts->saveElementAsDraft($new, $user->id, null, null, false), 'The unpublished draft must save.');
    $session($new, 13);
    $session($new, 14, ['enabled' => false]);
    $request($loadDraft($new->id), 'save-draft', ['title' => 'Retitled', 'allSessions' => '*', 'provisional' => false]);
    $request($loadDraft($new->id), 'apply-draft', ['title' => 'Retitled', 'provisional' => false]);
    $published = array_values($titles(array_keys($owned($new->id))));
    $check($published === ['Retitled 2030-01-13', 'Retitled 2030-01-14'], 'Creating an event after a reload must still update every session title: ' . json_encode($published));

    // When a save is refused, Craft saves the draft again without validation to keep the edits, still as if it's applying it.
    $refuse = static function(Event $source, array $params) use ($request, $check): void {
        try {
            $request($source, 'apply-draft', $params + ['expiryDate' => '2020-01-01 00:00:00']);
        } catch (RuntimeException $e) {
            $check(str_contains($e->getMessage(), 'Expiry Date'), 'The save must be refused for its expiry date: ' . $e->getMessage());

            return;
        }

        throw new RuntimeException('Applying a draft that expires before its post date must be refused.');
    };
    $type->ticketTitleFormat = '{type.title} - {session.title}';
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Original', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $ids = [$session($event, 15)->id, $session($event, 16, ['enabled' => false])->id];
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 25, 'capacity' => 20]);
    $save($ticketType);
    Event::find()->id($event->id)->siteId($siteId)->one()->updateTickets();
    $ticketIds = Ticket::find()->eventId($event->id)->status(null)->ids();
    $descriptions = static fn(): array => (new Query())->select(['id', 'description'])->from('{{%commerce_purchasables}}')->where(['id' => $ticketIds])->orderBy('id')->pairs();
    $request($event, 'save-draft', ['title' => 'Original', 'allSessions' => '*']);
    $draft = Event::find()->draftOf($event->id)->provisionalDrafts()->siteId($siteId)->status(null)->one();
    $added = $session($draft, 17);
    $liveIds = array_merge($ids, $ticketIds, [$event->id]);
    Db::update(Table::ELEMENTS, ['dateUpdated' => $past], ['id' => $liveIds], updateTimestamp: false);
    $live = [$titles($ids), $updated($liveIds), $descriptions(), $owned($event->id)];
    $check(count($ticketIds) === 2 && in_array('Adult - Original 2030-01-15', $live[2], true), 'The live event must have tickets named after its sessions: ' . json_encode($live[2]));

    // With and without the marker, which a page reload drops
    foreach ([['allSessions' => '*'], []] as $marker) {
        $savedIds = [];
        $refuse($loadDraft($draft->id), ['title' => 'Refused'] + $marker);
        $check($titles($ids) === $live[0], 'A refused save must leave the live session titles alone: ' . json_encode($titles($ids)));
        $check($descriptions() === $live[2], 'A refused save must leave the live ticket names alone: ' . json_encode($descriptions()));
        $check($updated($liveIds) === $live[1] && $savedIds === [], 'A refused save must not save the live sessions; saved ' . count($savedIds) . '.');
        $check($owned($event->id) === $live[3] && $owned($draft->id) === array_combine([...$ids, $added->id], [1, 2, 3]), 'A refused save must keep the sessions of both the live event and the draft.');
        $check($loadDraft($draft->id)->title === 'Refused' && $loadDraft($draft->id)->isAttributeModified('allSessions'), 'A refused save must keep the edits on the draft.');
    }

    // Once it's corrected, the save publishes the sessions with the new title, even if the page was reloaded since.
    $request($loadDraft($draft->id), 'apply-draft', ['title' => 'Corrected', 'expiryDate' => '']);
    $published = array_values($titles(array_keys($owned($event->id))));
    $check($published === ['Corrected 2030-01-15', 'Corrected 2030-01-16', 'Corrected 2030-01-17'], 'Correcting a refused save must update every session title: ' . json_encode($published));
    $check(in_array('Adult - Corrected 2030-01-15', $descriptions(), true), 'Correcting a refused save must update the ticket names: ' . json_encode($descriptions()));

    // The same for a new event that's refused the first time.
    $new = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Working title', 'postDate' => new DateTime('-1 day')]);
    $check($app->drafts->saveElementAsDraft($new, $user->id, null, null, false), 'The unpublished draft must save.');
    $session($new, 18);
    $session($new, 19, ['enabled' => false]);
    $savedIds = [];
    $refuse($loadDraft($new->id), ['title' => 'Refused', 'allSessions' => '*', 'provisional' => false]);
    $check($savedIds === [] && count($owned($new->id)) === 2, 'Refusing to create an event must keep its sessions without saving them; saved ' . count($savedIds) . '.');
    $request($loadDraft($new->id), 'apply-draft', ['title' => 'Created', 'expiryDate' => '', 'provisional' => false]);
    $published = array_values($titles(array_keys($owned($new->id))));
    $check($published === ['Created 2030-01-18', 'Created 2030-01-19'], 'Creating an event after a refusal must update every session title: ' . json_encode($published));

    // A draft that never changed its sessions doesn't need to save them when it's applied.
    $savedIds = [];
    $request($event, 'save-draft', ['title' => 'Title only']);
    $draft = Event::find()->draftOf($event->id)->provisionalDrafts()->siteId($siteId)->status(null)->one();
    $request($draft, 'apply-draft', ['title' => 'Title only']);
    $check(Event::find()->id($event->id)->siteId($siteId)->one()->title === 'Title only' && $savedIds === [], 'A title change must not save the sessions; saved ' . count($savedIds) . '.');

    // The marker only counts for the save it was posted with.
    $draft = $app->drafts->createDraft($event, $user->id, null, null, [], true);
    $draft->setAttributes(['allSessions' => '*'], false);
    $save($draft);
    $draft->setDirtyAttributes(['allSessions']);
    $savedIds = [];
    $save($draft);
    $check(count($savedIds) === 3, 'Marking sessions as changed in code must save them all after a marked save; saved ' . count($savedIds) . ' of 3.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks event session draft save checks on PHP " . PHP_VERSION . ".\n";
