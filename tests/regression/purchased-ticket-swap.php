<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\commerce\gateways\Dummy;
use craft\commerce\models\LineItem;
use craft\commerce\records\Transaction as TransactionRecord;
use craft\elements\User;
use craft\helpers\StringHelper;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// Swapping a purchased ticket for another ticket on the same order, on its edit page. It must end up on the new ticket's
// line item, which downloads and refunds go by. Needs a disposable application with an event type and an enabled Dummy
// gateway. Fixtures roll back.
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
$_SERVER['REQUEST_URI'] = '/' . (getenv('VERBB_TEST_CP_TRIGGER') ?: 'admin') . '/actions/events/purchased-tickets/save';
$_SERVER['HTTP_ACCEPT'] = 'application/json';
require $appPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';
if ($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() !== $database) {
    throw new RuntimeException('An explicitly named disposable database is required.');
}
$app->user->setIdentity(User::find()->admin()->one());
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


// The plugin picks its console controllers when PHP runs from the command line, so point it at the web ones.
Events::$plugin->controllerNamespace = 'verbb\\events\\controllers';

// A $50 adult ticket and a $40 concession for one session.
$tickets = static function() use ($save, $type, $siteId): array {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Ticket swap regression', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+6 months'), 'endDate' => new DateTime('+6 months +2 hours')]));
    foreach (['Adult' => 50, 'Concession' => 40] as $title => $price) {
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => $title, 'price' => $price, 'capacity' => 10]));
    }
    $event->updateTickets();
    return Ticket::find()->eventId($event->id)->siteId($siteId)->orderBy(['id' => SORT_ASC])->all();
};
$addLine = static function(Order $order, Ticket $ticket, int $qty, array $options = []) use ($commerce): void {
    $order->addLineItem($commerce->getLineItems()->create($order, ['purchasableId' => $ticket->id, 'qty' => $qty, 'options' => $options]));
};
// A completed order paid in full, for a list of tickets and quantities.
$buy = static function(array ...$lines) use ($save, $siteId, $commerce, $gateway, $addLine): Order {
    $order = new Order(['number' => StringHelper::randomString(32), 'orderSiteId' => $siteId, 'storeId' => $commerce->getStores()->getCurrentStore()->id, 'email' => 'swap-' . StringHelper::randomString(10) . '@example.test', 'gatewayId' => $gateway->id]);
    $save($order);
    foreach ($lines as [$ticket, $qty]) {
        $addLine($order, $ticket, $qty);
    }
    $save($order);
    $payment = $commerce->getTransactions()->createTransaction($order, null, TransactionRecord::TYPE_PURCHASE);
    $payment->status = TransactionRecord::STATUS_SUCCESS;
    $payment->reference = StringHelper::randomString(12);
    if (!$order->markAsComplete() || !$commerce->getTransactions()->saveTransaction($payment)) {
        throw new RuntimeException('Fixture order did not complete.');
    }
    return $order;
};
$reload = static fn(Order $order): Order => Order::find()->id($order->id)->status(null)->one();
// Edits a completed order's lines, as Commerce's order editor does. Changes the quantity of a ticket's line, or removes it
// at 0, then adds lines.
$edit = static function(Order $order, array $quantities, array ...$add) use ($save, $reload, $addLine): void {
    $order = $reload($order);
    $lines = [];
    foreach ($order->getLineItems() as $line) {
        $line->qty = $quantities[$line->purchasableId] ?? $line->qty;
        if ($line->qty) {
            $lines[] = $line;
        }
    }
    $order->setLineItems($lines);
    foreach ($add as [$ticket, $qty, $options]) {
        $addLine($order, $ticket, $qty, $options);
    }
    $save($order);
};
$load = static fn(int $id): PurchasedTicket => PurchasedTicket::find()->id($id)->status(null)->one();
$purchased = static fn(Order $order): array => PurchasedTicket::find()->orderId($order->id)->status(null)->orderBy(['id' => SORT_ASC])->all();
$swap = static function(PurchasedTicket $purchasedTicket, Ticket $ticket) use ($app, $load, $check): void {
    $app->controller = null;
    $app->request->setQueryParams([]);
    $app->request->setBodyParams([$app->request->csrfParam => $app->request->getCsrfToken(), 'id' => $purchasedTicket->id, 'enabled' => '1', 'ticketId' => [$ticket->id], 'orderId' => [$purchasedTicket->orderId]]);
    $app->runAction('events/purchased-tickets/save');
    $check($load($purchasedTicket->id)->ticketId === $ticket->id, 'The fixture ticket must be swapped.');
};
// How many purchased tickets each of the order's lines has, as a list of [ticket ID, quantity, purchased tickets].
$lines = static function(Order $order) use ($reload): array {
    $lines = $reload($order)->getLineItems();
    usort($lines, static fn(LineItem $a, LineItem $b) => [$a->purchasableId, $a->id] <=> [$b->purchasableId, $b->id]);
    return array_map(static fn(LineItem $line): array => [$line->purchasableId, $line->qty, (int)PurchasedTicket::find()->orderId($order->id)->lineItemId($line->id)->status(null)->count()], $lines);
};
$refund = static function(Order $order, float $amount) use ($commerce, $reload, $check): void {
    $order = $reload($order);
    $payment = current(array_filter($order->getTransactions(), static fn($transaction) => $transaction->type === TransactionRecord::TYPE_PURCHASE));
    $check($commerce->getPayments()->refundTransaction($payment, $amount, 'ok')->status === TransactionRecord::STATUS_SUCCESS, 'The Dummy gateway must accept the refund.');
};
$active = static fn(Order $order): int => (int)PurchasedTicket::find()->orderId($order->id)->reservationStatus(PurchasedTicket::RESERVATION_STATUS_ACTIVE)->status(null)->count();

$transaction = $app->db->beginTransaction();
try {
    // Both tickets swapped, after the order's adult line was replaced.
    [$adult, $concession] = $tickets();
    $order = $buy([$adult, 2]);
    $edit($order, [$adult->id => 0], [$concession, 2, []]);
    foreach ($purchased($order) as $purchasedTicket) {
        $swap($purchasedTicket, $concession);
    }
    $check($lines($order) === [[$concession->id, 2, 2]], 'Both swapped tickets must be on the new ticket’s line item: ' . json_encode($lines($order)));
    $refund($order, 40);
    $check($active($order) === 1, 'Refunding one swapped ticket must cancel one ticket.');
    $check(Ticket::find()->id($concession->id)->one()->getStock() === 9, 'Refunding one swapped ticket must release its seat.');

    // The price difference is worth half a ticket, which rounds up to one. Both swapped tickets are still paid for.
    $order = $buy([$adult, 2]);
    $edit($order, [$adult->id => 0], [$concession, 2, []]);
    foreach ($purchased($order) as $purchasedTicket) {
        $swap($purchasedTicket, $concession);
    }
    $refund($order, 20);
    $check($active($order) === 2, 'Refunding the price difference must not cancel a swapped ticket.');
    $refund($order, 40);
    $check($active($order) === 1, 'Refunding one ticket after the difference must cancel one swapped ticket.');

    // One of two tickets swapped.
    $order = $buy([$adult, 2]);
    $edit($order, [$adult->id => 1], [$concession, 1, []]);
    [$swapped, $kept] = $purchased($order);
    $swap($swapped, $concession);
    $check($lines($order) === [[$adult->id, 1, 1], [$concession->id, 1, 1]], 'Each ticket must be on its own line item: ' . json_encode($lines($order)));
    $swap($load($swapped->id), $concession);
    $swap($kept, $adult);
    $check($lines($order) === [[$adult->id, 1, 1], [$concession->id, 1, 1]], 'Saving them again must not move either one.');

    // A small price difference is refunded.
    $order = $buy([$adult, 1]);
    $edit($order, [$adult->id => 0], [$concession, 1, []]);
    $swap($purchased($order)[0], $concession);
    $refund($order, 10);
    $check($active($order) === 1, 'Refunding the difference must not cancel the swapped ticket.');

    // Two lines for the same ticket, such as for different attendees.
    $order = $buy([$adult, 2]);
    $edit($order, [$adult->id => 0], [$concession, 1, ['attendee' => 'Sam']], [$concession, 1, ['attendee' => 'Alex']]);
    foreach ($purchased($order) as $purchasedTicket) {
        $swap($purchasedTicket, $concession);
    }
    $check($lines($order) === [[$concession->id, 1, 1], [$concession->id, 1, 1]], 'Each line item for the new ticket must get its own purchased ticket: ' . json_encode($lines($order)));

    // The order wasn't edited, so the ticket is still paid for by the line it was bought on.
    $order = $buy([$adult, 1]);
    $swap($purchased($order)[0], $concession);
    $check($lines($order) === [[$adult->id, 1, 1]], 'A swapped ticket must stay on its line item when the order has none for the new ticket: ' . json_encode($lines($order)));

    // Once staff edit the order, saving the ticket again puts it on the new line.
    $edit($order, [$adult->id => 0], [$concession, 1, []]);
    $swap($purchased($order)[0], $concession);
    $check($lines($order) === [[$concession->id, 1, 1]], 'Saving a ticket swapped before the order was edited must put it on the new ticket’s line item: ' . json_encode($lines($order)));

    $order = $buy([$adult, 1], [$concession, 1]);
    $check($lines($order) === [[$adult->id, 1, 1], [$concession->id, 1, 1]], 'The fixture order must have one ticket on each line item.');
    [$swapped] = array_values(array_filter($purchased($order), static fn(PurchasedTicket $purchasedTicket) => $purchasedTicket->ticketId === $adult->id));
    $swap($swapped, $concession);
    $check($lines($order) === [[$adult->id, 1, 1], [$concession->id, 1, 1]], 'A swapped ticket must stay on its line item when the new ticket’s line item has no room for it: ' . json_encode($lines($order)));

    // Its own line was removed, so the new ticket's line is the only one left for it.
    $edit($order, [$adult->id => 0]);
    $swap($load($swapped->id), $concession);
    $check($lines($order) === [[$concession->id, 1, 2]], 'A swapped ticket without a line item must use the new ticket’s, even if that’s full: ' . json_encode($lines($order)));

    // A deleted order can be restored, so saving one of its tickets keeps the line item.
    $order = $buy([$adult, 1]);
    $purchasedTicket = $purchased($order)[0];
    $check($app->elements->deleteElement($reload($order)), 'The fixture order must delete.');
    $app->request->setBodyParams([$app->request->csrfParam => $app->request->getCsrfToken(), 'id' => $purchasedTicket->id, 'enabled' => '1', 'ticketId' => [$adult->id], 'orderId' => '']);
    $app->controller = null;
    $app->runAction('events/purchased-tickets/save');
    $check($load($purchasedTicket->id)->lineItemId === $purchasedTicket->lineItemId, 'Saving a deleted order’s ticket must keep its line item.');
} finally {
    $settings->cancelPurchasedTicketsOnRefund = $originalSetting;
    $transaction->rollBack();
}
echo "Passed $checks ticket swap checks on PHP " . PHP_VERSION . ".\n";
