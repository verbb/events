<?php

use craft\commerce\Plugin as Commerce;
use craft\db\Query;
use fostercommerce\klaviyoconnect\Plugin as Klaviyo;
use fostercommerce\klaviyoconnect\queue\jobs\SendToKlaviyo;
use fostercommerce\klaviyoconnect\services\Track;
use verbb\events\elements\Ticket;
use yii\base\Event as YiiEvent;
use yii\queue\PushEvent;
use yii\queue\Queue;

// Klaviyo Connect builds line item properties for order events, and Events adds the event's details for tickets. The
// Events values must be layered on top, not replace what Klaviyo built. Runs Klaviyo Connect's real order tracking with
// an in-memory placeholder API key and cancels every Klaviyo queue push, so nothing is queued or sent. Needs Klaviyo
// Connect installed.

$appPath = getenv('VERBB_TEST_APP');
$database = getenv('VERBB_TEST_DISPOSABLE_DATABASE');

if (!$appPath || !$database) {
    throw new RuntimeException('Set VERBB_TEST_APP and VERBB_TEST_DISPOSABLE_DATABASE to a disposable, populated Craft installation.');
}

require $appPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

$checks = 0;
$check = static function(bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'An explicitly named disposable database is required.');
$check($app->plugins->isPluginEnabled('klaviyoconnect'), 'Klaviyo Connect must be installed and enabled.');

// A completed order with a ticket line item.
$orderId = (new Query())
    ->select(['o.id'])
    ->from(['o' => '{{%commerce_orders}}'])
    ->innerJoin(['li' => '{{%commerce_lineitems}}'], '[[li.orderId]] = [[o.id]]')
    ->innerJoin(['t' => '{{%events_tickets}}'], '[[t.id]] = [[li.purchasableId]]')
    ->where(['o.isCompleted' => true])
    ->scalar();
$check((bool)$orderId, 'A completed order with a ticket is required.');
$order = Commerce::getInstance()->getOrders()->getOrderById((int)$orderId);

// Never a real key, and never saved. It only lets Klaviyo Connect build the events up to the queue push.
$settings = Klaviyo::getInstance()->getSettings();
$settings->klaviyoApiKey = 'regression-placeholder-not-a-key';

$built = [];
$final = [];
$jobs = [];
// Prepended, so it sees what Klaviyo built before Events' handler. Appended, so it sees the result.
YiiEvent::on(Track::class, Track::ADD_LINE_ITEM_CUSTOM_PROPERTIES, static function($event) use (&$built): void {
    $built[$event->lineItem->id] = $event->properties;
}, null, false);
YiiEvent::on(Track::class, Track::ADD_LINE_ITEM_CUSTOM_PROPERTIES, static function($event) use (&$final): void {
    $final[$event->lineItem->id] = $event->properties;
});
$app->getQueue()->on(Queue::EVENT_BEFORE_PUSH, static function(PushEvent $event) use (&$jobs): void {
    if ($event->job instanceof SendToKlaviyo) {
        $jobs[] = $event->job->event['attributes'] ?? [];
        $event->handled = true;
    }
});
$queueRows = (new Query())->from('{{%queue}}')->count();

Klaviyo::getInstance()->track->trackOrder('Placed Order', $order);

$check((new Query())->from('{{%queue}}')->count() === $queueRows, 'Nothing was queued.');
$ticketLines = array_filter($order->getLineItems(), static fn($lineItem) => $lineItem->getPurchasable() instanceof Ticket);
$check($ticketLines !== [] && $jobs !== [], 'Klaviyo Connect built events for the ticket order.');

foreach ($ticketLines as $lineItem) {
    $before = $built[$lineItem->id] ?? null;
    $after = $final[$lineItem->id] ?? null;
    $ticket = $lineItem->getPurchasable();
    $check(is_array($before) && is_array($after), "Line item {$lineItem->id} went through the line item properties event.");
    $missing = array_diff(array_keys($before), array_keys($after));
    $check($missing === [], "Line item {$lineItem->id} keeps Klaviyo's properties, missing: " . json_encode(array_values($missing)));
    $check(($after['LineItemID'] ?? null) === $lineItem->id, "Line item {$lineItem->id} keeps its LineItemID.");
    $check(($after['ProductName'] ?? null) === $ticket->getEvent()->title, "Line item {$lineItem->id} is named after its event.");
    $check(($after['Slug'] ?? null) === $ticket->getEvent()->slug && array_key_exists('ProductURL', $after), "Line item {$lineItem->id} carries the event's slug and URL.");
}

// Klaviyo keys "Ordered Product" events by line item ID when it has one.
$orderedProduct = array_values(array_filter($jobs, static fn($job) => ($job['metric']['data']['attributes']['name'] ?? null) === 'Ordered Product'));
$check($orderedProduct !== [], 'An Ordered Product event was built.');
$ids = array_map(static fn($job) => $job['unique_id'] ?? null, $orderedProduct);
$expected = array_map(static fn($lineItem) => $order->number . '_' . $lineItem->id, array_values($ticketLines));
$check(array_intersect($expected, $ids) === $expected, 'Ordered Product events use the line item ID: ' . json_encode($ids));

echo "Passed $checks Klaviyo Connect line item checks on PHP " . PHP_VERSION . ".\n";
