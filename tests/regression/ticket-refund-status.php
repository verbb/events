<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\commerce\gateways\Dummy;
use craft\commerce\records\Transaction as TransactionRecord;
use craft\commerce\services\Payments;
use craft\helpers\StringHelper;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use yii\base\Event as YiiEvent;

// Refunds go through Commerce's Payments service with its Dummy gateway, which fails a refund whose note is
// `fail`. Needs a disposable application with an event type and an enabled Dummy gateway. Fixtures roll back.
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
$commerce = Commerce::getInstance();
$gateway = null;
foreach ($commerce->getGateways()->getAllGateways() as $candidate) {
    if ($candidate instanceof Dummy) {
        $gateway = $candidate;
        break;
    }
}
if (!$gateway) {
    throw new RuntimeException('An enabled Commerce Dummy gateway is required.');
}
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0];
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$settings = Events::$plugin->getSettings();
$originalSetting = $settings->cancelPurchasedTicketsOnRefund;
$settings->cancelPurchasedTicketsOnRefund = true;

// A completed, fully paid order for $qty tickets at $50.
$paidOrder = static function(int $qty) use ($save, $type, $siteId, $commerce, $gateway): array {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Refund status regression', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+6 months'), 'endDate' => new DateTime('+6 months +2 hours')]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Standard', 'price' => 50, 'capacity' => 10]));
    $event->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->siteId($siteId)->one();
    $order = new Order(['number' => StringHelper::randomString(32), 'orderSiteId' => $siteId, 'storeId' => $commerce->getStores()->getCurrentStore()->id, 'email' => 'refund-' . StringHelper::randomString(10) . '@example.test', 'gatewayId' => $gateway->id]);
    $save($order);
    $line = $commerce->getLineItems()->create($order, ['purchasableId' => $ticket->id, 'qty' => $qty]);
    $line->refresh();
    $order->addLineItem($line);
    $save($order);
    if (!$order->markAsComplete()) {
        throw new RuntimeException('Fixture order did not complete.');
    }
    $payment = $commerce->getTransactions()->createTransaction($order, null, TransactionRecord::TYPE_PURCHASE);
    $payment->status = TransactionRecord::STATUS_SUCCESS;
    $payment->reference = StringHelper::randomString(12);
    if (!$commerce->getTransactions()->saveTransaction($payment)) {
        throw new RuntimeException('Fixture payment did not save: ' . json_encode($payment->getErrors()));
    }
    return [$order, $ticket, $payment];
};
$active = static fn(Order $order): int => (int)PurchasedTicket::find()
    ->orderId($order->id)
    ->reservationStatus(PurchasedTicket::RESERVATION_STATUS_ACTIVE)
    ->status(null)
    ->count();

$transaction = $app->db->beginTransaction();
try {
    // A refund the gateway rejects returns no money, so the tickets must stay issued.
    [$order, $ticket, $payment] = $paidOrder(2);
    $check($active($order) === 2, 'The paid fixture order must issue two tickets.');
    $refund = $commerce->getPayments()->refundTransaction($payment, 100, 'fail');
    $check($refund->status === TransactionRecord::STATUS_FAILED, 'The Dummy gateway must fail a refund noted `fail`.');
    $check($active($order) === 2, 'A failed refund must not cancel purchased tickets.');
    $check(Ticket::find()->id($ticket->id)->one()->getStock() === 8, 'A failed refund must not release the seats.');

    // The same refund succeeding still cancels the tickets.
    $refund = $commerce->getPayments()->refundTransaction($payment, 100, 'ok');
    $check($refund->status === TransactionRecord::STATUS_SUCCESS, 'The Dummy gateway must accept an ordinary refund.');
    $check($active($order) === 0, 'A successful full refund must cancel the purchased tickets.');
    $check(Ticket::find()->id($ticket->id)->one()->getStock() === 10, 'A successful full refund must release the seats.');

    // Commerce treats a processing refund as accepted (the control panel reports it as refunded), so it cancels too.
    [$order, $ticket, $payment] = $paidOrder(2);
    $processing = static function(YiiEvent $event): void {
        $event->refundTransaction->status = TransactionRecord::STATUS_PROCESSING;
    };
    YiiEvent::on(Payments::class, Payments::EVENT_AFTER_REFUND_TRANSACTION, $processing, null, false);
    try {
        $commerce->getPayments()->refundTransaction($payment, 100, 'ok');
    } finally {
        YiiEvent::off(Payments::class, Payments::EVENT_AFTER_REFUND_TRANSACTION, $processing);
    }
    $check($active($order) === 0, 'A processing refund must cancel the purchased tickets.');

    // Partial refunds that stay processing each cancel what they cover. Commerce leaves them out of the order's balance.
    [$order, $ticket, $payment] = $paidOrder(3);
    $processing = static function(YiiEvent $event) use ($app): void {
        $event->refundTransaction->status = TransactionRecord::STATUS_PROCESSING;
        $app->db->createCommand()->update(TransactionRecord::tableName(), ['status' => TransactionRecord::STATUS_PROCESSING], ['id' => $event->refundTransaction->id])->execute();
        $event->transaction->getOrder()->setTransactions(null);
    };
    YiiEvent::on(Payments::class, Payments::EVENT_AFTER_REFUND_TRANSACTION, $processing, null, false);
    try {
        foreach ([2, 1] as $left) {
            $commerce->getPayments()->refundTransaction($payment, 50, 'ok');
            $check($active($order) === $left, "A partial processing refund must cancel one ticket, leaving $left.");
        }
    } finally {
        YiiEvent::off(Payments::class, Payments::EVENT_AFTER_REFUND_TRANSACTION, $processing);
    }

    // A gateway can settle a processing refund later by changing its transaction's status. What's then still paid for
    // depends on how it settled. Each case starts with 4 tickets, one of them cancelled by a $50 processing refund.
    $settled = static function(string $status) use ($app, $commerce, $paidOrder, $processing, $active, $check): array {
        [$order, $ticket, $payment] = $paidOrder(4);
        YiiEvent::on(Payments::class, Payments::EVENT_AFTER_REFUND_TRANSACTION, $processing, null, false);
        try {
            $refund = $commerce->getPayments()->refundTransaction($payment, 50, 'ok');
        } finally {
            YiiEvent::off(Payments::class, Payments::EVENT_AFTER_REFUND_TRANSACTION, $processing);
        }
        $check($active($order) === 3, 'The processing refund must cancel one of four tickets.');
        $app->db->createCommand()->update(TransactionRecord::tableName(), ['status' => $status], ['id' => $refund->id])->execute();
        // The next refund is a new request, which loads the order and its payment again.
        return [$order, $commerce->getTransactions()->getTransactionById($payment->id)];
    };
    $cancelOne = static function(Order $order) use ($check): void {
        $purchasedTicket = PurchasedTicket::find()->orderId($order->id)->reservationStatus(PurchasedTicket::RESERVATION_STATUS_ACTIVE)->status(null)->one();
        $check(Events::$plugin->getPurchasedTickets()->cancelPurchasedTicket($purchasedTicket), 'The fixture purchased ticket must cancel.');
    };

    // It succeeded, so two tickets are refunded once staff cancel and refund another.
    [$order, $payment] = $settled(TransactionRecord::STATUS_SUCCESS);
    $cancelOne($order);
    $commerce->getPayments()->refundTransaction($payment, 50, 'ok');
    $check($active($order) === 2, 'A processing refund that succeeded must only count once: ' . $active($order));

    // It failed, so its ticket is still paid for. Refunding it again must not cancel another one.
    [$order, $payment] = $settled(TransactionRecord::STATUS_FAILED);
    $commerce->getPayments()->refundTransaction($payment, 50, 'ok');
    $check($active($order) === 3, 'Repeating a processing refund that failed must not cancel another ticket: ' . $active($order));
    $payment = $commerce->getTransactions()->getTransactionById($payment->id);
    $cancelOne($order);
    $commerce->getPayments()->refundTransaction($payment, 50, 'ok');
    $check($active($order) === 2, 'Cancelling and refunding a ticket after that must not cancel another one: ' . $active($order));

    // With the setting off, nothing is cancelled even for a successful refund.
    [$order, $ticket, $payment] = $paidOrder(1);
    $settings->cancelPurchasedTicketsOnRefund = false;
    $commerce->getPayments()->refundTransaction($payment, 50, 'ok');
    $check($active($order) === 1, 'Refunds must not cancel tickets when the setting is off.');
} finally {
    $settings->cancelPurchasedTicketsOnRefund = $originalSetting;
    $transaction->rollBack();
}
echo "Passed $checks ticket refund status checks on PHP " . PHP_VERSION . ".\n";
