<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\commerce\services\Purchasables;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\StringHelper;
use craft\mcp\elements\ElementAdapterRegistry;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\helpers\TicketCapacity;
use verbb\events\integrations\mcp\TicketMcpTools;
use verbb\events\migrations\m261215_000000_purchased_ticket_seats;

// Purchased tickets keep the seats they were sold with when their ticket type's Seats Per Ticket changes, or the ticket
// type is permanently deleted.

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
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$service = Events::$plugin->getPurchasedTickets();
$load = static fn(int $id): PurchasedTicket => PurchasedTicket::find()->id($id)->status(null)->one();
$seats = static fn(int $id): int => (int)(new Query())->select(['seats'])->from('{{%events_purchased_tickets}}')->where(['id' => $id])->scalar();

// An event with one or more sessions and a ticket type for each title, given as [seats per ticket, capacity].
$build = static function(?int $capacity, array $types, int $sessions = 1) use ($type, $siteId, $save): array {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Purchased ticket seats', 'capacity' => $capacity, 'postDate' => new DateTime('-1 day')]);
    $save($event);

    for ($i = 0; $i < $sessions; $i++) {
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime("+9$i days 10:00"), 'endDate' => new DateTime("+9$i days 12:00")]));
    }

    $ticketTypes = [];

    foreach ($types as $title => [$seatsPerTicket, $typeCapacity]) {
        $save($ticketTypes[$title] = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => $title, 'price' => 0, 'capacity' => $typeCapacity, 'seatsPerTicket' => $seatsPerTicket]));
    }

    $event->updateTickets();

    return [$event, $ticketTypes];
};
$ticket = static fn(Event $event, TicketType $ticketType, int $session = 0): Ticket => Ticket::find()->eventId($event->id)->typeId($ticketType->id)->status(null)->orderBy(['sessionId' => SORT_ASC])->all()[$session];
$buy = static function(Ticket $ticket, int $qty = 1) use ($siteId, $save): array {
    // Commerce keeps purchasables it has loaded for the rest of the request, and each purchase is a new one
    Commerce::getInstance()->set('purchasables', Purchasables::class);
    $order = new Order(['number' => StringHelper::randomString(32), 'orderSiteId' => $siteId, 'storeId' => Commerce::getInstance()->getStores()->getCurrentStore()->id, 'email' => 'seats-' . StringHelper::randomString(8) . '@example.test']);
    $save($order);
    $order->addLineItem(Commerce::getInstance()->getLineItems()->create($order, ['purchasableId' => $ticket->id, 'qty' => $qty, 'options' => []]));
    $save($order);

    if (!$order->markAsComplete()) {
        throw new RuntimeException('Order didn’t complete.');
    }

    return PurchasedTicket::find()->orderId($order->id)->status(null)->ids();
};
// Seats every count reports for the event: the event, its first session, the ticket and the locked capacity check.
$used = new ReflectionMethod(TicketCapacity::class, '_used');
$counts = static function(Event $event, ?Ticket $ticket) use ($service, $used): array {
    $service->clearCountCaches();
    $event = Event::find()->id($event->id)->status(null)->one();
    $locked = $used->invoke(null, [$event->id], true);

    return array_values(array_unique(array_filter([
        $event->getPurchasedSeatsCount(),
        $service->getPurchasedSeatsCountForEvent($event->id),
        $event->getSessions(true)->first()->getPurchasedSeatsCount(),
        $ticket ? Ticket::find()->id($ticket->id)->status(null)->one()->getPurchasedTicketsCount() : null,
        $locked['eventId'][$event->id] ?? 0,
        $ticket ? $locked['ticketId'][$ticket->id] ?? 0 : null,
    ], static fn($value) => $value !== null)));
};

$transaction = $app->db->beginTransaction();

try {
    $app->getUser()->setIdentity(User::find()->admin()->one());

    // Editing: a capacity of 8 is sold out by two tickets of four seats each, and stays sold out.
    [$event, $types] = $build(8, ['Family' => [4, 20], 'Adult' => [1, null]]);
    $family = $ticket($event, $types['Family']);
    $adult = $ticket($event, $types['Adult']);
    $ids = $buy($family, 2);
    $check(count($ids) === 2 && array_map($seats, $ids) === [4, 4], 'Checkout stores the seats of each ticket.');
    $check($load($ids[0])->seats === 4, 'A loaded purchased ticket has its seats.');
    $check($counts($event, $family) === [8], 'Every count reports the seats sold: ' . json_encode($counts($event, $family)));

    foreach ([2, 6] as $seatsPerTicket) {
        $types['Family']->seatsPerTicket = $seatsPerTicket;
        $save($types['Family']);
        $check($counts($event, $family) === [8], "Seats sold don't change with Seats Per Ticket ($seatsPerTicket): " . json_encode($counts($event, $family)));
        $check($ticket($event, $types['Adult'])->getRemainingSeats() === 0 && !$ticket($event, $types['Adult'])->getIsAvailable(), 'The event stays sold out.');
    }

    // The ticket type's own capacity (20, with 8 sold) uses the stored seats for past sales and the new value for later ones.
    $event->capacity = null;
    $save($event);
    $service->clearCountCaches();
    $check($ticket($event, $types['Family'])->getRemainingSeats() === 12 && $ticket($event, $types['Family'])->getStock() === 2, 'Stock uses the new Seats Per Ticket for the seats that are left.');
    $later = $buy($ticket($event, $types['Family']))[0];
    $check($seats($later) === 6 && $counts($event, $family) === [14], 'A later sale takes the new number of seats.');

    // The sales summary still counts each purchase as one ticket.
    if (class_exists(ElementAdapterRegistry::class)) {
        $summary = $app->get('mcp')->getCapabilityContainer()->get(TicketMcpTools::class)->salesSummary($event->id);
        $row = array_values(array_filter($summary['sessions'][0]['tickets'], static fn($row) => $row['ticketType'] === 'Family'))[0];
        $check([$row['soldTickets'], $row['soldSeats'], $row['seatsPerTicket']] === [3, 14, 6], 'The sales summary counts tickets and seats separately: ' . json_encode($row));
    }

    // Saving, cancelling, restoring and checking in keep the seats.
    $save($load($ids[0]));
    $check($seats($ids[0]) === 4, 'Saving a purchased ticket keeps its seats.');
    $check($service->cancelPurchasedTicket($load($ids[0])) && $service->getCancelledSeatsCountForEvent($event->id) === 4 && $counts($event, $family) === [10], 'Cancelling releases the seats it was sold with.');

    // Restoring needs the seats it was sold with: four, though the ticket type now takes six.
    $types['Family']->capacity = 13;
    $save($types['Family']);
    $check(!$service->restorePurchasedTicket($load($ids[0])), 'Restoring is refused with three seats left.');
    $types['Family']->capacity = 14;
    $save($types['Family']);
    $check($service->restorePurchasedTicket($load($ids[0])) && $counts($event, $family) === [14] && $seats($ids[0]) === 4, 'Restoring works with the four seats it was sold with.');

    // Moving to another ticket type takes that type's seats, and moving to another session of the same type keeps them.
    [$moved, $movedTypes] = $build(null, ['Family' => [4, null], 'Pair' => [2, null]], 2);
    $id = $buy($ticket($moved, $movedTypes['Family']))[0];
    $movedTypes['Family']->seatsPerTicket = 3;
    $save($movedTypes['Family']);
    $purchase = $load($id);
    $purchase->ticketId = $ticket($moved, $movedTypes['Family'], 1)->id;
    $purchase->sessionId = $ticket($moved, $movedTypes['Family'], 1)->sessionId;
    $save($purchase);
    $check($seats($id) === 4, 'A purchased ticket moved to another session keeps its seats.');
    $purchase = $load($id);
    $purchase->ticketId = $ticket($moved, $movedTypes['Pair'])->id;
    $purchase->ticketTypeId = $movedTypes['Pair']->id;
    $save($purchase);
    $check($seats($id) === 2, 'A purchased ticket moved to another ticket type takes its seats.');
    $copy = $app->getElements()->duplicateElement($load($id));
    $check($seats($copy->id) === 2, 'A duplicate takes the same seats.');

    // Deleting: the ticket type is permanently deleted, as garbage collection does to one in the trash.
    [$event, $types] = $build(8, ['Family' => [4, null], 'Adult' => [1, null]]);
    $ids = $buy($ticket($event, $types['Family']), 2);
    $app->getElements()->deleteElement($types['Family'], true);
    $check($load($ids[0])->ticketTypeId === null && $seats($ids[0]) === 4, 'Purchases of a permanently deleted ticket type keep their seats.');
    $check($counts($event, null) === [8] && $ticket($event, $types['Adult'])->getRemainingSeats() === 0, 'The event stays sold out: ' . json_encode($counts($event, null)));
    $save($load($ids[0]));
    $check($seats($ids[0]) === 4, 'Saving one of them keeps its seats.');

    // Updating: every purchased ticket gets the seats it was counted with before.
    [$event, $types] = $build(null, ['Family' => [4, null], 'Blank' => [1, null]]);
    $ids = [...$buy($ticket($event, $types['Family'])), ...$buy($ticket($event, $types['Blank'])), ...$buy($ticket($event, $types['Family']))];
    $app->db->createCommand()->update('{{%events_ticket_types}}', ['seatsPerTicket' => null], ['id' => $types['Blank']->id])->execute();
    $app->db->createCommand()->update('{{%events_purchased_tickets}}', ['ticketTypeId' => null], ['id' => $ids[2]])->execute();
    $app->db->createCommand()->update('{{%events_purchased_tickets}}', ['seats' => null], ['id' => $ids])->execute();
    $before = $counts($event, null);
    $updated = (new Query())->select(['dateUpdated'])->from('{{%events_purchased_tickets}}')->where(['id' => $ids[0]])->scalar();
    $check($before === [6], 'Purchases without stored seats use their ticket type: ' . json_encode($before));
    $check((new m261215_000000_purchased_ticket_seats())->safeUp() && array_map($seats, $ids) === [4, 1, 1], 'The migration stores the seats each was counted with: ' . json_encode(array_map($seats, $ids)));
    $check($counts($event, null) === $before && (new Query())->select(['dateUpdated'])->from('{{%events_purchased_tickets}}')->where(['id' => $ids[0]])->scalar() === $updated, 'The migration changes no counts or dates.');
    $app->db->createCommand()->update('{{%events_ticket_types}}', ['seatsPerTicket' => 9], ['id' => $types['Family']->id])->execute();
    (new m261215_000000_purchased_ticket_seats())->safeUp();
    $check($seats($ids[0]) === 4, 'Running the migration again keeps stored seats.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks purchased ticket seats checks on PHP " . PHP_VERSION . ".\n";
