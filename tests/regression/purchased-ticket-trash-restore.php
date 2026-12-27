<?php

use craft\commerce\elements\Order;
use craft\commerce\models\OrderStatus;
use craft\commerce\Plugin as Commerce;
use craft\elements\actions\Delete;
use craft\elements\User;
use craft\helpers\StringHelper;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\Events;

// Restoring a purchased ticket from the trash, such as with `php craft elements/restore`, takes its seat again. It needs the same
// checks as **Restore tickets**.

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
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'An explicitly named disposable database is required.');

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
$trash = static function(int $id) use ($app, $load, $check): void {
    $check($app->elements->deleteElement($load($id)), 'The purchased ticket is trashed.');
};
$restore = static fn(int $id): bool => $app->elements->restoreElement(PurchasedTicket::find()->id($id)->status(null)->trashed()->one());
$inTrash = static fn(int $id): bool => PurchasedTicket::find()->id($id)->status(null)->trashed()->exists();
$transaction = $app->db->beginTransaction();

try {
    $app->getUser()->setIdentity(User::find()->admin()->one());
    $settings = Events::$plugin->getSettings();
    $settings->allowRestoreWhenOrderCancelled = false;
    $newTicket = static function(int $capacity) use ($type, $siteId, $save): int {
        $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Trash restore']);
        $save($event);
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+91 days 10:00'), 'endDate' => new DateTime('+91 days 12:00')]));
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Seat', 'price' => 0, 'capacity' => $capacity]));
        $event->updateTickets();

        return Ticket::find()->eventId($event->id)->status(null)->one()->id;
    };

    // Its seat
    $ticketId = $newTicket(1);
    [, [$first]] = $buy($ticket($ticketId), 1);
    $trash($first);
    $check($restore($first) && $load($first)->getIsActive() && $ticket($ticketId)->getStock() === 0, 'It’s restored while its seat is free.');
    $trash($first);
    [, [$second]] = $buy($ticket($ticketId), 1);
    $check(!$restore($first) && $inTrash($first) && $ticket($ticketId)->getStock() === 0, 'It stays in the trash once its seat has been sold again.');

    // A disabled one doesn't hold a seat, and enabling it checks for one
    $trash($second);
    $app->db->createCommand()->update('{{%elements}}', ['enabled' => false], ['id' => $first])->execute();
    $check($restore($second) && $restore($first) && $ticket($ticketId)->getStock() === 0, 'A disabled one can be restored without a free seat.');
    $element = $load($first);
    $element->enabled = true;
    $check(!$app->elements->saveElement($element), 'It can’t be enabled without one.');

    // A cancelled one stays cancelled
    $service->cancelPurchasedTicket($load($second));
    $trash($second);
    [, [$third]] = $buy($ticket($ticketId), 1);
    $check($restore($second) && $load($second)->getIsCancelled() && $load($third)->getIsActive(), 'A cancelled one can be restored without a free seat, and stays cancelled.');

    // Moving to the trash isn't permanent, but deleting from the trash is
    $app->request->setIsCpRequest(true);
    $actions = array_filter(PurchasedTicket::actions('*'), static fn($action) => $action instanceof Delete);
    $action = reset($actions);
    $action->setElementType(PurchasedTicket::class);
    $check(!str_contains($action->getConfirmationMessage(), 'permanently'), 'Deleting says they can’t be restored, not that it’s permanent: ' . $action->getConfirmationMessage());
    $action->setHardDelete();
    $check(str_contains($action->getConfirmationMessage(), 'permanently') && $action->confirmationMessage === null, 'Deleting from the trash says it’s permanent: ' . $action->getConfirmationMessage());
    $app->request->setIsCpRequest(false);

    // Its order in the trash
    $ticketId = $newTicket(5);
    [$order, [$id]] = $buy($ticket($ticketId), 1);
    $trash($id);
    $check($app->elements->deleteElement(Order::find()->id($order->id)->one()), 'The order is trashed.');
    $check(!$restore($id) && $inTrash($id), 'It stays in the trash while its order is there.');
    $check($app->elements->restoreElement(Order::find()->id($order->id)->trashed()->one()) && $restore($id) && $load($id)->getIsActive(), 'It’s restored once its order is.');

    // An order status that releases its seats
    $status = $order->getOrderStatus() ?? Commerce::getInstance()->getOrderStatuses()->getDefaultOrderStatus($order->storeId);
    $check($status instanceof OrderStatus, 'The order has a status.');
    $app->db->createCommand()->update('{{%commerce_orders}}', ['orderStatusId' => $status->id], ['id' => $order->id])->execute();
    $trash($id);
    $handles = $settings->releaseCapacityOrderStatusHandles;
    $settings->releaseCapacityOrderStatusHandles = [$status->handle];
    $check(!$restore($id) && $inTrash($id), 'It stays in the trash while its order’s status releases its seats.');
    $settings->allowRestoreWhenOrderCancelled = true;
    $check($restore($id), 'It’s restored with Allow Restore When Order Cancelled on.');
    $settings->releaseCapacityOrderStatusHandles = $handles;
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks trashed purchased ticket checks on PHP " . PHP_VERSION . ".\n";
