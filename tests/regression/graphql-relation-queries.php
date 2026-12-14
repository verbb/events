<?php

use craft\db\Table;
use craft\helpers\StringHelper;
use craft\models\GqlSchema;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\helpers\GqlRelations;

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
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$app->user->setIdentity(null);
$app->request->setIsCpRequest(false);
$previousCache = $app->config->general->enableGraphQlCaching;
$app->config->general->enableGraphQlCaching = false;
$schema = new GqlSchema(['name' => 'Relation query budget', 'uid' => StringHelper::UUID(), 'isPublic' => true, 'scope' => [
    'sites.' . $app->sites->getSiteById($siteId)->uid . ':read',
    'eventsEventTypes.' . $type->uid . ':read',
    'eventsPurchasedTickets.' . $type->uid . ':read',
]]);
$app->gql->flushCaches();
$app->gql->setActiveSchema($schema);
$execute = static function(string $query) use ($app, $schema, $check): array {
    $result = $app->gql->executeQuery($schema, $query, [], null, true);
    $check(empty($result['errors']), 'GraphQL execution failed: ' . json_encode($result['errors'] ?? []));

    return $result['data'];
};
$app->db->enableProfiling = true;
$logger = Yii::getLogger();
$logger->flushInterval = PHP_INT_MAX;
$queryCount = static function(string $query) use ($logger, $execute): int {
    // Run once first so schema building and table lookups aren't counted.
    $execute($query);
    $logger->messages = [];
    $execute($query);

    return $logger->getDbProfiling()[0];
};

// An event with $sessions sessions, $types ticket types and $purchases purchases of its first ticket.
$fixture = static function(int $sessions, int $types, int $purchases) use ($type, $siteId, $save): Event {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => "Relation queries $sessions x $types", 'postDate' => new DateTime('-1 day')]);
    $save($event);

    for ($i = 0; $i < $sessions; $i++) {
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime("+1 month +$i days"), 'endDate' => new DateTime("+1 month +$i days +2 hours")]));
    }

    for ($i = 0; $i < $types; $i++) {
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => "Type $i", 'price' => 10, 'capacity' => null]));
    }

    $event->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->siteId($siteId)->orderBy(['id' => SORT_ASC])->one();

    for ($i = 0; $i < $purchases; $i++) {
        $save(new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $ticket->sessionId, 'ticketId' => $ticket->id, 'ticketTypeId' => $ticket->typeId]));
    }

    return $event;
};
$ticketsQuery = static fn(Event $event, bool $relations): string => '{ eventsTickets(eventId: ' . $event->id . ') { id ' . ($relations ? 'event { id } session { id } type { id }' : '') . ' } }';
$purchasesQuery = static fn(Event $event, bool $relations): string => '{ eventsPurchasedTickets(eventId: ' . $event->id . ', limit: 100) { id ' . ($relations ? 'event { id } session { id } ticketType { id } ticket { id }' : '') . ' } }';
$nestedQuery = static fn(Event $event, bool $relations): string => '{ eventsEvent(id: ' . $event->id . ') { purchasedTickets { id ' . ($relations ? 'ticketType { id }' : '') . ' } } }';

$transaction = $app->db->beginTransaction();

try {
    $small = $fixture(2, 2, 3);
    $large = $fixture(6, 2, 15);

    // Every relation still resolves to the row's own parents.
    foreach ([$small, $large] as $event) {
        $tickets = Ticket::find()->eventId($event->id)->siteId($siteId)->indexBy('id')->all();
        $rows = $execute($ticketsQuery($event, true))['eventsTickets'];
        $check(count($rows) === count($tickets), 'Every ticket is returned.');

        foreach ($rows as $row) {
            $ticket = $tickets[$row['id']];
            $check((int)$row['event']['id'] === $event->id && (int)$row['session']['id'] === $ticket->sessionId && (int)$row['type']['id'] === $ticket->typeId, 'Ticket relations resolve to the ticket’s own parents.');
        }

        $purchases = PurchasedTicket::find()->eventId($event->id)->indexBy('id')->all();
        $rows = $execute($purchasesQuery($event, true))['eventsPurchasedTickets'];
        $check(count($rows) === count($purchases), 'Every purchased ticket is returned.');

        foreach ($rows as $row) {
            $purchase = $purchases[$row['id']];
            $check((int)$row['event']['id'] === $event->id && (int)$row['session']['id'] === $purchase->sessionId && (int)$row['ticketType']['id'] === $purchase->ticketTypeId && (int)$row['ticket']['id'] === $purchase->ticketId, 'Purchased ticket relations resolve to the purchase’s own parents.');
        }

        $nested = $execute($nestedQuery($event, true))['eventsEvent']['purchasedTickets'];
        $check(count($nested) === count($purchases) && !in_array(null, array_column($nested, 'ticketType'), true), 'Nested purchased tickets resolve their ticket type.');
    }

    // Relation checks run once per distinct parent in a query, not once per row.
    $extra = static fn(callable $build, Event $event): int => $queryCount($build($event, true)) - $queryCount($build($event, false));
    $ticketsSmall = $extra($ticketsQuery, $small);
    $ticketsLarge = $extra($ticketsQuery, $large);
    // The larger event has four more sessions; each may cost its owner lookup and its own check.
    $check($ticketsLarge - $ticketsSmall <= 8, "Ticket relation checks must grow with distinct sessions, not rows (4 tickets: +$ticketsSmall queries, 12 tickets: +$ticketsLarge).");
    $purchasesSmall = $extra($purchasesQuery, $small);
    $purchasesLarge = $extra($purchasesQuery, $large);
    $check($purchasesLarge === $purchasesSmall, "Purchased ticket relation checks must not grow with purchases of the same ticket (3 purchases: +$purchasesSmall queries, 15: +$purchasesLarge).");
    $nestedSmall = $extra($nestedQuery, $small);
    $nestedLarge = $extra($nestedQuery, $large);
    $check($nestedLarge === $nestedSmall, "Nested purchased ticket relation checks must not grow with purchases (3 purchases: +$nestedSmall queries, 15: +$nestedLarge).");

    // Nothing is kept between queries, even with the same schema.
    $session = Session::find()->eventId($large->id)->siteId($siteId)->orderBy(['id' => SORT_ASC])->one();
    $before = $execute($ticketsQuery($large, true))['eventsTickets'];
    $check(count(array_filter($before, static fn($row) => (int)$row['session']['id'] === $session->id)) === 2, 'The session is visible before it is disabled.');
    $app->db->createCommand()->update(Table::ELEMENTS, ['enabled' => false], ['id' => $session->id])->execute();
    $after = $execute($ticketsQuery($large, true))['eventsTickets'];
    $hidden = array_filter($after, static fn($row) => $row['session'] === null);
    $check(count($hidden) === 2 && count(array_filter($after, static fn($row) => $row['session'] !== null)) === 10, 'A later query must not reuse an earlier query’s visibility result.');

    // Direct calls outside a GraphQL query aren't shared either.
    $app->db->createCommand()->update(Table::ELEMENTS, ['enabled' => true], ['id' => $session->id])->execute();
    $check(GqlRelations::visible($session) === $session, 'A direct check sees the enabled session.');
    $app->db->createCommand()->update(Table::ELEMENTS, ['enabled' => false], ['id' => $session->id])->execute();
    $check(GqlRelations::visible($session) === null, 'A direct check outside a query must not reuse an earlier result.');
} finally {
    $app->config->general->enableGraphQlCaching = $previousCache;

    if ($transaction->isActive) {
        $transaction->rollBack();
    }

    $app->gql->invalidateCaches();
}

echo "Passed $checks GraphQL relation query checks on PHP " . PHP_VERSION . ".\n";
