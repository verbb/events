<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\commerce\gateways\Dummy;
use craft\commerce\models\Discount;
use craft\commerce\models\PaymentCurrency;
use craft\commerce\records\Transaction as TransactionRecord;
use craft\helpers\StringHelper;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// How many purchased tickets a successful Commerce refund cancels. Refunds go through Commerce's Payments
// service with its Dummy gateway. Needs a disposable application with an event type and an enabled Dummy
// gateway. Fixtures, including the discount, roll back.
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

// $50 tickets, one per ticket type, unless other prices are given.
$tickets = static function(int $typeCount = 1, array $prices = []) use ($save, $type, $siteId): array {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Refund quantity regression', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+6 months'), 'endDate' => new DateTime('+6 months +2 hours')]));
    for ($i = 0; $i < $typeCount; $i++) {
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Standard ' . $i, 'price' => $prices[$i] ?? 50, 'capacity' => 10]));
    }
    $event->updateTickets();
    return Ticket::find()->eventId($event->id)->siteId($siteId)->orderBy(['id' => SORT_ASC])->all();
};
// A completed order paid in full by successful Dummy transactions: one for the whole total, or one per amount in
// $paymentAmounts, optionally in another payment currency. $lines maps ticket IDs to quantities. Returns the order
// followed by its payments.
$paidOrder = static function(array $lines, ?array $paymentAmounts = null, ?string $paymentCurrency = null) use ($save, $siteId, $commerce, $gateway): array {
    $order = new Order(['number' => StringHelper::randomString(32), 'orderSiteId' => $siteId, 'storeId' => $commerce->getStores()->getCurrentStore()->id, 'email' => 'refund-' . StringHelper::randomString(10) . '@example.test', 'gatewayId' => $gateway->id]);
    if ($paymentCurrency) {
        $order->paymentCurrency = $paymentCurrency;
    }
    $save($order);
    foreach ($lines as $ticketId => $qty) {
        $line = $commerce->getLineItems()->create($order, ['purchasableId' => $ticketId, 'qty' => $qty]);
        $line->refresh();
        $order->addLineItem($line);
    }
    $save($order);
    if (!$order->markAsComplete()) {
        throw new RuntimeException('Fixture order did not complete.');
    }
    $payments = [];
    foreach ($paymentAmounts ?? [null] as $amount) {
        $payment = $commerce->getTransactions()->createTransaction($order, null, TransactionRecord::TYPE_PURCHASE);
        if ($amount !== null) {
            $payment->amount = $amount;
            $payment->paymentAmount = $amount;
        }
        $payment->status = TransactionRecord::STATUS_SUCCESS;
        $payment->reference = StringHelper::randomString(12);
        if (!$commerce->getTransactions()->saveTransaction($payment)) {
            throw new RuntimeException('Fixture payment did not save: ' . json_encode($payment->getErrors()));
        }
        $payments[] = $payment;
    }
    return [$order, ...$payments];
};
$refund = static function($payment, float $amount) use ($commerce, $check): void {
    $refund = $commerce->getPayments()->refundTransaction($payment, $amount, 'ok');
    $check($refund->status === TransactionRecord::STATUS_SUCCESS, 'The Dummy gateway must accept the refund.');
};
$active = static fn(Order $order): int => (int)PurchasedTicket::find()
    ->orderId($order->id)
    ->reservationStatus(PurchasedTicket::RESERVATION_STATUS_ACTIVE)
    ->status(null)
    ->count();
// An order's purchased tickets for one of its tickets, oldest first.
$purchased = static fn(Order $order, Ticket $ticket): array => PurchasedTicket::find()
    ->orderId($order->id)
    ->ticketId($ticket->id)
    ->status(null)
    ->orderBy(['id' => SORT_ASC])
    ->all();
// What staff do before refunding: cancel a purchased ticket, or change the completed order's line items. The order is
// loaded again, as Commerce does in the later refund request.
$cancel = static function(PurchasedTicket $purchasedTicket) use ($check): void {
    $check(Events::$plugin->getPurchasedTickets()->cancelPurchasedTicket($purchasedTicket), 'The fixture purchased ticket must cancel.');
};
$editLines = static function(Order $order, array $quantities) use ($app, $commerce, $save): array {
    $order = Order::find()->id($order->id)->status(null)->one();
    $lines = [];
    foreach ($order->getLineItems() as $line) {
        if ($qty = $quantities[$line->purchasableId] ?? 0) {
            $line->qty = $qty;
            $lines[] = $line;
        }
    }
    $order->setLineItems($lines);
    $save($order);
    $order = Order::find()->id($order->id)->status(null)->one();
    $payments = $order->getTransactions();
    return [$order, ...$payments];
};

$transaction = $app->db->beginTransaction();
try {
    // A small partial refund (a goodwill credit) doesn't cover a ticket.
    [$ticket] = $tickets();
    [$order, $payment] = $paidOrder([$ticket->id => 1]);
    $refund($payment, 10);
    $check($active($order) === 1, 'A $10 refund on a $50 ticket must not cancel it.');
    $check(Ticket::find()->id($ticket->id)->one()->getStock() === 9, 'A $10 refund must not release the seat.');
    $refund($payment, 40);
    $check($active($order) === 0, 'Refunding the rest of the payment must cancel the ticket.');

    [$ticket] = $tickets();
    [$order, $payment] = $paidOrder([$ticket->id => 2]);
    $refund($payment, 5);
    $check($active($order) === 2, 'A $5 refund must not cancel a ticket.');
    $refund($payment, 50);
    $check($active($order) === 1, 'Refunding one ticket’s price must cancel one ticket.');

    // A full refund of a discounted order returns everything, so every ticket is cancelled.
    [$ticket] = $tickets();
    $discount = new Discount();
    $discount->storeId = $commerce->getStores()->getCurrentStore()->id;
    $discount->name = 'Refund quantity regression';
    $discount->enabled = true;
    $discount->allPurchasables = false;
    $discount->allCategories = true;
    $discount->setPurchasableIds([$ticket->id]);
    $discount->baseDiscount = -40;
    $check($commerce->getDiscounts()->saveDiscount($discount), 'The discount fixture must save: ' . json_encode($discount->getErrors()));
    [$order, $payment] = $paidOrder([$ticket->id => 2]);
    $check((float)$order->getTotalPaid() === 60.0, 'The discounted fixture order must total $60.');
    $refund($payment, 60);
    $check($active($order) === 0, 'A full refund of a discounted order must cancel every ticket.');
    $check(Ticket::find()->id($ticket->id)->one()->getStock() === 10, 'A full refund of a discounted order must release every seat.');

    // Discounted tickets refunded one at a time: each $30 refund is one ticket the customer paid for.
    [$order, $payment] = $paidOrder([$ticket->id => 2]);
    $refund($payment, 30);
    $check($active($order) === 1, 'Refunding one discounted ticket’s paid price must cancel one ticket.');
    $refund($payment, 30);
    $check($active($order) === 0, 'Refunding the rest of a discounted order must cancel the remaining ticket.');

    // A refund is measured against the discounted price: $20 is two thirds of a $30 ticket, but under half of the
    // $50 list price.
    [$order, $payment] = $paidOrder([$ticket->id => 2]);
    $refund($payment, 20);
    $check($active($order) === 1, 'A $20 refund on tickets discounted to $30 must cancel one ticket.');
    $commerce->getDiscounts()->deleteDiscountById($discount->id);

    // An order paid by two payments: fully refunding one of them returns only the tickets it paid for.
    [$ticket] = $tickets();
    [$order, $first, $second] = $paidOrder([$ticket->id => 2], [50, 50]);
    $check((float)$order->getTotalPaid() === 100.0, 'The two-payment fixture order must be paid in full.');
    $refund($first, 50);
    $check($active($order) === 1, 'Fully refunding one of two $50 payments must cancel one ticket, not both.');
    $check(Ticket::find()->id($ticket->id)->one()->getStock() === 9, 'Fully refunding one of two payments must release one seat.');
    $refund($second, 50);
    $check($active($order) === 0, 'Refunding the second payment as well must cancel the remaining ticket.');

    // The same, with the first payment refunded in two steps.
    [$order, $first, $second] = $paidOrder([$ticket->id => 2], [50, 50]);
    $refund($first, 20);
    $check($active($order) === 2, 'A $20 refund of one payment must not cancel a $50 ticket.');
    $refund($first, 30);
    $check($active($order) === 1, 'Finishing the refund of one of two payments must cancel one ticket, not both.');

    // Staff cancel one of two tickets, then refund it. The other is still paid for.
    [$ticket] = $tickets();
    [$order, $payment] = $paidOrder([$ticket->id => 2]);
    [$first, $second] = $purchased($order, $ticket);
    $cancel($second);
    $refund($payment, 50);
    $check($active($order) === 1 && $purchased($order, $ticket)[0]->getIsActive(), 'Refunding a ticket staff already cancelled must not cancel another one.');
    $check(Ticket::find()->id($ticket->id)->one()->getStock() === 9, 'Refunding a ticket staff already cancelled must not release another seat.');
    $refund($payment, 50);
    $check($active($order) === 0, 'Refunding the rest of the order must cancel the ticket that was left.');

    // One cancelled ticket only accounts for one ticket's refund.
    [$ticket] = $tickets();
    [$order, $payment] = $paidOrder([$ticket->id => 3]);
    $cancel($purchased($order, $ticket)[0]);
    $refund($payment, 100);
    $check($active($order) === 1, 'Refunding two of three tickets, one of them already cancelled, must cancel one more.');

    // The same when the first ticket was deleted.
    [$ticket] = $tickets();
    [$order, $payment] = $paidOrder([$ticket->id => 2]);
    $check($app->elements->deleteElement($purchased($order, $ticket)[0]), 'The fixture purchased ticket must delete.');
    $refund($payment, 50);
    $check($active($order) === 1, 'Refunding a ticket staff already deleted must not cancel another one.');

    // A ticket staff restore after its refund can still be cancelled by the next one.
    [$ticket] = $tickets();
    [$order, $payment] = $paidOrder([$ticket->id => 3]);
    $refund($payment, 50);
    $check(Events::$plugin->getPurchasedTickets()->restorePurchasedTicket($purchased($order, $ticket)[0]), 'The fixture purchased ticket must restore.');
    $refund($payment, 50);
    $check($active($order) === 2, 'A second refund must cancel one ticket after the first one was restored.');

    // A ticket moved to another order before Events 3.5 kept this order's line item, which paid for it. Refunding one
    // ticket cancels the one that's still on this order.
    [$ticket] = $tickets();
    [$order, $payment] = $paidOrder([$ticket->id => 2]);
    [$other] = $paidOrder([$ticket->id => 1]);
    [$moved, $kept] = $purchased($order, $ticket);
    $moved->orderId = $other->id;
    $moved->setOrder($other);
    $save($moved);
    $check($purchased($order, $ticket)[0]->id === $kept->id && $moved->lineItemId === $kept->lineItemId, 'The moved fixture ticket must keep the first order’s line item.');
    $refund($payment, 50);
    $check($active($order) === 0, 'Refunding one ticket must cancel the one still on the order.');
    $check($active($other) === 2, 'Refunding the first order must not cancel a ticket on the other one.');

    // Staff remove one of two ticket lines and refund its price. The line that's left is still paid for, whether or not
    // they cancelled the removed line's ticket first.
    foreach ([true, false] as $cancelFirst) {
        [$general, $vip] = $tickets(2, [100, 200]);
        [$order] = $paidOrder([$general->id => 1, $vip->id => 1]);
        if ($cancelFirst) {
            $cancel($purchased($order, $vip)[0]);
        }
        [$order, $payment] = $editLines($order, [$general->id => 1]);
        $check((float)$order->getTotalPrice() === 100.0 && (float)$order->getTotalPaid() === 300.0, 'The edited fixture order must total $100, with $300 paid.');
        $refund($payment, 200);
        $check($purchased($order, $general)[0]->getIsActive(), 'Refunding a removed ticket line must not cancel the ticket on the line that’s left.');
        $check($purchased($order, $vip)[0]->getIsActive() === !$cancelFirst, 'Refunding a removed ticket line must leave its purchased ticket as staff left it.');
    }

    [$general, $vip] = $tickets(2, [100, 200]);
    [$order] = $paidOrder([$general->id => 3, $vip->id => 1]);
    [$order, $payment] = $editLines($order, [$general->id => 3]);
    $refund($payment, 200);
    $check(count(array_filter($purchased($order, $general), static fn(PurchasedTicket $ticket): bool => $ticket->getIsActive())) === 3, 'Refunding a removed ticket line must not cancel any of the tickets on the line that’s left.');
    $refund($payment, 100);
    $check(count(array_filter($purchased($order, $general), static fn(PurchasedTicket $ticket): bool => $ticket->getIsActive())) === 2, 'Refunding one ticket on the line that’s left must still cancel one.');

    // Staff lower the line's quantity and refund the difference, which leaves one purchased ticket too many unless they
    // cancelled it first.
    foreach ([true, false] as $cancelFirst) {
        [$ticket] = $tickets();
        [$order] = $paidOrder([$ticket->id => 3]);
        if ($cancelFirst) {
            $cancel($purchased($order, $ticket)[0]);
        }
        [$order, $payment] = $editLines($order, [$ticket->id => 2]);
        $refund($payment, 50);
        $check($active($order) === 2, $cancelFirst ? 'Refunding a lowered quantity must not cancel another ticket when staff already cancelled one.' : 'Refunding a lowered quantity must cancel the extra ticket.');
    }

    // Several ticket lines: a partial refund can't be attributed, a full refund cancels everything.
    [$first, $second] = $tickets(2);
    [$order, $payment] = $paidOrder([$first->id => 1, $second->id => 1]);
    $refund($payment, 50);
    $check($active($order) === 2, 'A partial refund on a multi-line order must not cancel tickets.');
    $refund($payment, 50);
    $check($active($order) === 0, 'Refunding the rest of a multi-line order must cancel every ticket.');

    [$first, $second] = $tickets(2);
    [$order, $payment] = $paidOrder([$first->id => 1, $second->id => 1]);
    $refund($payment, 100);
    $check($active($order) === 0, 'A full refund of a multi-line order must cancel every ticket.');

    // An order paid in another currency. Commerce passes the refund amount in the payment currency, but ticket prices
    // are in the store's currency: 100 EUR at 2 EUR to the dollar is $50, one ticket.
    $euro = new PaymentCurrency(['storeId' => $commerce->getStores()->getCurrentStore()->id, 'iso' => 'EUR', 'rate' => 2]);
    $check($commerce->getPaymentCurrencies()->savePaymentCurrency($euro), 'The payment currency fixture must save: ' . json_encode($euro->getErrors()));
    // Commerce keeps its payment currency list for the request.
    (new ReflectionProperty($commerce->getPaymentCurrencies(), '_allPaymentCurrencies'))->setValue($commerce->getPaymentCurrencies(), null);
    [$ticket] = $tickets();
    [$order, $payment] = $paidOrder([$ticket->id => 2], null, 'EUR');
    $check((float)$payment->paymentAmount === 200.0 && (float)$payment->amount === 100.0, 'The fixture order must be paid 200 EUR for $100.');
    $refund($payment, 100);
    $check($active($order) === 1, 'Refunding 100 EUR ($50) must cancel one ticket, not two.');
    $refund($payment, 100);
    $check($active($order) === 0, 'Refunding the rest of a payment in another currency must cancel the remaining ticket.');
} finally {
    $settings->cancelPurchasedTicketsOnRefund = $originalSetting;
    $transaction->rollBack();
}
echo "Passed $checks ticket refund quantity checks on PHP " . PHP_VERSION . ".\n";
