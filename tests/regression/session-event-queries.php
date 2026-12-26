<?php

use craft\elements\db\ElementQuery;
use craft\helpers\StringHelper;
use craft\models\GqlSchema;
use verbb\events\elements\actions\DeleteSessions;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\Events;
use yii\base\InvalidConfigException;
use yii\log\Logger;

// Sessions and ticket types from one query load their events together, wherever the events are read: GraphQL lists,
// deleting or restoring an event, and deleting a series. Each event is still the one that loading it by ID returns.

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
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ACCEPT'] = 'application/json';
$_SERVER['REQUEST_URI'] = '/actions/graphql/api';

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
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteIds = array_keys($type->getSiteSettings());
$siteId = (int)$siteIds[0];
$app->sites->setCurrentSite($siteId);
$admin = craft\elements\User::find()->admin()->status(null)->one();
$check($admin !== null, 'An admin is required.');
$app->request->setIsCpRequest(false);
$previousCache = $app->config->general->enableGraphqlCaching;
$app->config->general->enableGraphqlCaching = false;
$scope = ["eventsEventTypes.$type->uid:read"];

foreach ($siteIds as $id) {
    $scope[] = 'sites.' . $app->sites->getSiteById($id)->uid . ':read';
}

$schema = new GqlSchema(['name' => 'Session event queries', 'uid' => StringHelper::UUID(), 'isPublic' => true, 'scope' => $scope]);
$app->gql->flushCaches();
$app->gql->setActiveSchema($schema);
$execute = static function(string $query) use ($app, $schema, $check): array {
    $result = $app->gql->executeQuery($schema, $query, [], null, true);
    $check(empty($result['errors']), 'GraphQL execution failed: ' . json_encode($result['errors'] ?? []));

    return $result['data'];
};
$app->db->enableLogging = true;
$app->db->enableProfiling = true;
$logger = Yii::getLogger();
$logger->flushInterval = PHP_INT_MAX;
// Returns how many queries `$run` takes, and how many of them load events, which are the only ones to select a post date.
$count = static function(callable $run) use ($logger): array {
    $logger->messages = [];
    $run();
    $queries = array_column(array_filter($logger->messages, static fn($message) => $message[1] === Logger::LEVEL_PROFILE_BEGIN && in_array($message[2], ['yii\db\Command::query', 'yii\db\Command::execute'], true)), 0);

    return [count($queries), count(preg_grep('/^SELECT ((?!FROM).)*events_events\W+postDate/', $queries))];
};
$fixture = static function(string $title, int $sessions, int $types = 1, array $config = []) use ($type, $siteId, $save): Event {
    $event = new Event($config + ['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $groupUid = StringHelper::UUID();

    for ($i = 0; $i < $sessions; $i++) {
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'groupUid' => $groupUid, 'startDate' => new DateTime("+1 month +$i days"), 'endDate' => new DateTime("+1 month +$i days +2 hours")]));
    }

    for ($i = 0; $i < $types; $i++) {
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => "Type $i", 'price' => 10, 'capacity' => null]));
    }

    return $event;
};
// Any status, draft, revision or trash state, as the owner getters allow
$any = static fn(ElementQuery $query): ElementQuery => $query->status(null)->drafts(null)->provisionalDrafts(null)->revisions(null)->trashed(null);

$transaction = $app->db->beginTransaction();

try {
    $small = $fixture('Small series', 3, 2);
    $large = $fixture('Large series', 12, 6);

    // GraphQL lists of one event's sessions or ticket types take the same number of queries at any length.
    foreach (['eventsSessions' => [3, 12], 'eventsTicketTypes' => [2, 6]] as $root => $rows) {
        foreach (['id', 'id event { id title }'] as $fields) {
            $counts = [];

            foreach ([$small, $large] as $i => $event) {
                $query = "{ $root(eventId: $event->id, siteId: $siteId) { $fields } }";
                // Run it once first, so schema building and table lookups aren't counted
                $data = $execute($query)[$root];
                $check(count($data) === $rows[$i], "$root returns every row.");
                $check($fields === 'id' || array_unique(array_map(static fn($row) => $row['event']['title'], $data)) === [$event->title], "$root returns each row’s event.");
                $counts[] = $count(static fn() => $execute($query));
            }

            $check($counts[0] === $counts[1], "$root { $fields } takes the same queries for {$rows[0]} and {$rows[1]} rows, got {$counts[0][0]} and {$counts[1][0]}.");
        }
    }

    // A timetable across events checks each event once, but loads them together.
    $timetable = [];

    foreach (range(1, 6) as $i) {
        $timetable[] = $fixture("Timetable $i", 2)->id;
    }

    $query = static fn(array $ids): string => "{ eventsSessions(siteId: $siteId, eventId: [" . implode(',', $ids) . ']) { id event { id } } }';
    $data = $execute($query($timetable))['eventsSessions'];
    $expected = Session::find()->eventId($timetable)->siteId($siteId)->asArray()->all();
    $check(array_column($data, 'id') === array_map(static fn($row) => (string)$row['id'], $expected) && array_map(static fn($row) => (int)$row['event']['id'], $data) === array_map(static fn($row) => (int)$row['ownerId'], $expected), 'Each session in a timetable has its own event.');
    $execute($query(array_slice($timetable, 0, 2)));
    [$two, $twoLoads] = $count(static fn() => $execute($query(array_slice($timetable, 0, 2))));
    [$six, $sixLoads] = $count(static fn() => $execute($query($timetable)));
    $check($twoLoads === 1 && $sixLoads === 1, "A timetable loads its events in one query, got $twoLoads for 2 events and $sixLoads for 6.");
    $check($six - $two <= 4, "A timetable adds no more than one query for each event, got $two for 2 events and $six for 6.");

    // Tickets reach the event through their sessions, which are loaded together.
    foreach ([$small, $large] as $event) {
        $event->updateTickets();
    }

    $query = static fn(Event $event): string => "{ eventsTickets(eventId: $event->id, siteId: $siteId) { id session { id title } } }";
    $counts = [];

    foreach ([$small, $large] as $event) {
        $data = $execute($query($event))['eventsTickets'];
        $sessionIds = array_column(Ticket::find()->eventId($event->id)->siteId($siteId)->asArray()->all(), 'sessionId', 'id');
        $check(count($data) === count($sessionIds) && array_column(array_map(static fn($row) => ['id' => $row['id'], 'session' => (int)$row['session']['id']], $data), 'session', 'id') == $sessionIds, 'Each ticket has its own session.');
        $counts[] = $count(static fn() => $execute($query($event)));
    }

    $check($counts[0][1] === $counts[1][1], "Tickets with their session load events in the same number of queries for 3 and 12 sessions, got {$counts[0][1]} and {$counts[1][1]}.");
    $check($counts[1][0] - $counts[0][0] <= 9, "Tickets with their session add no more than one query for each session, got {$counts[0][0]} for 3 and {$counts[1][0]} for 12.");

    // Deleting and restoring an event, and deleting a series, load the event as often for 12 sessions as for 3.
    $app->user->setIdentity($admin);
    $live = static fn(Event $event): array => [Session::find()->eventId($event->id)->siteId($siteId)->status(null)->count(), TicketType::find()->eventId($event->id)->siteId($siteId)->status(null)->count()];
    $deleteSeries = static function(Event $event) use ($siteId): bool {
        $first = Session::find()->eventId($event->id)->siteId($siteId)->status(null)->orderBy(['startDate' => SORT_ASC])->ids()[0];

        return (new DeleteSessions(['contentAction' => 'all']))->performAction(Session::find()->id($first)->siteId($siteId)->status(null));
    };
    $actions = [
        'Deleting an event' => [static fn(Event $event) => $app->elements->deleteElement($event), [[0, 0], [0, 0]]],
        'Restoring an event' => [static fn(Event $event) => $app->elements->restoreElement($event), [[3, 2], [12, 6]]],
        'Deleting a series' => [$deleteSeries, [[0, 2], [0, 6]]],
    ];

    foreach ($actions as $label => [$action, $expected]) {
        $counts = [];

        foreach ([$small, $large] as $i => $event) {
            $event = Event::find()->id($event->id)->siteId($siteId)->status(null)->trashed(null)->one();
            $done = false;
            $counts[] = $count(static function() use ($action, $event, &$done): void {
                $done = $action($event);
            })[1];
            $check($done && $live($event) == $expected[$i], "$label works.");
        }

        $check($counts[0] === $counts[1], "$label loads events in the same number of queries for 3 and 12 sessions, got {$counts[0]} and {$counts[1]}.");
    }

    // One result with every kind of owner: live, disabled, pending, expired, trashed, a draft, a provisional draft and a revision
    $canonical = $fixture('Canonical', 2, 2);
    $owners = [
        $canonical,
        $fixture('Disabled', 1, 1, ['enabled' => false]),
        $fixture('Pending', 1, 1, ['postDate' => new DateTime('+1 week')]),
        $fixture('Expired', 1, 1, ['expiryDate' => new DateTime('-1 hour')]),
    ];

    foreach ([false, true] as $provisional) {
        $draft = $app->drafts->createDraft($canonical, $admin->id, null, null, [], $provisional);
        $draft->title = $provisional ? 'Provisional' : 'Draft';
        $save($draft);
        $owners[] = $draft;
        // One session of its own, beside those it shares with the live event
        $save(new Session(['primaryOwner' => $draft, 'owner' => $draft, 'siteId' => $siteId, 'startDate' => new DateTime('+2 months'), 'endDate' => new DateTime('+2 months +1 hour')]));
    }

    $owners[] = Event::find()->id($app->revisions->createRevision($canonical, $admin->id, null, [], true))->revisions(true)->siteId($siteId)->status(null)->one();
    $trashed = $fixture('Trashed', 1, 1);
    $check($app->elements->deleteElement($trashed), 'An event can be trashed.');
    $owners[] = $trashed;
    $ownerIds = array_map(static fn(Event $event) => $event->id, $owners);
    $describe = static fn(?Event $event): array => $event ? [
        $event->toArray(), $event->status, $event->trashed, $event->draftId, $event->revisionId, $event->isProvisionalDraft, $event->startDate, $event->endDate, array_keys($event->getBehaviors()), $event->getNext(), $event->getPrev(),
    ] : [];

    foreach ($siteIds as $ownerSiteId) {
        foreach ([Session::class, TicketType::class] as $class) {
            $elements = $any($class::find())->ownerId($ownerIds)->siteId($ownerSiteId)->all();
            $check(count(array_unique(array_map(static fn($element) => $element->getOwnerId(), $elements))) === count($ownerIds), "The $class result has every kind of owner on site $ownerSiteId.");
            [, $loads] = $count(static fn() => array_map(static fn($element) => [$element->getOwner(), $element->getPrimaryOwner()], $elements));
            $check($loads === 1, "Every kind of owner loads in one query, got $loads.");

            foreach ($elements as $element) {
                foreach ([[$element->getOwner(), $element->getOwnerId()], [$element->getPrimaryOwner(), $element->getPrimaryOwnerId()]] as [$event, $id]) {
                    $check($event->id === $id && $event->siteId === $ownerSiteId && $describe($event) == $describe($app->elements->getElementById($id, Event::class, $ownerSiteId, ['trashed' => null])), "$class $element->id has the same event as loading {$event->title} by its ID.");
                }
            }
        }
    }

    // An event that isn't on the site is still an error for its own sessions only.
    $sessions = Session::find()->eventId([$canonical->id, $owners[1]->id])->siteId($siteId)->status(null)->all();
    $sessions[0]->setPrimaryOwnerId(999999999);
    $sessions[0]->setOwnerId(999999999);
    $invalid = null;

    try {
        $sessions[0]->getOwner();
    } catch (InvalidConfigException $e) {
        $invalid = $e->getMessage();
    }

    $check($invalid === 'Invalid owner ID: 999999999' && $sessions[1]->getOwner()?->id === $sessions[1]->getOwnerId() && $sessions[2]->getOwner()?->id === $sessions[2]->getOwnerId(), 'A missing event is an error for its own session only, got ' . var_export($invalid, true) . '.');

    // Copies are often about to be changed, and an element can be given its owner again, so both get their own event.
    $sessions = Session::find()->eventId($canonical->id)->siteId($siteId)->all();
    $shared = $sessions[0]->getOwner();
    $check($sessions[1]->getOwner() === $shared, 'Sessions of the same event share it.');
    $clone = clone $sessions[1];
    $check($clone->getOwner() !== $shared && $clone->getOwner()->id === $canonical->id, 'A clone loads its own event.');
    $app->db->createCommand()->update('{{%elements_sites}}', ['title' => 'Renamed'], ['elementId' => $canonical->id, 'siteId' => $siteId])->execute();
    $sessions[1]->setPrimaryOwnerId(null);
    $sessions[1]->setOwnerId($canonical->id);
    $check($sessions[1]->getOwner()->title === 'Renamed', 'A session that’s given its owner again loads it again.');

    // Each template cache is tagged with the events it shows, though an earlier one loaded them.
    $sessions = Session::find()->eventId(array_slice($timetable, 0, 2))->siteId($siteId)->all();
    $first = $sessions[0]->getOwner();
    $other = array_values(array_filter($sessions, static fn(Session $session) => $session->getOwnerId() !== $first->id))[0];
    $app->elements->startCollectingCacheInfo();
    $other->getOwner();
    [$dependency] = $app->elements->stopCollectingCacheInfo();
    $check(in_array('element::' . $other->getOwnerId(), $dependency->tags ?? [], true) && !in_array("element::$first->id", $dependency->tags, true), 'A template cache is tagged with the event it shows, got ' . json_encode($dependency->tags ?? []) . '.');

    // While a draft is previewed, it stands in for its event on every session.
    $app->elements->setPlaceholderElement($owners[4]);
    $sessions = Session::find()->eventId([$canonical->id, $timetable[0]])->siteId($siteId)->all();

    foreach ($sessions as $session) {
        $check($session->getOwnerId() === $canonical->id ? $session->getOwner() === $owners[4] : $session->getOwner()->id === $timetable[0], 'A previewed draft stands in for its own event only.');
    }
} finally {
    $app->config->general->enableGraphqlCaching = $previousCache;

    if ($transaction->isActive) {
        $transaction->rollBack();
    }

    $app->gql->invalidateCaches();
}

echo "Passed $checks session event query checks on PHP " . PHP_VERSION . ".\n";
