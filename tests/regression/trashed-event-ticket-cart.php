<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\helpers\StringHelper;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\events\CustomizeEventSnapshotDataEvent;
use verbb\events\events\CustomizeEventSnapshotFieldsEvent;
use yii\base\Event as YiiEvent;

// Tickets stay in place when their event is trashed, so a stale page can still add one to a cart.
// Commerce builds the line item snapshot before it checks availability, so the snapshot must cope with a missing event.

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
$_SERVER['HTTP_ACCEPT'] = 'application/json';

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
$app->user->setIdentity(null);
$app->projectConfig->writeYamlAutomatically = false;
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$newOrder = static fn() => new Order([
    'number' => StringHelper::UUID(), 'orderSiteId' => $siteId,
    'storeId' => Commerce::getInstance()->getStores()->getCurrentStore()->id,
]);

// Record what the documented snapshot listeners receive.
$received = [];
YiiEvent::on(Ticket::class, Ticket::EVENT_BEFORE_CAPTURE_EVENT_SNAPSHOT, function(CustomizeEventSnapshotFieldsEvent $event) use (&$received) {
    $received['fields'] = $event->event;
});
YiiEvent::on(Ticket::class, Ticket::EVENT_AFTER_CAPTURE_EVENT_SNAPSHOT, function(CustomizeEventSnapshotDataEvent $event) use (&$received) {
    $received['data'] = $event->event;
});

$transaction = $app->db->beginTransaction();

try {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Trashed event cart regression', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+40 days 10:00'), 'endDate' => new DateTime('+40 days 12:00')]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 10, 'capacity' => 5]));
    $event->updateTickets();
    $ticketId = Ticket::find()->eventId($event->id)->status(null)->ids()[0] ?? null;
    $check($ticketId !== null, 'The fixture event generates a ticket.');

    // A live ticket's snapshot still carries its event, and listeners receive the event element.
    $ticket = Ticket::find()->id($ticketId)->status(null)->one();
    $received = [];
    $snapshot = $ticket->getSnapshot();
    $check(($snapshot['event']['id'] ?? null) == $event->id, 'A live ticket’s snapshot includes its event data.');
    $check(($received['fields'] ?? null) instanceof Event && ($received['data'] ?? null) instanceof Event, 'Snapshot listeners receive the event of a live ticket.');

    $check($app->elements->deleteElement(Event::find()->id($event->id)->status(null)->one()), 'The fixture event can be trashed.');
    $ticket = Ticket::find()->id($ticketId)->status(null)->one();
    $check($ticket !== null && $ticket->getEvent() === null, 'The ticket stays in place without an event once its event is trashed.');

    // The snapshot of a ticket whose event is gone has no event data instead of throwing.
    $received = [];
    $snapshot = $ticket->getSnapshot();
    $check(($snapshot['event'] ?? null) === [], 'The snapshot of a ticket without an event has empty event data.');
    $check(array_key_exists('fields', $received) && $received['fields'] === null, 'The before-capture listener runs with a null event.');
    $check(array_key_exists('data', $received) && $received['data'] === null, 'The after-capture listener runs with a null event.');

    // Adding it to a cart goes through Commerce's normal unavailable-purchasable handling.
    $order = $newOrder();
    $check(!$ticket->getIsAvailable(), 'A ticket of a trashed event is unavailable.');
    $check(!Commerce::getInstance()->getPurchasables()->isPurchasableAvailable($ticket, $order), 'Commerce treats a ticket of a trashed event as unavailable.');
    $lineItem = Commerce::getInstance()->getLineItems()->create($order, ['purchasableId' => $ticket->id, 'qty' => 1]);
    $check($lineItem->refresh() === false, 'Line item refresh rejects a ticket of a trashed event.');
    $order->addLineItem($lineItem);
    $order->validateLineItems();
    $check($order->getLineItems() === [], 'Cart validation removes a ticket of a trashed event.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks trashed event ticket cart checks on PHP " . PHP_VERSION . ".\n";
