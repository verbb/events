<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\elements\User;
use craft\helpers\StringHelper;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// Deleting a completed order cancels its purchased tickets, so they release their seats and can't be checked in.
// Restoring the order leaves them cancelled, and staff can restore them as any other cancelled purchased ticket.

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
$service = Events::$plugin->getPurchasedTickets();
$ticket = static fn(int $id): Ticket => Ticket::find()->id($id)->status(null)->one();
$load = static fn(int $id): PurchasedTicket => PurchasedTicket::find()->id($id)->status(null)->one();
$cart = static function(Ticket $ticket, int $qty) use ($siteId, $save): Order {
    $order = new Order(['number' => StringHelper::randomString(32), 'orderSiteId' => $siteId, 'storeId' => Commerce::getInstance()->getStores()->getCurrentStore()->id, 'email' => 'order-delete-' . StringHelper::randomString(8) . '@example.test']);
    $save($order);
    $order->addLineItem(Commerce::getInstance()->getLineItems()->create($order, ['purchasableId' => $ticket->id, 'qty' => $qty, 'options' => []]));
    $save($order);

    return $order;
};
$buy = static function(Ticket $ticket, int $qty) use ($cart): array {
    $order = $cart($ticket, $qty);

    if (!$order->markAsComplete()) {
        throw new RuntimeException('Order didn’t complete.');
    }

    return [$order, PurchasedTicket::find()->orderId($order->id)->status(null)->ids()];
};
$statuses = static fn(array $ids): array => array_map(static fn($id) => PurchasedTicket::find()->id($id)->status(null)->one()->reservationStatus, $ids);

$transaction = $app->db->beginTransaction();

try {
    $admin = User::find()->admin()->one();
    $app->getUser()->setIdentity($admin);

    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Order delete']);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+91 days 10:00'), 'endDate' => new DateTime('+91 days 12:00')]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Pair', 'price' => 0, 'capacity' => 2]));
    $event->updateTickets();
    $ticketId = Ticket::find()->eventId($event->id)->status(null)->one()->id;

    // A completed order takes both seats. One of its tickets was already cancelled by hand, then restored.
    [$order, $ids] = $buy($ticket($ticketId), 2);
    $check(count($ids) === 2 && $ticket($ticketId)->getStock() === 0, 'The order takes both seats.');
    $service->checkInPurchasedTicket($load($ids[0]));

    // Trashing the order cancels its purchased tickets and releases their seats.
    $check($app->getElements()->deleteElement(Order::find()->id($order->id)->one()), 'The order is trashed.');
    $check($statuses($ids) === [PurchasedTicket::RESERVATION_STATUS_CANCELLED, PurchasedTicket::RESERVATION_STATUS_CANCELLED], 'Trashing the order cancels its purchased tickets: ' . json_encode($statuses($ids)));
    $cancelled = $load($ids[1]);
    $check($cancelled->cancelledReason === 'Order deleted.' && $cancelled->cancelledById === $admin->id && $cancelled->orderId === $order->id, 'The cancellation says why and who, and the purchased ticket keeps its order: ' . json_encode($cancelled->getAttributes(['cancelledReason', 'cancelledById', 'orderId'])));
    $check(!$load($ids[0])->checkedIn, 'A checked-in purchased ticket is checked out, as any cancellation does.');
    $check($ticket($ticketId)->getStock() === 2 && $service->getPurchasedSeatsCountForEvent($event->id) === 0, 'Both seats are free again.');
    $check(!$service->checkInPurchasedTicket($load($ids[1])), 'A purchased ticket of a deleted order can’t be checked in.');

    // Its purchased tickets can't be restored while the order is in the trash, even with room.
    $check(!$service->canRestorePurchasedTicket($load($ids[1])) && !$service->restorePurchasedTicket($load($ids[1])) && $load($ids[1])->getIsCancelled(), 'A purchased ticket can’t be restored while its order is in the trash.');
    $settings = Events::$plugin->getSettings();
    $allowRestore = $settings->allowRestoreWhenOrderCancelled;
    $settings->allowRestoreWhenOrderCancelled = true;
    $check(!$service->canRestorePurchasedTicket($load($ids[1])), 'Nor with Allow Restore When Order Cancelled on.');
    $settings->allowRestoreWhenOrderCancelled = $allowRestore;

    // Restoring the order leaves its purchased tickets cancelled. Staff can restore them while there's room.
    $check($app->getElements()->restoreElement(Order::find()->id($order->id)->trashed()->one()), 'The order is restored.');
    $check($statuses($ids) === [PurchasedTicket::RESERVATION_STATUS_CANCELLED, PurchasedTicket::RESERVATION_STATUS_CANCELLED], 'Restoring the order leaves its purchased tickets cancelled.');
    $check($service->restorePurchasedTicket($load($ids[1])) && $load($ids[1])->getIsActive() && $ticket($ticketId)->getStock() === 1, 'Staff can restore a purchased ticket of the restored order.');

    // Another order takes the other seat, so the first order's remaining ticket can't come back.
    [$other] = $buy($ticket($ticketId), 1);
    $check(!$service->restorePurchasedTicket($load($ids[0])), 'Restoring needs a free seat, as usual.');

    // Permanently deleting a completed order cancels its purchased tickets too.
    $hardIds = PurchasedTicket::find()->orderId($other->id)->status(null)->ids();
    $check($app->getElements()->deleteElement(Order::find()->id($other->id)->one(), true), 'The other order is permanently deleted.');
    $check($statuses($hardIds) === [PurchasedTicket::RESERVATION_STATUS_CANCELLED] && $load($hardIds[0])->orderId === null, 'Permanently deleting an order cancels its purchased tickets.');
    $check($ticket($ticketId)->getStock() === 1, 'Its seat is free again.');
    $check($service->canRestorePurchasedTicket($load($hardIds[0])), 'With no order left to wait for, its purchased ticket can be restored while there’s room.');

    // Already cancelled purchased tickets keep their reason. Deleting a cart touches nothing.
    $before = $load($ids[0])->cancelledReason;
    $check($app->getElements()->deleteElement(Order::find()->id($order->id)->one()), 'The restored order is trashed again.');
    $check($load($ids[0])->cancelledReason === $before && $load($ids[1])->cancelledReason === 'Order deleted.', 'A purchased ticket that was already cancelled keeps its reason.');
    $check($ticket($ticketId)->getStock() === 2, 'Trashing the restored order again frees the seat of its restored purchased ticket.');
    $incomplete = $cart($ticket($ticketId), 1);
    $check($app->getElements()->deleteElement($incomplete) && $ticket($ticketId)->getStock() === 2, 'Deleting a cart changes nothing.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks order delete checks on PHP " . PHP_VERSION . ".\n";
