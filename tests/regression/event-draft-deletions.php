<?php

use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\services\Elements;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\elements\actions\DeleteSessions;

// Event drafts share the live event's sessions and ticket types. Deleting one from a draft only removes it from the
// draft, then from the live event once the draft is applied. Runs the control panel's own requests.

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
$_SERVER['REQUEST_URI'] = '/' . (getenv('VERBB_TEST_CP_TRIGGER') ?: 'admin') . '/actions/element-indexes/perform-action';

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
$utc = new DateTimeZone('UTC');

$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$addSession = static function(Event $owner, int $day, array $config = []) use ($siteId, $save, $utc): int {
    $session = new Session($config + [
        'primaryOwner' => $owner, 'owner' => $owner, 'siteId' => $siteId,
        'startDate' => new DateTime("2030-05-$day 10:00", $utc), 'endDate' => new DateTime("2030-05-$day 12:00", $utc),
    ]);
    $save($session);

    return $session->id;
};
$addTicketType = static function(Event $owner, string $title) use ($siteId, $save): int {
    $ticketType = new TicketType(['primaryOwner' => $owner, 'owner' => $owner, 'siteId' => $siteId, 'title' => $title, 'price' => 0]);
    $save($ticketType);

    return $ticketType->id;
};

// A live event with two one-off sessions, a series of five and two ticket types.
$build = static function() use ($type, $siteId, $save, $addSession, $addTicketType): array {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Draft deletions', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $oneOffs = [$addSession($event, 1), $addSession($event, 2)];
    $group = 'draft-deletions-' . $event->id;
    $series = array_map(static fn(int $day) => $addSession($event, $day, ['groupUid' => $group]), [10, 11, 12, 13, 14]);
    $ticketTypes = [$addTicketType($event, 'Adult'), $addTicketType($event, 'Child')];
    $event->updateTickets();

    return [$event->id, $oneOffs, $series, $ticketTypes];
};
$load = static fn(int $id): Event => Event::find()->id($id)->drafts(null)->provisionalDrafts(null)->siteId($siteId)->status(null)->one();
$draftOf = static fn(int $eventId, bool $provisional = false): Event => $load($app->drafts->createDraft($load($eventId), $user->id, null, null, [], $provisional)->id);
$request = static function(string $action, array $params) use ($app): array {
    $app->controller = null;
    $app->request->setQueryParams([]);
    $app->request->setBodyParams($params + [$app->request->csrfParam => $app->request->getCsrfToken()]);
    $response = $app->runAction($action);
    $data = $response?->data ?? [];
    $app->response->setStatusCode(200);

    return is_array($data) ? $data : iterator_to_array($data);
};

// The Sessions panel's own requests, and the ones a recurring session's edit page sends without an owner.
$sessionIndex = static fn(string $action, ?int $ownerId, array $params): array => $request("element-indexes/$action", $params + [
    'elementType' => Session::class, 'context' => $ownerId ? 'embedded-index' : 'index', 'source' => $ownerId ? '__IMP__' : '*',
    'baseCriteria' => $ownerId ? ['ownerId' => $ownerId] : [], 'criteria' => ['siteId' => $siteId, 'status' => null],
    'viewState' => ['mode' => 'table', 'static' => true],
]);
$deleteSessions = static fn(?int $ownerId, array $ids, array $params = []): ?string => $sessionIndex('perform-action', $ownerId, $params + [
    'elementAction' => DeleteSessions::class, 'elementIds' => $ids,
])['message'] ?? null;
$deleteTicketTypes = static fn(?int $ownerId, array $ids, string $action = 'delete'): array => $request("delete-elements/$action", [
    'elementType' => TicketType::class, 'elementIds' => $ids, 'siteId' => $siteId, 'ownerId' => $ownerId,
]);
$apply = static function(Event $draft) use ($request): void {
    $data = $request('elements/apply-draft', ['elementId' => $draft->id, 'elementType' => Event::class, 'siteId' => $draft->siteId, 'draftId' => $draft->draftId, 'provisional' => $draft->isProvisionalDraft]);

    if (isset($data['errors'])) {
        throw new RuntimeException('Applying the draft failed: ' . json_encode($data));
    }
};
$discard = static function(Event $draft) use ($request): void {
    $request('elements/delete-draft', ['elementId' => $draft->id, 'elementType' => Event::class, 'siteId' => $draft->siteId, 'draftId' => $draft->draftId, 'provisional' => $draft->isProvisionalDraft]);
};

// What an owner has, and which elements are in the trash.
$owned = static fn(string $class, int $ownerId): array => array_map('intval', $class::find()->ownerId($ownerId)->siteId($siteId)->status(null)->orderBy(['elements.id' => SORT_ASC])->ids());
$trashed = static fn(array $ids): array => array_map('intval', (new Query())->select(['id'])->from(Table::ELEMENTS)->where(['id' => $ids])->andWhere(['not', ['dateDeleted' => null]])->orderBy('id')->column());
$flagged = static fn(int $eventId): int => (int)(new Query())->from('{{%events_tickets}}')->where(['eventId' => $eventId])->andWhere(['or', ['deletedWithSession' => true], ['deletedWithType' => true]])->count();
$without = static fn(array $ids, array $removed): array => array_values(array_diff($ids, $removed));
$buy = static function(int $sessionId) use ($save): void {
    $ticket = Ticket::find()->sessionId($sessionId)->status(null)->one();
    $save(new PurchasedTicket(['eventId' => $ticket->eventId, 'sessionId' => $ticket->sessionId, 'ticketId' => $ticket->id, 'ticketTypeId' => $ticket->typeId]));
};
// A draft swaps a live session for its own copy when the session is edited with a recurring range.
$copySession = static function(int $sessionId, Event $draft) use ($app): int {
    $copy = $app->elements->duplicateElement(Session::find()->id($sessionId)->status(null)->one(), ['canonicalId' => $sessionId, 'primaryOwner' => $draft, 'owner' => $draft]);
    $app->db->createCommand()->delete(Table::ELEMENTS_OWNERS, ['elementId' => $sessionId, 'ownerId' => $draft->id])->execute();

    return $copy->id;
};

$transaction = $app->db->beginTransaction();

try {
    $permissions = ['accessCp', 'accessPlugin-events'];
    foreach (['viewEvents', 'editEvents', 'createEvents', 'deleteEvents', 'viewSessions', 'editSessions', 'createSessions', 'deleteSessions', 'viewTicketTypes', 'editTicketTypes', 'createTicketTypes', 'deleteTicketTypes'] as $permission) {
        $permissions[] = "events-$permission:$type->uid";
    }
    $app->userPermissions->saveUserPermissions($user->id, array_merge($app->userPermissions->getPermissionsByUserId($user->id), $permissions, array_map(static fn($id) => 'editSite:' . $app->sites->getSiteById($id)->uid, $siteIds)));
    $app->user->setIdentity($user);

    // Sessions, in named and provisional drafts, with every range and with several rows selected.
    [$eventId, $oneOffs, $series, $ticketTypes] = $build();
    $all = [...$oneOffs, ...$series];
    $custom = ['contentAction' => 'custom', 'contentActionStartDate' => ['date' => '2030-05-11', 'timezone' => 'UTC'], 'contentActionEndDate' => ['date' => '2030-05-13', 'timezone' => 'UTC']];
    $cases = [
        'one session' => [[$oneOffs[0]], [], [$oneOffs[0]]],
        'two sessions' => [$oneOffs, [], $oneOffs],
        'this occurrence' => [[$series[1]], ['contentAction' => 'single'], [$series[1]]],
        'this and future occurrences' => [[$series[2]], ['contentAction' => 'future'], array_slice($series, 2)],
        'this and future occurrences, with two selected' => [[$series[1], $series[3]], ['contentAction' => 'future'], array_slice($series, 1)],
        'all occurrences, with a one-off session selected' => [[$oneOffs[1], $series[2]], ['contentAction' => 'all'], [$oneOffs[1], ...$series]],
        'a custom range' => [[$series[0]], $custom, [$series[1], $series[2]]],
    ];

    foreach ($cases as $label => [$selected, $params, $removed]) {
        foreach ([false, true] as $provisional) {
            $case = $label . ($provisional ? ' (provisional draft)' : ' (named draft)');
            $draft = $draftOf($eventId, $provisional);
            $message = $deleteSessions($draft->id, $selected, $params);
            $check($trashed($all) === [], "$case: deleting from the draft must not trash the live event’s sessions; trashed " . json_encode($trashed($all)) . ' of ' . json_encode($all) . '.');
            $check($message === 'Sessions deleted.', "$case: the action must report success: " . json_encode($message));
            $check($owned(Session::class, $eventId) === $all && $flagged($eventId) === 0, "$case: the live event must keep its sessions and tickets.");
            $check($owned(Session::class, $draft->id) === $without($all, $removed), "$case: only the chosen sessions must leave the draft: " . json_encode($owned(Session::class, $draft->id)));
            $discard($draft);
            $check($owned(Session::class, $eventId) === $all && $trashed($all) === [], "$case: discarding the draft must keep the live event’s sessions.");
        }

        // Then again on its own event, applying the draft.
        [$appliedId, $appliedOneOffs, $appliedSeries] = $build();
        $appliedAll = [...$appliedOneOffs, ...$appliedSeries];
        $ids = array_combine($all, $appliedAll);
        $draft = $draftOf($appliedId, true);
        $deleteSessions($draft->id, array_map(static fn(int $id) => $ids[$id], $selected), $params);
        $apply($draft);
        $expected = array_map(static fn(int $id) => $ids[$id], $removed);
        $check($owned(Session::class, $appliedId) === $without($appliedAll, $expected), "$label: applying the draft must remove the sessions from the live event.");
        sort($expected);
        $check($trashed($appliedAll) === $expected, "$label: applying the draft must trash the sessions, and no others.");
    }

    // The panel shows the rows that are left, though its last listing was cached.
    $draft = $draftOf($eventId);
    $rows = static fn(array $data): array => preg_match_all('/<tr[^>]* data-id="(\d+)"/', $data['html'], $matches) ? array_map('intval', $matches[1]) : [];
    $check($rows($sessionIndex('get-elements', $draft->id, [])) === $all, 'The panel must list every session of the draft.');
    $listed = $rows($sessionIndex('perform-action', $draft->id, ['elementAction' => DeleteSessions::class, 'elementIds' => [$oneOffs[0]]]));
    $check($listed === $without($all, [$oneOffs[0]]), 'The panel must drop the removed session: ' . json_encode($listed));

    // A session with purchased tickets can't be deleted, so it can't be removed from a draft either.
    [$soldId, $oneOffs, $series] = $build();
    $all = [...$oneOffs, ...$series];
    $buy($oneOffs[0]);
    $buy($series[3]);
    $draft = $draftOf($soldId);
    $message = $deleteSessions($draft->id, [$oneOffs[0]]);
    $check(str_contains((string)$message, '1 purchased ticket.') && $owned(Session::class, $draft->id) === $all, 'Removing a session with purchased tickets from a draft must be refused with a count: ' . json_encode($message));
    $message = $deleteSessions($draft->id, [$oneOffs[1], $series[0]], ['contentAction' => 'all']);
    $check(str_contains((string)$message, '1 purchased ticket.') && $owned(Session::class, $draft->id) === [$oneOffs[0], $series[3]], 'Only the sessions without purchased tickets must leave the draft: ' . json_encode($message));
    $apply($draft);
    $check($owned(Session::class, $soldId) === [$oneOffs[0], $series[3]] && $trashed($all) === [$oneOffs[1], $series[0], $series[1], $series[2], $series[4]], 'Applying the draft must keep the sessions with purchased tickets.');

    // Tickets bought after the session was removed from the draft keep the session when the draft is applied.
    [$soldId, $oneOffs, $series] = $build();
    $draft = $draftOf($soldId);
    $deleteSessions($draft->id, $oneOffs);
    $buy($oneOffs[0]);
    $apply($draft);
    $check($owned(Session::class, $soldId) === [$oneOffs[0], ...$series] && $trashed($oneOffs) === [$oneOffs[1]], 'A session sold since it was removed from the draft must stay when the draft is applied.');

    // The draft's own sessions and ticket types are deleted themselves, and never reach the live event.
    [$eventId, $oneOffs, $series, $ticketTypes] = $build();
    $all = [...$oneOffs, ...$series];
    $draft = $draftOf($eventId);
    $draftSession = $addSession($draft, 20);
    $draftTicketType = $addTicketType($draft, 'Draft only');
    $deleteSessions($draft->id, [$draftSession, $oneOffs[0]]);
    $deleteTicketTypes($draft->id, [$draftTicketType, $ticketTypes[0]]);
    $check($trashed([$draftSession, $draftTicketType, ...$all, ...$ticketTypes]) === [$draftSession, $draftTicketType], 'A session and ticket type created in the draft must be trashed, without the live ones selected with them.');
    $apply($draft);
    $check($owned(Session::class, $eventId) === $without($all, [$oneOffs[0]]) && $owned(TicketType::class, $eventId) === [$ticketTypes[1]], 'Applying the draft must not bring them to the live event.');

    // A draft's own copy of a live session, made when it's edited in the draft, stands for the live session.
    [$eventId, $oneOffs, $series] = $build();
    $all = [...$oneOffs, ...$series];
    $draft = $draftOf($eventId);
    $copyId = $copySession($oneOffs[0], $draft);
    $deleteSessions($draft->id, [$copyId]);
    $check($trashed([...$all, $copyId]) === [$copyId], 'Deleting the draft’s copy must keep the live session.');
    $apply($draft);
    $check($owned(Session::class, $eventId) === $without($all, [$oneOffs[0]]), 'Applying the draft must then remove the live session.');

    [$soldId, $oneOffs, $series] = $build();
    $buy($oneOffs[0]);
    $draft = $draftOf($soldId);
    $deleteSessions($draft->id, [$copySession($oneOffs[0], $draft)]);
    $apply($draft);
    $check($owned(Session::class, $soldId) === [...$oneOffs, ...$series], 'A live session with purchased tickets must stay after its copy in the draft is deleted and applied.');

    // Ticket types, through Craft's own delete requests.
    foreach ([false, true] as $provisional) {
        foreach ([1, 2] as $count) {
            $case = "$count ticket type(s)" . ($provisional ? ' (provisional draft)' : ' (named draft)');
            [$eventId, , , $ticketTypes] = $build();
            $draft = $draftOf($eventId, $provisional);
            $selected = array_slice($ticketTypes, 0, $count);
            $check($deleteTicketTypes($draft->id, $selected, 'deletion-blockers')['totalElements'] === 0, "$case: Craft must not count shared ticket types as being deleted.");
            $deleteTicketTypes($draft->id, $selected);
            $check($trashed($ticketTypes) === [] && $owned(TicketType::class, $eventId) === $ticketTypes && $flagged($eventId) === 0, "$case: the live event must keep its ticket types and tickets; trashed " . json_encode($trashed($ticketTypes)) . '.');
            $check($owned(TicketType::class, $draft->id) === $without($ticketTypes, $selected), "$case: the ticket types must leave the draft.");
            $discard($draft);
            $check($trashed($ticketTypes) === [] && $owned(TicketType::class, $eventId) === $ticketTypes, "$case: discarding the draft must keep the live event’s ticket types.");
            $draft = $draftOf($eventId, $provisional);
            $deleteTicketTypes($draft->id, $selected);
            $apply($draft);
            $check($trashed($ticketTypes) === $selected && $owned(TicketType::class, $eventId) === $without($ticketTypes, $selected), "$case: applying the draft must trash the ticket types.");
        }
    }

    // The Ticket Types panel drops a removed row too, though its last listing was cached.
    [$eventId, , , $ticketTypes] = $build();
    $draft = $draftOf($eventId);
    $listTicketTypes = static fn(): array => $rows($request('element-indexes/get-elements', [
        'elementType' => TicketType::class, 'context' => 'embedded-index', 'source' => '__IMP__', 'baseCriteria' => ['ownerId' => $draft->id],
        'criteria' => ['siteId' => $siteId, 'status' => null], 'viewState' => ['mode' => 'table', 'static' => true],
    ]));
    $check($listTicketTypes() === $ticketTypes, 'The panel must list every ticket type of the draft.');
    $deleteTicketTypes($draft->id, [$ticketTypes[0]]);
    $check($listTicketTypes() === [$ticketTypes[1]], 'The panel must drop the removed ticket type: ' . json_encode($listTicketTypes()));

    // Outside a draft, deleting still deletes straight away.
    [$eventId, $oneOffs, $series, $ticketTypes] = $build();
    $check($deleteSessions($eventId, [$oneOffs[0]]) === 'Sessions deleted.' && $trashed($oneOffs) === [$oneOffs[0]], 'Deleting from the live event must trash the session.');
    $check($deleteSessions(null, [$series[3]], ['contentAction' => 'future']) === 'Sessions deleted.' && $trashed($series) === [$series[3], $series[4]], 'Deleting without an owner must trash the sessions.');
    $deleteTicketTypes($eventId, [$ticketTypes[0]]);
    $check($trashed($ticketTypes) === [$ticketTypes[0]], 'Deleting from the live event must trash the ticket type.');
    $deleteTicketTypes(null, [$ticketTypes[1]]);
    $check($trashed($ticketTypes) === $ticketTypes, 'Deleting without an owner must trash the ticket type.');

    // Ticket type queries take the rest of Craft's nested query criteria, as session queries do.
    [$eventId, , , $ticketTypes] = $build();
    $draft = $draftOf($eventId);
    $query = static fn() => TicketType::find()->siteId($siteId)->status(null)->ownerId([$eventId, $draft->id]);
    $check($query()->fieldId(null)->field(null)->exists() && !$query()->fieldId(1)->exists() && !$query()->field('tickets')->exists(), 'Ticket types belong to no field.');
    $owners = static fn($query): array => array_values(array_unique(array_map(static fn(TicketType $ticketType) => $ticketType->getOwnerId(), $query->all())));
    $check($owners($query()->ownerId($draft->id)) === [$draft->id] && $owners($query()->ownerId($draft->id)->allowOwnerDrafts(false)) === [] && $owners($query()->ownerId($eventId)->allowOwnerDrafts(false)->allowOwnerRevisions(false)) === [$eventId], 'Draft owners can be left out.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

// Caches are cleared once a save is committed, so these run outside the transaction above.
$eventId = null;

try {
    // Saving a shared ticket type from a draft still changes the live one, so cached listings of the live event must go.
    [$eventId, , , $ticketTypes] = $build();
    $draft = $draftOf($eventId);
    $app->elements->startCollectingCacheInfo();
    TicketType::find()->eventId($eventId)->siteId($siteId)->all();
    [$dependency] = $app->elements->stopCollectingCacheInfo();
    $app->cache->set('live-ticket-types', 'cached', 60, $dependency);
    $check($app->cache->get('live-ticket-types') === 'cached', 'The live event’s ticket types must be cached.');

    $cleared = [];
    $app->elements->on(Elements::EVENT_INVALIDATE_CACHES, static function($event) use ($app, &$cleared): void {
        if ($event->element instanceof Event) {
            $cleared[] = [$event->element->id, $app->db->getTransaction() === null, $event->element->getIsRevision()];
        }
    });
    $request('elements/save', ['elementType' => TicketType::class, 'elementId' => $ticketTypes[0], 'siteId' => $siteId, 'ownerId' => $draft->id, 'title' => 'Renamed']);
    $check(TicketType::find()->id($ticketTypes[0])->siteId($siteId)->status(null)->one()->title === 'Renamed', 'The ticket type must be saved.');
    $check($app->cache->get('live-ticket-types') === false, 'Saving a ticket type from a draft must clear the live event’s cached ticket types.');
    $check(in_array([$eventId, true, false], $cleared, true) && !in_array([$eventId, false, false], $cleared, true), 'The live event’s caches must be cleared after the save is committed: ' . json_encode($cleared));

    // A revision gets its own copies of the ticket types. Saving those has nothing of the live event's to clear.
    $cleared = [];
    $revisionId = $app->revisions->createRevision($load($eventId), $user->id, force: true);
    $check((new Query())->from('{{%events_ticket_types}}')->where(['primaryOwnerId' => $revisionId])->count() == 2, 'The revision must have its own ticket types.');
    $check(count(array_filter($cleared, static fn(array $clear): bool => $clear[0] === $revisionId)) === 1, 'Only Craft must clear the revision’s caches, once: ' . json_encode($cleared));
} finally {
    if ($eventId) {
        $app->elements->deleteElementById($eventId, Event::class, null, true);
    }
}

echo "Passed $checks event draft deletion checks on PHP " . PHP_VERSION . ".\n";
