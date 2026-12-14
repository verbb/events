<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\commerce\events\ProcessPaymentEvent;
use craft\commerce\services\Payments;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\StringHelper;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\helpers\TicketCapacity;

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
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['HTTP_ACCEPT'] = 'application/json';

require $appPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';

if ($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() !== $database) {
    throw new RuntimeException('An explicitly named disposable database is required.');
}

$app->user->setIdentity(null);
$app->mailer->useFileTransport = true;
$checks = 0;
$check = static function(bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0];
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);

// An event with the given sessions and ticket types (seats per ticket), and its tickets ordered by session then type.
$fixture = static function(?int $capacity, int $sessionCount, array $seats) use ($save, $type, $siteId): array {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Capacity query regression', 'capacity' => $capacity, 'postDate' => new DateTime('-1 day')]);
    $save($event);

    for ($i = 0; $i < $sessionCount; $i++) {
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+6 months +' . $i . ' hours'), 'endDate' => new DateTime('+6 months +' . ($i + 1) . ' hours')]));
    }

    foreach ($seats as $i => $seatsPerTicket) {
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Type ' . $i, 'price' => 0, 'capacity' => null, 'seatsPerTicket' => $seatsPerTicket]));
    }

    $event->updateTickets();

    return [$event, Ticket::find()->eventId($event->id)->siteId($siteId)->orderBy(['sessionId' => SORT_ASC, 'typeId' => SORT_ASC])->all()];
};
$purchase = static function(Ticket $ticket, array $attributes = []) use ($save): PurchasedTicket {
    $purchase = new PurchasedTicket(array_merge(['eventId' => $ticket->eventId, 'sessionId' => $ticket->sessionId, 'ticketId' => $ticket->id, 'ticketTypeId' => $ticket->typeId], $attributes));
    $save($purchase);

    return $purchase;
};
$cart = static function(array $tickets, int $qty) use ($siteId, $save): Order {
    $order = new Order(['number' => StringHelper::randomString(32), 'orderSiteId' => $siteId, 'storeId' => Commerce::getInstance()->getStores()->getCurrentStore()->id, 'email' => 'capacity-' . StringHelper::randomString(10) . '@example.test']);
    $save($order);

    foreach ($tickets as $ticket) {
        $line = Commerce::getInstance()->getLineItems()->create($order, ['purchasableId' => $ticket->id, 'qty' => $qty]);
        $line->refresh();
        $order->addLineItem($line);
    }

    return $order;
};
$state = new ReflectionMethod(TicketCapacity::class, '_state');
$clear = static function(Order $order): void {
    $order->clearErrors();

    foreach ($order->getLineItems() as $line) {
        $line->clearErrors();
    }
};

// Used seats as the capacity check counts them: the stored seats of every active, enabled, untrashed purchase of the
// events. A purchase without any uses its ticket type's current seats per ticket (at least one, and one when the type is
// missing).
$expected = static function(array $eventIds): array {
    $weights = [];

    foreach ((new Query())->select(['id', 'seatsPerTicket'])->from('{{%events_ticket_types}}')->all() as $row) {
        $weights[(int)$row['id']] = max(1, (int)$row['seatsPerTicket']);
    }

    $used = ['eventId' => [], 'sessionId' => [], 'ticketId' => []];
    $rows = (new Query())->select(['pt.*', 'el.enabled', 'el.dateDeleted'])->from(['pt' => '{{%events_purchased_tickets}}'])->innerJoin(['el' => Table::ELEMENTS], '[[el.id]] = [[pt.id]]')->where(['pt.eventId' => $eventIds])->all();

    foreach ($rows as $row) {
        if (!$row['enabled'] || $row['dateDeleted'] || $row['reservationStatus'] !== PurchasedTicket::RESERVATION_STATUS_ACTIVE) {
            continue;
        }

        foreach ($used as $key => $counts) {
            $used[$key][(int)$row[$key]] = ($counts[(int)$row[$key]] ?? 0) + (int)($row['seats'] ?? $weights[(int)$row['ticketTypeId']] ?? 1);
        }
    }

    return $used;
};
$normalize = static function(array $used): array {
    foreach ($used as &$pool) {
        ksort($pool);
    }

    return $used;
};

// Reads of purchased tickets while $run executes, split into locked reads of the events' purchases and the rest.
$app->db->enableProfiling = true;
$logger = Yii::getLogger();
$logger->flushInterval = PHP_INT_MAX;
$countReads = static function(callable $run) use ($logger): array {
    $logger->messages = [];
    $run();
    $reads = ['capacity' => 0, 'locked' => 0, 'order' => 0];

    foreach ($logger->getProfiling(['yii\db\Command::query']) as $query) {
        $sql = $query['info'];

        // Purchase counts for display (COUNT, or SUM joined to ticket types) are a separate, memoised feature.
        if (!preg_match('/FROM\s+\W*events_purchased_tickets\W*\s+\W*pt\W/i', $sql) || str_contains($sql, 'COUNT(') || str_contains($sql, 'events_ticket_types')) {
            continue;
        }

        if (preg_match('/\W*orderId\W*\s*=/', $sql)) {
            $reads['order']++;
        } elseif (str_contains($sql, 'FOR UPDATE')) {
            $reads['locked']++;
        } else {
            $reads['capacity']++;
        }
    }

    return $reads;
};

// Used-seat totals match the original row-by-row count for every status, weight and pool.
$transaction = $app->db->beginTransaction();

try {
    [$event, $tickets] = $fixture(null, 2, [1, 3, 0]);
    [$other, $otherTickets] = $fixture(null, 1, [2]);
    // Tickets: [session 1: 1 seat, 3 seats, 0 seats], [session 2: 1 seat, 3 seats, 0 seats].
    foreach ([0, 0, 0, 0, 1, 1, 5] as $index) {
        $purchase($tickets[$index]);
    }

    $purchase($tickets[1], ['reservationStatus' => PurchasedTicket::RESERVATION_STATUS_CANCELLED]);
    $purchase($tickets[1], ['reservationStatus' => PurchasedTicket::RESERVATION_STATUS_CANCELLED]);
    $disabled = $purchase($tickets[3]);
    $app->db->createCommand()->update(Table::ELEMENTS, ['enabled' => false], ['id' => $disabled->id])->execute();
    $trashed = $purchase($tickets[4]);
    $app->elements->deleteElement($trashed);
    $untyped = $purchase($tickets[4]);
    $app->db->createCommand()->update('{{%events_purchased_tickets}}', ['ticketTypeId' => null], ['id' => $untyped->id])->execute();
    $unstored = [$purchase($tickets[1]), $purchase($tickets[1]), $purchase($tickets[4])];
    $app->db->createCommand()->update('{{%events_purchased_tickets}}', ['seats' => null], ['id' => array_column($unstored, 'id')])->execute();
    $app->db->createCommand()->update('{{%events_purchased_tickets}}', ['ticketTypeId' => null], ['id' => $unstored[2]->id])->execute();
    $purchase($otherTickets[0]);
    $purchase($otherTickets[0]);

    $ids = [$event->id, $other->id];
    $want = $normalize($expected($ids));
    $check($want['eventId'][$event->id] === 4 + 6 + 1 + 3 + 6 + 1 && $want['eventId'][$other->id] === 4, 'The fixture covers active, cancelled, disabled, trashed, multi-seat and untyped purchases, with and without stored seats: ' . json_encode($want));

    foreach ([false, true] as $lock) {
        $got = $normalize($state->invoke(null, [...$tickets, ...$otherTickets], $lock)['used']);
        $check($got === $want, ($lock ? 'Locked' : 'Unlocked') . ' used seats must match the row-by-row count: ' . json_encode($got) . ' vs ' . json_encode($want));
    }

    // A cart that exactly fills the remaining capacity is accepted, one more seat is refused.
    $app->db->createCommand()->update('{{%events_events}}', ['capacity' => 21 + 3], ['id' => $event->id])->execute();
    $check(TicketCapacity::getOrderErrors($cart([$tickets[2], $tickets[3]], 1)) === [] && TicketCapacity::getOrderErrors($cart([$tickets[1]], 1)) === [], 'A cart that fits the remaining seats must be accepted.');
    $check(TicketCapacity::getOrderErrors($cart([$tickets[1], $tickets[0]], 1)) !== [], 'A cart one seat over the remaining capacity must be refused.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

// Validation outside a transaction, as on a real cart request. These fixtures are committed and deleted afterwards.
$created = [];
$order = null;

try {
    Events::$plugin->getPurchasedTickets()->clearCountCaches();
    [$event, $tickets] = $fixture(10, 1, [1, 1, 1]);
    $created[] = $event;
    $created[] = $purchase($tickets[0]);
    $order = $cart($tickets, 1);

    // Every ticket line validates the whole order, Commerce validates line items more than once, and payment checks
    // again. They share one read of the event's purchases.
    $reads = $countReads(static function() use ($order, $check): void {
        $order->validateLineItems();
        $check(!$order->hasErrors(), 'A cart within capacity must validate.');
        $order->validateLineItems();
        $payment = new ProcessPaymentEvent(['order' => $order]);
        Commerce::getInstance()->getPayments()->trigger(Payments::EVENT_BEFORE_PROCESS_PAYMENT, $payment);
        $check($payment->isValid, 'Payment must be allowed for a cart within capacity.');
    });
    $check($reads['capacity'] === 1, 'Cart validation must read the event’s purchases once per request, not once per ticket line (' . json_encode($reads) . ').');

    // A new purchase saved through Craft is seen by the next validation.
    for ($i = 0; $i < 7; $i++) {
        $created[] = $purchase($tickets[1]);
    }

    $clear($order);
    $order->validateLineItems();
    $check($order->hasErrors(), 'Validation must see purchases saved since the last check.');

    // A direct database change is seen once count caches are cleared, as documented for them.
    $app->db->createCommand()->update('{{%events_purchased_tickets}}', ['reservationStatus' => PurchasedTicket::RESERVATION_STATUS_CANCELLED], ['id' => array_map(static fn($purchase) => $purchase->id, array_slice($created, 2))])->execute();
    Events::$plugin->getPurchasedTickets()->clearCountCaches();
    $clear($order);
    $order->validateLineItems();
    $check(!$order->hasErrors(), 'Validation must see direct changes after the count caches are cleared.');

    // Completion reads the event's purchases under lock once, however many lines the order has.
    $save($order);
    $reads = $countReads(static function() use ($order, $check): void {
        $check($order->markAsComplete(), 'The order must complete.');
    });
    $check((int)(new Query())->from('{{%events_purchased_tickets}}')->where(['orderId' => $order->id])->count() === 3, 'All three ticket lines must be allocated.');
    $check($reads['locked'] === 1, 'Completion must lock and read the event’s purchases once, not once per line item (' . json_encode($reads) . ').');
    $reads = $countReads(static function() use ($order, $check): void {
        $check(TicketCapacity::allocateOrder($order), 'Replaying completion must succeed.');
    });
    $check((int)(new Query())->from('{{%events_purchased_tickets}}')->where(['orderId' => $order->id])->count() === 3 && $reads['locked'] === 0, 'Replaying completion must not reissue tickets or reread the event’s purchases (' . json_encode($reads) . ').');
} finally {
    foreach ($order ? PurchasedTicket::find()->orderId($order->id)->status(null)->all() : [] as $issued) {
        $app->elements->deleteElement($issued, true);
    }

    foreach (array_reverse($created) as $element) {
        $app->elements->deleteElement($element, true);
    }

    if ($order) {
        $app->elements->deleteElement($order, true);
    }
}

echo "Passed $checks ticket capacity query checks on PHP " . PHP_VERSION . ".\n";
