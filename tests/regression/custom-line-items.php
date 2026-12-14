<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\commerce\enums\LineItemType;
use craft\commerce\events\MailEvent;
use craft\commerce\events\RefundTransactionEvent;
use craft\commerce\models\Email;
use craft\commerce\models\LineItem;
use craft\commerce\models\Transaction;
use craft\commerce\records\Transaction as TransactionRecord;
use craft\helpers\StringHelper;
use craft\mail\Message;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\integrations\klaviyoconnect\KlaviyoConnect;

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
$attempt = static function(callable $callback): ?Throwable {
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
};
$describe = static fn(?Throwable $e): string => $e ? $e::class . ': ' . $e->getMessage() : 'no error';

// The KlaviyoConnect plugin isn't installed here, so stand in for its event class. Klaviyo Connect fills `properties`
// before it triggers the event, so both line items start with an empty array.
$klaviyoEventClass = 'fostercommerce\klaviyoconnect\events\AddLineItemCustomPropertiesEvent';

if (!class_exists($klaviyoEventClass)) {
    eval('namespace fostercommerce\klaviyoconnect\events; class AddLineItemCustomPropertiesEvent extends \yii\base\Event { public $event; public $order; public $lineItem; public $properties; }');
}

$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0];
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$commerce = Commerce::getInstance();

// An order whose custom line item (a booking fee) was added before its ticket line item, so it's read first.
$order = static function(bool $withTicket, ?Ticket $ticket = null) use ($commerce, $siteId, $save): Order {
    $order = new Order(['number' => StringHelper::randomString(32), 'orderSiteId' => $siteId, 'storeId' => $commerce->getStores()->getCurrentStore()->id, 'email' => 'custom-lines-' . StringHelper::randomString(10) . '@example.test']);
    $save($order);
    $fee = $commerce->getLineItems()->create($order, [
        'description' => 'Booking fee', 'sku' => 'BOOKING-FEE', 'price' => 5, 'qty' => 1,
        'taxCategoryId' => $commerce->getTaxCategories()->getDefaultTaxCategory()->id,
        'shippingCategoryId' => $commerce->getShippingCategories()->getDefaultShippingCategory($order->storeId)->id,
    ], LineItemType::Custom);
    $order->addLineItem($fee);
    $save($order);

    if ($withTicket) {
        $line = $commerce->getLineItems()->create($order, ['purchasableId' => $ticket->id, 'qty' => 2]);
        $order->addLineItem($line);
        $save($order);
    }

    $order->markAsComplete();

    return $commerce->getOrders()->getOrderById($order->id);
};
$refund = static function(Order $order, float $amount): void {
    $transaction = new Transaction(['orderId' => $order->id, 'paymentAmount' => $order->getTotal(), 'amount' => $order->getTotal()]);
    $transaction->setOrder($order);
    Events::$plugin->getPurchasedTickets()->onAfterRefundTransaction(new RefundTransactionEvent([
        'transaction' => $transaction,
        // A successful refund, as Commerce passes after the gateway accepts it.
        'refundTransaction' => new Transaction(['orderId' => $order->id, 'status' => TransactionRecord::STATUS_SUCCESS, 'amount' => $amount, 'paymentAmount' => $amount]),
        'amount' => $amount,
    ]));
};
$activeTickets = static fn(Order $order): int => (int)PurchasedTicket::find()->orderId($order->id)->reservationStatus(PurchasedTicket::RESERVATION_STATUS_ACTIVE)->status(null)->count();

$dbTransaction = $app->db->beginTransaction();

try {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Custom line item regression', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+6 months'), 'endDate' => new DateTime('+6 months +2 hours')]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Standard', 'price' => 10]));
    $event->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->siteId($siteId)->one();
    $check($ticket !== null, 'The fixture ticket exists.');

    $mixed = $order(true, $ticket);
    // Commerce reads an order's line items in ID order, so the earlier custom line item comes first. Set that order
    // explicitly, so the checks don't depend on the database.
    $lines = $mixed->getLineItems();
    usort($lines, static fn(LineItem $a, LineItem $b) => $a->id <=> $b->id);
    $mixed->setLineItems($lines);
    $check(count($lines) === 2 && $lines[0]->type === LineItemType::Custom, 'The order’s custom line item is read before its ticket line item.');
    $check($activeTickets($mixed) === 2, 'Completing the order creates its purchased tickets.');

    // Ticket PDFs are attached to emails for orders with a custom line item.
    $email = new Email(['name' => 'Custom line item regression', 'uid' => StringHelper::UUID()]);
    $settings = Events::$plugin->getSettings();
    $settings->attachPdfToEmails = [$email->uid => true];
    $message = new Message();
    $error = $attempt(fn() => Events::$plugin->getTickets()->onBeforeSendEmail(new MailEvent(['craftEmail' => $message, 'commerceEmail' => $email, 'order' => $mixed])));
    $check($error === null, 'Preparing an email for an order with a custom line item doesn’t fail (got ' . $describe($error) . ').');
    $check(count($message->getSymfonyEmail()->getAttachments()) === 1, 'The ticket PDF is attached for an order with a custom line item before its tickets.');

    // KlaviyoConnect line item properties.
    $klaviyo = new KlaviyoConnect();
    $customLine = $lines[0];
    $ticketLine = $lines[1];
    $klaviyoEvent = new $klaviyoEventClass(['event' => 'Placed Order', 'order' => $mixed, 'lineItem' => $customLine, 'properties' => []]);
    $error = $attempt(fn() => $klaviyo->addLineItemCustomProperties($klaviyoEvent));
    $check($error === null && $klaviyoEvent->properties === [], 'KlaviyoConnect leaves a custom line item’s properties alone (got ' . $describe($error) . ').');
    $klaviyoEvent = new $klaviyoEventClass(['event' => 'Placed Order', 'order' => $mixed, 'lineItem' => $ticketLine, 'properties' => []]);
    $klaviyo->addLineItemCustomProperties($klaviyoEvent);
    $check(($klaviyoEvent->properties['ProductName'] ?? null) === $event->title && ($klaviyoEvent->properties['SKU'] ?? null) === $ticket->sku, 'KlaviyoConnect still describes a ticket line item.');

    // Refunds cancel the tickets of an order with a custom line item.
    $error = $attempt(fn() => $refund($mixed, 20));
    $check($error === null, 'Refunding an order with a custom line item doesn’t fail (got ' . $describe($error) . ').');
    $check($activeTickets($mixed) === 0, 'Refunding the tickets of an order with a custom line item cancels them.');

    // An order with only a custom line item.
    $feeOnly = $order(false);
    $error = $attempt(fn() => $refund($feeOnly, 5));
    $check($error === null, 'Refunding an order with only a custom line item doesn’t fail (got ' . $describe($error) . ').');
    $message = new Message();
    $error = $attempt(fn() => Events::$plugin->getTickets()->onBeforeSendEmail(new MailEvent(['craftEmail' => $message, 'commerceEmail' => $email, 'order' => $feeOnly])));
    $check($error === null && count($message->getSymfonyEmail()->getAttachments()) === 0, 'An order with only a custom line item gets no ticket PDF.');

    echo "Passed $checks custom line item checks on PHP " . PHP_VERSION . ".\n";
} finally {
    if ($dbTransaction->isActive) {
        $dbTransaction->rollBack();
    }
}
