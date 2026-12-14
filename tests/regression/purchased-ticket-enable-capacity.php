<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\elements\User;
use craft\errors\InvalidElementException;
use craft\helpers\StringHelper;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// Disabled purchased tickets don't hold a seat, but enabling one again, or duplicating an
// enabled active one, needs a remaining seat, as restoring a cancelled one does.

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
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'The connected database must match the explicitly named disposable database.');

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
$buy = static function(Ticket $ticket) use ($siteId, $save): PurchasedTicket {
    $order = new Order(['number' => StringHelper::randomString(32), 'orderSiteId' => $siteId, 'storeId' => Commerce::getInstance()->getStores()->getCurrentStore()->id, 'email' => 'enable-' . StringHelper::randomString(8) . '@example.test']);
    $save($order);
    $order->addLineItem(Commerce::getInstance()->getLineItems()->create($order, ['purchasableId' => $ticket->id, 'qty' => 1, 'options' => []]));
    $save($order);

    if (!$order->markAsComplete()) {
        throw new RuntimeException('Order didn’t complete.');
    }

    return PurchasedTicket::find()->orderId($order->id)->status(null)->one();
};
$enable = static function(int $id) use ($app, $load): PurchasedTicket {
    $purchasedTicket = $load($id);
    $purchasedTicket->enabled = true;
    $app->getElements()->saveElement($purchasedTicket);

    return $purchasedTicket;
};
$duplicate = static function(int $id) use ($app, $load): ?Throwable {
    try {
        $app->getElements()->duplicateElement($load($id));
    } catch (InvalidElementException $e) {
        return $e;
    }

    return null;
};

$transaction = $app->db->beginTransaction();

try {
    $app->getUser()->setIdentity(User::find()->admin()->one());

    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Enable purchased ticket capacity']);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+91 days 10:00'), 'endDate' => new DateTime('+91 days 12:00')]));
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Solo', 'price' => 0, 'capacity' => 1]);
    $save($ticketType);
    $event->updateTickets();
    $ticketId = Ticket::find()->eventId($event->id)->status(null)->one()->id;

    // Sold out, then disabled: the seat is free again (unchanged under this option) and sold to order B.
    $first = $buy($ticket($ticketId));
    $first->enabled = false;
    $save($first);
    $check($ticket($ticketId)->getStock() === 1, 'A disabled purchased ticket doesn’t hold its seat.');
    $second = $buy($ticket($ticketId));
    $check($second !== null && $ticket($ticketId)->getStock() === 0, 'The free seat is sold again.');

    // Enabling the first one again is refused while there's no seat.
    $refused = $enable($first->id);
    $check($refused->hasErrors('enabled'), 'Enabling a disabled purchased ticket without a free seat fails: ' . json_encode($refused->getErrors()));
    $check(!$load($first->id)->enabled && $service->getPurchasedSeatsCountForEvent($event->id) === 1, 'It stays disabled and only one seat is taken.');

    // Duplicating the enabled active one is refused too.
    $error = $duplicate($second->id);
    $check($error !== null && $error->element->hasErrors('ticketId'), 'Duplicating an enabled purchased ticket without a free seat fails.');
    $check((int)PurchasedTicket::find()->eventId($event->id)->status(null)->count() === 2, 'No duplicate is saved.');

    // A duplicate of the disabled one is disabled, so it doesn't take a seat and needs no check.
    $check($duplicate($first->id) === null && (int)PurchasedTicket::find()->eventId($event->id)->status(null)->count() === 3, 'A disabled purchased ticket duplicates without a free seat.');

    // With a seat free, enabling works.
    $ticketType->capacity = 2;
    $save($ticketType);
    $enabled = $enable($first->id);
    $check(!$enabled->hasErrors() && $load($first->id)->enabled && $service->getPurchasedSeatsCountForEvent($event->id) === 2, 'Enabling works when a seat is free.');

    // Saving an enabled purchased ticket, or disabling one, needs no seat.
    $ticketType->capacity = 1;
    $save($ticketType);
    $resave = $load($second->id);
    $check($app->getElements()->saveElement($resave), 'Saving an enabled purchased ticket needs no free seat, even when oversold.');
    $resave->enabled = false;
    $check($app->getElements()->saveElement($resave), 'Disabling one needs no free seat.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks purchased ticket enable capacity checks on PHP " . PHP_VERSION . ".\n";
