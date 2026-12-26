<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\commerce\elements\Variant;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\helpers\Html;
use craft\helpers\StringHelper;
use craft\web\TemplateResponseFormatter;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// Commerce's order edit page warns that changing a completed order's ticket line items doesn't add or cancel purchased
// tickets. Orders without tickets, and carts, show no warning.

$appPath = getenv('VERBB_TEST_APP');
$database = getenv('VERBB_TEST_DISPOSABLE_DATABASE');

if (!$appPath || !$database) {
    throw new RuntimeException('Set VERBB_TEST_APP and VERBB_TEST_DISPOSABLE_DATABASE to a disposable, populated Craft installation.');
}

// A control panel request, as Events registers the notice for those only
$_SERVER['SCRIPT_FILENAME'] = $appPath . '/web/index.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_PORT'] = 80;
$_SERVER['REQUEST_URI'] = '/' . (getenv('VERBB_TEST_CP_TRIGGER') ?: 'admin') . '/commerce/orders';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_ACCEPT'] = 'text/html';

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
$check($app->getRequest()->getIsCpRequest(), 'The script runs as a control panel request.');

$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0];
$siteId = $app->getSites()->getPrimarySite()->id;
$cart = static function(array $purchasableIds) use ($siteId, $save): Order {
    $order = new Order(['number' => StringHelper::randomString(32), 'orderSiteId' => $siteId, 'storeId' => Commerce::getInstance()->getStores()->getCurrentStore()->id, 'email' => 'order-notice-' . StringHelper::randomString(8) . '@example.test']);
    $save($order);

    foreach ($purchasableIds as $purchasableId) {
        $order->addLineItem(Commerce::getInstance()->getLineItems()->create($order, ['purchasableId' => $purchasableId, 'qty' => 1, 'options' => []]));
    }

    $save($order);

    return $order;
};
$complete = static function(Order $order): Order {
    if (!$order->markAsComplete()) {
        throw new RuntimeException('Order didn’t complete.');
    }

    return $order;
};
// Commerce's order edit page, rendered as the control panel renders it. Commerce picks its console controllers when PHP
// runs from the command line, so point it at the web ones.
Commerce::getInstance()->controllerNamespace = 'craft\\commerce\\controllers';
$page = static function(Order $order) use ($app): string {
    $app->controller = null;
    $response = $app->runAction('commerce/orders/edit-order', ['orderId' => $order->id]);
    (new TemplateResponseFormatter())->format($response);
    $html = (string)$response->content;

    // It's the application's own response, so don't leave the page in it
    $response->clear();

    if (!str_contains($html, 'id="order-details-app"')) {
        throw new RuntimeException("Commerce's order edit page didn't render for order $order->id.");
    }

    return $html;
};
$notice = 'won’t add or cancel purchased tickets';

$transaction = $app->db->beginTransaction();

try {
    $app->getUser()->setIdentity(User::find()->admin()->one());

    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Order edit notice']);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+91 days 10:00'), 'endDate' => new DateTime('+91 days 12:00')]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 0, 'capacity' => 20]));
    $event->updateTickets();
    $ticketId = Ticket::find()->eventId($event->id)->status(null)->one()->id;

    // A completed order with a ticket line item
    $order = $complete($cart([$ticketId]));
    $html = $page($order);
    $check(str_contains($html, $notice), 'A completed order with tickets warns about changing its ticket line items.');
    $check(strpos($html, $notice) > strpos($html, 'id="order-meta-app"'), 'The warning is in the sidebar, after the order’s details.');

    // It links to the order's purchased tickets, found by searching for its reference
    preg_match('/<a href="([^"]+)">Purchased Tickets<\/a>/', $html, $match);
    $link = parse_url(Html::decode($match[1] ?? ''));
    parse_str($link['query'] ?? '', $query);
    $check(str_ends_with($link['path'] ?? '', '/events/purchased-tickets') && ($query['search'] ?? null) === (string)$order, 'The warning links to the order’s purchased tickets: ' . json_encode($match[1] ?? null));
    $check(($query['source'] ?? null) === '*', 'The warning searches all purchased tickets, not the source that was open last: ' . json_encode($match[1] ?? null));
    // MySQL's full-text index only sees committed rows, so check the keywords Craft's search matches instead
    $keywords = (new Query())->select(['keywords'])->from(Table::SEARCHINDEX)->where(['elementId' => PurchasedTicket::find()->orderId($order->id)->status(null)->ids(), 'attribute' => 'order'])->column();
    $check($keywords !== [] && !array_filter($keywords, static fn($words) => trim($words) !== mb_strtolower((string)$order)), 'Purchased tickets are found by their order’s reference: ' . json_encode($keywords));

    // Staff who can't view purchased tickets get the warning without the link
    $staff = new User(['username' => 'order-notice-' . StringHelper::randomString(8), 'email' => 'order-notice-' . StringHelper::randomString(8) . '@example.test']);
    $save($staff);
    $app->getUser()->setIdentity($staff);
    $context = ['order' => $order];
    $plain = $app->getView()->invokeHook('cp.commerce.order.edit.details', $context);
    $check(str_contains($plain, 'Manage its attendees in Purchased Tickets.') && !str_contains($plain, '<a '), 'Without permission, the warning names Purchased Tickets without linking to it: ' . $plain);
    $app->getUser()->setIdentity(User::find()->admin()->one());

    // Its ticket line item removed, its purchased ticket still shows the warning
    $check(PurchasedTicket::find()->orderId($order->id)->status(null)->exists(), 'The order has a purchased ticket.');
    $order->setLineItems([]);
    $save($order);
    $check(str_contains($page(Order::find()->id($order->id)->one()), $notice), 'A completed order whose ticket line item was removed still warns.');

    // A cart with a ticket, and a completed order without tickets, don't
    $check(!str_contains($page($cart([$ticketId])), $notice), 'A cart shows no warning.');

    // A product variant if the site has one, otherwise an order with no line items
    $variantId = Variant::find()->status(null)->ids()[0] ?? null;
    $check(!str_contains($page($complete($cart($variantId ? [(int)$variantId] : []))), $notice), 'A completed order without tickets shows no warning.');
} catch (Throwable $e) {
    // Craft's web error handler would render the failure as a control panel page, so report it plainly
    $transaction->rollBack();
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");

    exit(1);
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks order edit notice checks on PHP " . PHP_VERSION . ".\n";
