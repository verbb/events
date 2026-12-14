<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\commerce\events\OrderStatusEvent;
use craft\commerce\gateways\Dummy;
use craft\commerce\models\OrderStatus;
use craft\commerce\records\Transaction as TransactionRecord;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Email;
use craft\helpers\StringHelper;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// Line item options are copied onto purchased tickets as the customer typed them. A value that fails its field's
// validation must not stop the ticket from being checked in or out, cancelled or restored.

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
$failures = [];
$check = static function(bool $condition, string $message) use (&$checks, &$failures): void {
    if (!$condition) {
        $failures[] = $message;

        return;
    }
    $checks++;
};
$require = static function(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$require($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'An explicitly named disposable database is required.');
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$commerce = Commerce::getInstance();
$gateway = array_values(array_filter([...$commerce->getGateways()->getAllGateways()], static fn($gateway) => $gateway instanceof Dummy))[0] ?? null;
$require($gateway !== null, 'An enabled Commerce Dummy gateway is required.');
$siteId = $app->sites->getPrimarySite()->id;
$app->sites->setCurrentSite($siteId);
$app->projectConfig->writeYamlAutomatically = false;
Events::$plugin->getSettings()->releaseCapacityOrderStatusHandles = ['cancelled'];
Events::$plugin->getSettings()->cancelPurchasedTicketsOnRefund = true;
$transaction = $app->db->beginTransaction();

try {
    $field = new Email(['name' => 'Attendee email regression', 'handle' => 'attendeeEmailRegression']);
    $require($app->fields->saveField($field), 'An Email field can be saved.');
    $type = new EventType(['name' => 'Invalid content regression', 'handle' => 'invalidContentRegression']);
    $type->setSiteSettings([$siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false])]);
    $tab = $type->getTicketTypeFieldLayout()->getTabs()[0];
    $tab->setElements([...$tab->getElements(), new CustomField($field)]);
    $require(Events::$plugin->getEventTypes()->saveEventType($type), 'The event type can be saved.');

    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Attendee night', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+1 month'), 'endDate' => new DateTime('+1 month +2 hours')]);
    $save($session);
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Entry', 'price' => 10, 'capacity' => 20]);
    $save($ticketType);
    $event->updateTickets();
    $ticketId = Ticket::find()->eventId($event->id)->one()->id;

    // Buys one ticket with the attendee's email as a line item option, as the docs' add to cart form does.
    $buy = static function(string $email) use ($siteId, $ticketId, $commerce, $gateway, $save, $require): array {
        $order = new Order(['number' => StringHelper::randomString(32), 'orderSiteId' => $siteId, 'storeId' => $commerce->getStores()->getCurrentStore()->id, 'email' => 'buyer@example.test', 'gatewayId' => $gateway->id]);
        $save($order);
        $order->addLineItem($commerce->getLineItems()->create($order, ['purchasableId' => $ticketId, 'qty' => 1, 'options' => ['attendeeEmailRegression' => $email]]));
        $save($order);
        $require($order->markAsComplete(), 'The order completes.');
        $purchased = PurchasedTicket::find()->orderId($order->id)->one();
        $require($purchased !== null, 'The order issues a purchased ticket.');

        return [$order, $purchased->id];
    };
    $load = static fn(int $id): PurchasedTicket => PurchasedTicket::find()->id($id)->status(null)->one();
    $service = Events::$plugin->getPurchasedTickets();

    foreach (['valid' => 'jane@example.test', 'invalid' => 'jane@example'] as $label => $email) {
        [$order, $id] = $buy($email);
        $purchased = $load($id);
        $require($purchased->getFieldValue($field->handle) === $email, "$label: the attendee's value is stored as typed.");
        $require($purchased->validate() === ($label === 'valid'), "$label: the fixture's value has the expected validity.");

        $check($service->checkInPurchasedTicket($load($id)) && $load($id)->checkedIn, "$label: the ticket can be checked in.");
        $check($service->checkOutPurchasedTicket($load($id)) && !$load($id)->checkedIn, "$label: the ticket can be checked out.");
        $check($service->cancelPurchasedTicket($load($id), 'Requested') && $load($id)->getIsCancelled(), "$label: the ticket can be cancelled.");
        $check($service->restorePurchasedTicket($load($id)) && $load($id)->getIsActive(), "$label: the ticket can be restored.");
        $check($load($id)->getFieldValue($field->handle) === $email, "$label: the attendee's value is kept.");

        // An order status that releases capacity.
        $status = new OrderStatus(['name' => 'Cancelled', 'handle' => 'cancelled', 'storeId' => $order->storeId]);
        $statusOrder = new class(['id' => $order->id]) extends Order {
            public ?OrderStatus $testStatus = null;

            public function getOrderStatus(): ?OrderStatus
            {
                return $this->testStatus;
            }
        };
        $statusOrder->testStatus = $status;
        $service->onOrderStatusChange(new OrderStatusEvent(['order' => $statusOrder]));
        $check($load($id)->getIsCancelled(), "$label: a cancelled order status cancels the ticket.");
        $check($load($id)->cancelledReason === 'Order status changed to Cancelled.', "$label: the reason is recorded.");

        // A refund of the order, through Commerce.
        [$order, $id] = $buy($email);
        $payment = $commerce->getTransactions()->createTransaction($order, null, TransactionRecord::TYPE_PURCHASE);
        $payment->status = TransactionRecord::STATUS_SUCCESS;
        $payment->reference = StringHelper::randomString(12);
        $require($commerce->getTransactions()->saveTransaction($payment), 'The order is paid.');
        $require($load($id)->getIsActive(), "$label: the paid ticket is active.");
        $refund = $commerce->getPayments()->refundTransaction($payment, $payment->paymentAmount, 'ok');
        $require($refund->status === TransactionRecord::STATUS_SUCCESS, 'The Dummy gateway accepts the refund.');
        $check($load($id)->getIsCancelled(), "$label: a refund cancels the ticket.");
    }

    // Restoring on its own, for a ticket that was cancelled before its value became invalid.
    [, $id] = $buy('jane@example.test');
    $require($service->cancelPurchasedTicket($load($id)), 'A ticket with a valid value can be cancelled.');
    $purchased = $load($id);
    $purchased->setFieldValue($field->handle, 'jane@example');
    $require($app->elements->saveElement($purchased, false), 'The invalid value is stored.');
    $check($service->restorePurchasedTicket($load($id)) && $load($id)->getIsActive(), 'A cancelled ticket with an invalid value can be restored.');

    // Editing the ticket itself still validates.
    [, $id] = $buy('jane@example');
    $check(!$app->elements->saveElement($load($id)), 'An ordinary save still reports the invalid value.');
} finally {
    $transaction->rollBack();
}

if ($failures) {
    throw new RuntimeException(implode("\n", $failures));
}

echo "Passed $checks purchased ticket invalid content checks on PHP " . PHP_VERSION . ".\n";
