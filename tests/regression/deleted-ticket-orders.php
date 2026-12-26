<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\commerce\enums\LineItemType;
use craft\commerce\events\MailEvent;
use craft\commerce\gateways\Dummy;
use craft\commerce\models\Email;
use craft\commerce\records\Transaction as TransactionRecord;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\mail\Message;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// Refunds and emails for orders whose ticket has been permanently deleted, after its ticket type was purged from the trash
// or its session was deleted. The purchased tickets keep their order and line item. Needs a disposable application with an
// event type and an enabled Dummy gateway. Fixtures roll back.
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
if (!enum_exists(LineItemType::class)) {
    echo json_encode(['skipped' => 'Custom line items need Commerce 5.1 or later.']), "\n";
    return;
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
$originalSettings = [$settings->cancelPurchasedTicketsOnRefund, $settings->attachPdfToEmails];
$settings->cancelPurchasedTicketsOnRefund = true;


// Tickets for each combination of session and ticket type, in that order.
$tickets = static function(array $prices, int $sessions = 1) use ($save, $type, $siteId): array {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Deleted ticket regression', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    for ($i = 1; $i <= $sessions; $i++) {
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime("+$i months"), 'endDate' => new DateTime("+$i months +2 hours")]));
    }
    foreach ($prices as $price) {
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Ticket $' . $price, 'price' => $price, 'capacity' => 10]));
    }
    $event->updateTickets();
    $tickets = Ticket::find()->eventId($event->id)->siteId($siteId)->all();
    usort($tickets, static fn(Ticket $a, Ticket $b) => [$a->sessionId, $a->typeId] <=> [$b->sessionId, $b->typeId]);
    return $tickets;
};
// A completed order for one of each ticket, paid in full. A number adds a custom line item at that price, which needs
// Commerce 5.1. Returns the order and its payment.
$paidOrder = static function(Ticket|int ...$tickets) use ($save, $siteId, $commerce, $gateway): array {
    $order = new Order(['number' => StringHelper::randomString(32), 'orderSiteId' => $siteId, 'storeId' => $commerce->getStores()->getCurrentStore()->id, 'email' => 'deleted-' . StringHelper::randomString(10) . '@example.test', 'gatewayId' => $gateway->id]);
    $save($order);
    foreach ($tickets as $ticket) {
        $order->addLineItem($ticket instanceof Ticket ? $commerce->getLineItems()->create($order, ['purchasableId' => $ticket->id, 'qty' => 1]) : $commerce->getLineItems()->create($order, [
            'description' => 'Booking fee', 'sku' => 'BOOKING-FEE', 'price' => $ticket, 'qty' => 1,
            'taxCategoryId' => $commerce->getTaxCategories()->getDefaultTaxCategory()->id,
            'shippingCategoryId' => $commerce->getShippingCategories()->getDefaultShippingCategory($order->storeId)->id,
        ], LineItemType::Custom));
    }
    $save($order);
    $payment = $commerce->getTransactions()->createTransaction($order, null, TransactionRecord::TYPE_PURCHASE);
    $payment->status = TransactionRecord::STATUS_SUCCESS;
    $payment->reference = StringHelper::randomString(12);
    if (!$order->markAsComplete() || !$commerce->getTransactions()->saveTransaction($payment)) {
        throw new RuntimeException('Fixture order did not complete.');
    }
    return [$order, $payment];
};
// Refunds and emails sent again come in a later request, so the order is loaded again. Commerce keeps its tickets for the
// request.
$reload = static function(Order $order) use ($commerce): Order {
    (new ReflectionProperty($commerce->getPurchasables(), '_purchasableById'))->setValue($commerce->getPurchasables(), null);
    return Order::find()->id($order->id)->status(null)->one();
};
$refund = static function(array $orderAndPayment, float $amount) use ($commerce, $check, $reload): void {
    $order = $reload($orderAndPayment[0]);
    $payment = $commerce->getTransactions()->getTransactionById($orderAndPayment[1]->id);
    $payment->setOrder($order);
    $check($commerce->getPayments()->refundTransaction($payment, $amount, 'ok')->status === TransactionRecord::STATUS_SUCCESS, 'The Dummy gateway must accept the refund.');
};
// The prices of an order's active tickets. A purged ticket's price is still on its line item.
$active = static function(Order $order): array {
    $prices = array_map(
        static fn(PurchasedTicket $purchasedTicket): int => (int)$purchasedTicket->getLineItem()->price,
        PurchasedTicket::find()->orderId($order->id)->reservationStatus(PurchasedTicket::RESERVATION_STATUS_ACTIVE)->status(null)->all(),
    );
    sort($prices);
    return $prices;
};
$purge = static function(Ticket $ticket) use ($app, $check): void {
    $event = $ticket->getEvent();
    $check($app->elements->deleteElement($ticket->getType()), 'The fixture ticket type must delete.');
    $event->updateTickets();
    Db::update(Table::ELEMENTS, ['dateDeleted' => Db::prepareDateForDb(new DateTime('-1 year'))], ['id' => $ticket->typeId]);
    $app->getGc()->hardDeleteElements();
    $check(!(new Query())->from('{{%events_tickets}}')->where(['id' => $ticket->id])->exists(), 'The fixture ticket must be purged.');
};
$email = new Email(['name' => 'Deleted ticket regression', 'uid' => StringHelper::UUID()]);
$settings->attachPdfToEmails = [$email->uid => true];
$attachments = static function(Order $order) use ($email, $reload): int {
    $message = new Message();
    Events::$plugin->getTickets()->onBeforeSendEmail(new MailEvent(['craftEmail' => $message, 'commerceEmail' => $email, 'order' => $reload($order)]));
    return count($message->getSymfonyEmail()->getAttachments());
};

$transaction = $app->db->beginTransaction();
try {
    // The early bird ticket type is purged after these orders were paid.
    [$early, $general] = $tickets([100, 200]);
    $single = $paidOrder($early);
    $partial = $paidOrder($early);
    $mixed = $paidOrder($early, $general);
    $mixedFull = $paidOrder($early, $general);
    $staffCancelled = $paidOrder($early, $general);
    $withFee = $paidOrder($early, 25);
    $trashed = $paidOrder($early, $general);
    $purge($early);
    $check($active($single[0]) === [100] && $active($mixed[0]) === [100, 200], 'Purging a ticket type must leave its purchased tickets active.');

    $check($attachments($single[0]) === 1, 'An email sent again for an order must still have the PDF for a purged ticket.');

    $refund($single, 100);
    $check($active($single[0]) === [], 'A full refund must cancel a purged ticket.');
    $refund($partial, 10);
    $check($active($partial[0]) === [100], 'A small refund must not cancel a purged ticket.');
    $refund($partial, 80);
    $check($active($partial[0]) === [], 'A refund worth a purged ticket must cancel it, as it would before the purge.');

    // The order was sold with two ticket lines, so a partial refund can't be matched to either.
    $refund($mixed, 100);
    $check($active($mixed[0]) === [100, 200], 'Refunding a purged ticket’s price on an order with another ticket must not cancel the other one: ' . json_encode($active($mixed[0])));
    $refund($mixed, 200);
    $check($active($mixed[0]) === [], 'Refunding the rest must cancel both tickets.');
    $refund($mixedFull, 300);
    $check($active($mixedFull[0]) === [], 'A full refund must cancel a purged ticket and the other one.');

    // It still has two ticket lines after staff cancel or delete the purged one's purchased ticket.
    $purchased = static fn(array $orderAndPayment): PurchasedTicket => current(array_filter(PurchasedTicket::find()->orderId($orderAndPayment[0]->id)->status(null)->all(), static fn(PurchasedTicket $purchasedTicket) => (int)$purchasedTicket->getLineItem()->price === 100));
    $check(Events::$plugin->getPurchasedTickets()->cancelPurchasedTicket($purchased($staffCancelled)), 'The fixture ticket must cancel.');
    $refund($staffCancelled, 100);
    $check($active($staffCancelled[0]) === [200], 'Refunding a purged ticket staff already cancelled must not cancel the other one.');
    $check($app->elements->deleteElement($purchased($trashed)), 'The fixture ticket must delete.');
    $refund($trashed, 100);
    $check($active($trashed[0]) === [200], 'Refunding a purged ticket staff already deleted must not cancel the other one.');

    // A custom line item, such as a booking fee, isn't a ticket line.
    $refund($withFee, 25);
    $check($active($withFee[0]) === [100], 'Refunding a booking fee must not cancel a purged ticket.');
    $refund($withFee, 100);
    $check($active($withFee[0]) === [], 'Refunding the rest must cancel the purged ticket.');

    // A purchased ticket has no line item once its line is removed from the order, or it's moved to an order without a line
    // for it. A full refund still cancels it.
    $count = static fn(Order $order): int => (int)PurchasedTicket::find()->orderId($order->id)->lineItemId(':empty:')->reservationStatus(PurchasedTicket::RESERVATION_STATUS_ACTIVE)->status(null)->count();
    [$ticket] = $tickets([100]);
    $removed = $paidOrder($ticket, 25);
    $order = $reload($removed[0]);
    $order->setLineItems(array_values(array_filter($order->getLineItems(), static fn($line) => !$line->purchasableId)));
    $save($order);
    $check($count($order) === 1, 'The fixture ticket must have no line item.');
    $check($attachments($order) === 1, 'An email must have the PDF for a ticket without a line item.');
    $refund($removed, 125);
    $check($count($order) === 0, 'A full refund must cancel a ticket whose line item was removed.');

    $feeOnly = $paidOrder(25);
    $check($attachments($feeOnly[0]) === 0, 'An email for an order without tickets must have no PDF.');
    $purchasedTicket = PurchasedTicket::find()->orderId($paidOrder($ticket)[0]->id)->one();
    $purchasedTicket->orderId = $feeOnly[0]->id;
    $purchasedTicket->setOrder($feeOnly[0]);
    $purchasedTicket->lineItemId = null;
    $purchasedTicket->setLineItem(null);
    $save($purchasedTicket);
    $check($count($feeOnly[0]) === 1, 'The fixture ticket must be on the other order.');
    $refund($feeOnly, 25);
    $check($count($feeOnly[0]) === 0, 'A full refund must cancel a ticket that was moved to an order without a line for it.');

    // A purchased ticket moved to another session, before its first session was deleted.
    foreach ([false, true] as $delete) {
        [$first, $second] = $tickets([100], 2);
        $order = $paidOrder($first);
        $purchasedTicket = PurchasedTicket::find()->orderId($order[0]->id)->one();
        $purchasedTicket->ticketId = $second->id;
        $purchasedTicket->sessionId = $second->sessionId;
        $purchasedTicket->setTicket($second);
        $purchasedTicket->setSession($second->getSession());
        $save($purchasedTicket);
        if ($delete) {
            $event = $first->getEvent();
            $check($app->elements->deleteElement($first->getSession()), 'The fixture session must delete.');
            $event->updateTickets();
            $check(!Ticket::find()->id($first->id)->status(null)->exists(), 'The deleted session’s ticket must be gone.');
        }
        $label = $delete ? 'deleted' : 'kept';
        $check($attachments($order[0]) === 1, "An email for a moved ticket must have its PDF (first session $label).");
        $refund($order, 100);
        $check($active($order[0]) === [], "A full refund must cancel a ticket that was moved to another session (first session $label).");
    }
} finally {
    [$settings->cancelPurchasedTicketsOnRefund, $settings->attachPdfToEmails] = $originalSettings;
    $transaction->rollBack();
}
echo "Passed $checks deleted ticket order checks on PHP " . PHP_VERSION . ".\n";
