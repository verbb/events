<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\commerce\events\RefundTransactionEvent;
use craft\commerce\models\Transaction;
use craft\commerce\records\Transaction as TransactionRecord;
use craft\elements\User;
use craft\helpers\StringHelper;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// Moving a purchased ticket to another order in the CP must move it off the old order's line item, so the old
// order's refunds don't cancel it and its download link works.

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
$_SERVER['REQUEST_URI'] = '/' . (getenv('VERBB_TEST_CP_TRIGGER') ?: 'admin') . '/actions/events/purchased-tickets/save';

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
$service = Events::$plugin->getPurchasedTickets();
$load = static fn(int $id): PurchasedTicket => PurchasedTicket::find()->id($id)->status(null)->one();
$buy = static function(array $lines) use ($siteId, $save): Order {
    $order = new Order(['number' => StringHelper::randomString(32), 'orderSiteId' => $siteId, 'storeId' => Commerce::getInstance()->getStores()->getCurrentStore()->id, 'email' => 'reassign-' . StringHelper::randomString(8) . '@example.test']);
    $save($order);

    foreach ($lines as [$ticket, $qty]) {
        $order->addLineItem(Commerce::getInstance()->getLineItems()->create($order, ['purchasableId' => $ticket->id, 'qty' => $qty, 'options' => []]));
    }

    $save($order);

    if (!$order->markAsComplete()) {
        throw new RuntimeException('Order didn’t complete.');
    }

    return $order;
};
// The CP edit page's Save, through the controller.
// The plugin picks its console controllers when PHP runs from the command line, so point it at the web ones.
Events::$plugin->controllerNamespace = 'verbb\\events\\controllers';
$cpSave = static function(PurchasedTicket $purchasedTicket, Order $order) use ($app): void {
    $app->controller = null;
    $app->request->setQueryParams([]);
    $app->request->setBodyParams([
        $app->request->csrfParam => $app->request->getCsrfToken(),
        'id' => $purchasedTicket->id,
        'enabled' => '1',
        'ticketId' => [$purchasedTicket->ticketId],
        'orderId' => [$order->id],
    ]);
    $app->runAction('events/purchased-tickets/save');
};
$refund = static function(Order $order) use ($service): void {
    // A successful full refund, as Commerce reports one.
    $transaction = new Transaction(['orderId' => $order->id, 'type' => TransactionRecord::TYPE_REFUND, 'status' => TransactionRecord::STATUS_SUCCESS, 'paymentAmount' => $order->getTotalPrice(), 'amount' => $order->getTotalPrice()]);
    $service->onAfterRefundTransaction(new RefundTransactionEvent(['transaction' => $transaction, 'amount' => $order->getTotalPrice(), 'refundTransaction' => $transaction]));
};

$transaction = $app->db->beginTransaction();

try {
    $app->getUser()->setIdentity(User::find()->admin()->one());
    $check((bool)Events::$plugin->getSettings()->cancelPurchasedTicketsOnRefund, 'Cancel Purchased Tickets on Refund is on (the default).');

    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Purchased ticket order reassign']);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+80 days 10:00'), 'endDate' => new DateTime('+80 days 12:00')]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 10, 'capacity' => 20]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Child', 'price' => 5, 'capacity' => 20]));
    $event->updateTickets();
    [$adult, $child] = Ticket::find()->eventId($event->id)->status(null)->orderBy(['id' => SORT_ASC])->all();

    // Order A: 2 adult tickets. Order B: 1 adult ticket. Order C: 1 child ticket only.
    $orderA = $buy([[$adult, 2]]);
    $orderB = $buy([[$adult, 1]]);
    $orderC = $buy([[$child, 1]]);
    [$keep, $moved] = PurchasedTicket::find()->orderId($orderA->id)->status(null)->orderBy(['id' => SORT_ASC])->all();
    $lineB = $orderB->getLineItems()[0];

    // Move the second ticket of order A to order B.
    $cpSave($moved, $orderB);
    $moved = $load($moved->id);
    $check($moved->orderId === $orderB->id, 'The ticket now belongs to order B.');
    $check($moved->lineItemId === $lineB->id, 'The ticket uses order B’s line item for the same ticket: ' . json_encode(['lineItemId' => $moved->lineItemId, 'orderB' => $lineB->id]));

    // The download link points at order B and one of its line items, which is what the download checks.
    $url = Events::$plugin->getPdf()->getPdfUrl($moved->getOrder(), $moved->getLineItem());
    $check(str_contains($url, 'number=' . $orderB->number) && $moved->getLineItem()?->orderId === $orderB->id, 'The download link uses order B and its line item: ' . $url);

    // A full refund of order A cancels only order A's remaining ticket.
    $refund($orderA);
    $check($load($keep->id)->reservationStatus === PurchasedTicket::RESERVATION_STATUS_CANCELLED, 'Refunding order A cancels its own ticket.');
    $check($load($moved->id)->reservationStatus === PurchasedTicket::RESERVATION_STATUS_ACTIVE, 'Refunding order A doesn’t cancel the ticket moved to order B.');

    // Moving a ticket to an order without a line item for it leaves it without a line item.
    $other = PurchasedTicket::find()->orderId($orderB->id)->id(['not', $moved->id])->status(null)->one();
    $cpSave($other, $orderC);
    $other = $load($other->id);
    $check($other->orderId === $orderC->id && $other->lineItemId === null, 'A ticket moved to an order with no line item for it has no line item: ' . json_encode(['lineItemId' => $other->lineItemId]));
    $check(!str_contains(Events::$plugin->getPdf()->getPdfUrl($other->getOrder(), $other->getLineItem()), 'lineItemId'), 'Its download link covers the whole order.');
    $refund($orderB);
    $check($load($other->id)->reservationStatus === PurchasedTicket::RESERVATION_STATUS_ACTIVE, 'Refunding order B doesn’t cancel the ticket moved to order C.');
    $check($load($moved->id)->reservationStatus === PurchasedTicket::RESERVATION_STATUS_CANCELLED, 'Refunding order B cancels the ticket moved to it.');

    // Saving without changing the order keeps the line item.
    $before = $load($moved->id)->lineItemId;
    $cpSave($load($moved->id), $orderB);
    $check($load($moved->id)->lineItemId === $before, 'Saving without changing the order keeps the line item: ' . json_encode(['before' => $before, 'after' => $load($moved->id)->lineItemId]));

    // Tickets moved before Events 3.5 still have the old order's line item.
    $orderD = $buy([[$adult, 2]]);
    $orderE = $buy([[$adult, 1]]);
    [$old, $kept] = PurchasedTicket::find()->orderId($orderD->id)->status(null)->orderBy(['id' => SORT_ASC])->all();
    $lineD = $orderD->getLineItems()[0];
    $old->orderId = $orderE->id;
    $old->setOrder($orderE);
    $save($old);
    $old = $load($old->id);
    $check($old->orderId === $orderE->id && $old->lineItemId === $lineD->id, 'The fixture ticket must have the old order’s line item.');

    $url = Events::$plugin->getPdf()->getPdfUrl($old->getOrder(), $old->getLineItem());
    $check(str_contains($url, 'number=' . $orderE->number) && !str_contains($url, 'lineItemId'), 'Its download link must cover its whole order, not use the old order’s line item: ' . $url);
    $url = Events::$plugin->getPdf()->getPdfUrl($orderD, $lineD);
    $check(str_contains($url, 'lineItemId=' . $lineD->id), 'A line item’s own download link must still use it.');

    $check($service->cancelForLineItem($lineD, 1) === 1, 'One ticket on the old order’s line item must cancel.');
    $check($load($kept->id)->getIsCancelled(), 'It must be the one still on the old order.');
    $check($load($old->id)->getIsActive(), 'The ticket moved to another order must stay active.');
    $check($service->cancelForLineItem($lineD) === 0 && $load($old->id)->getIsActive(), 'Cancelling the whole line item must leave it active too.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks purchased ticket order reassign checks on PHP " . PHP_VERSION . ".\n";
