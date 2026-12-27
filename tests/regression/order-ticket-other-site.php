<?php

use craft\commerce\controllers\OrdersController;
use craft\commerce\elements\Order;
use craft\commerce\events\PurchasableAvailableEvent;
use craft\commerce\Plugin as Commerce;
use craft\commerce\services\Purchasables;
use craft\elements\User;
use craft\helpers\StringHelper;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\Events;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;
use yii\base\Event as YiiEvent;

// Staff work in the control panel on the primary site, but can add tickets to orders for the other sites an event is on.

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
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'An explicitly named disposable database is required.');

$siteA = $app->sites->getPrimarySite();
$siteB = null;

foreach ($app->sites->getAllSites() as $site) {
    if (!$site->primary) {
        $siteB = $site;
        break;
    }
}

if (!$siteB) {
    echo json_encode(['skipped' => 'A second site is required.']), "\n";
    return;
}

$app->projectConfig->writeYamlAutomatically = false;
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$service = Events::$plugin->getEventTypes();
$newType = static function(array $sites) use ($service, $check): EventType {
    $handle = 'siteType' . random_int(10000, 99999);
    $eventType = new EventType(['name' => $handle, 'handle' => $handle, 'ticketTitleFormat' => '{event.title} {type.title}', 'purchasedTicketTitleFormat' => '{event.title}']);
    $eventType->setSiteSettings(array_combine(array_column($sites, 'id'), array_map(static fn($site) => new EventTypeSite(['siteId' => $site->id, 'hasUrls' => false]), $sites)));
    $check($service->saveEventType($eventType), 'The event type can be saved.');

    return $service->getEventTypeByHandle($handle);
};
$newEvent = static function(string $title, EventType $eventType, $site) use ($save): Event {
    $event = new Event(['title' => $title, 'typeId' => $eventType->id, 'siteId' => $site->id, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $site->id, 'startDate' => new DateTime('+1 month 10:00'), 'endDate' => new DateTime('+1 month 12:00')]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $site->id, 'title' => 'Adult', 'price' => 25, 'capacity' => 20]));
    Event::find()->id($event->id)->siteId($site->id)->status(null)->one()->updateTickets();

    return Event::find()->id($event->id)->siteId($site->id)->status(null)->one();
};
$ticketOf = static fn(Event $event): Ticket => Ticket::find()->eventId($event->id)->status(null)->one();
$order = static function($site) use ($save): Order {
    $order = new Order(['number' => StringHelper::randomString(32), 'orderSiteId' => $site->id, 'storeId' => Commerce::getInstance()->getStores()->getStoreBySiteId($site->id)->id, 'email' => 'other-site-' . StringHelper::randomString(8) . '@example.test']);
    $save($order);

    return $order;
};
// Adds a ticket to an order and recalculates it, as the order editor does. Returns how many lines are left.
$add = static function(Ticket $ticket, $site) use ($order, $save): int {
    $order = $order($site);
    $order->setLineItems([Commerce::getInstance()->getLineItems()->create($order, ['purchasableId' => $ticket->id, 'qty' => 1, 'options' => []])]);
    $order->recalculate();
    $save($order);

    return count(Order::find()->id($order->id)->status(null)->one()->getLineItems());
};
// The tickets the order editor lists, and whether each can be added
$picker = static function($site) use ($app): array {
    $app->request->setQueryParams(['siteId' => (string)$site->id, 'per_page' => 500]);
    $app->request->getHeaders()->set('Accept', 'application/json');
    $rows = (new OrdersController('orders', Commerce::getInstance()))->actionPurchasablesTable()->data['data'];

    return array_map(static fn(array $row) => (bool)$row['isAvailable'], array_column($rows, null, 'id'));
};
$transaction = $app->db->beginTransaction();

try {
    $app->getUser()->setIdentity(User::find()->admin()->one());
    $app->sites->setCurrentSite($siteA);
    $app->request->setIsCpRequest(true);
    $bothType = $newType([$siteA, $siteB]);
    $both = $ticketOf($newEvent('Both', $bothType, $siteA));
    $onlyB = $ticketOf($newEvent('Only B', $newType([$siteB]), $siteB));
    $onlyA = $ticketOf($newEvent('Only A', $newType([$siteA]), $siteA));
    $offHereEvent = $newEvent('Off here', $bothType, $siteA);
    $offHereEvent->setEnabledForSite([$siteA->id => false, $siteB->id => true]);
    $save($offHereEvent);
    $offHere = $ticketOf($offHereEvent);
    $pending = $newEvent('Pending', $newType([$siteB]), $siteB);
    $pending->postDate = new DateTime('+1 week');
    $save($pending);
    $pending = $ticketOf($pending);

    $check($onlyB->getIsAvailable() === false && $offHere->getIsAvailable() === false, 'Neither ticket is on sale on the primary site.');
    $check($add($onlyB, $siteB) === 1, 'A ticket for the second site is added to an order for that site.');
    $check($add($offHere, $siteB) === 1, 'So is one whose event is only disabled on the primary site.');
    $check($add($onlyB, $siteA) === 0 && $add($offHere, $siteA) === 0, 'Neither is added to an order for the primary site.');
    $check($add($pending, $siteB) === 0, 'A ticket for an event that isn’t live isn’t added.');
    $check($add($both, $siteA) === 1 && $add($both, $siteB) === 1, 'A ticket for both sites is added to either order.');

    $rows = $picker($siteB);
    $listed = array_intersect_key($rows, array_flip([$both->id, $onlyB->id, $onlyA->id, $offHere->id, $pending->id]));
    ksort($listed);
    $expected = [$both->id => true, $onlyB->id => true, $offHere->id => true, $pending->id => false];
    ksort($expected);
    $check($listed === $expected, 'The order editor offers the tickets for the order’s site: ' . json_encode([$listed, $expected]));
    $rows = $picker($siteA);
    $check(($rows[$both->id] ?? null) === true && ($rows[$onlyA->id] ?? null) === true && !isset($rows[$onlyB->id]) && !isset($rows[$offHere->id]), 'It offers the primary site’s tickets for an order there.');
    $check(count($rows) === count(array_unique(array_keys($rows))), 'Nothing is listed twice.');

    // Sold out is sold out on every site. Commerce remembers a ticket once it's loaded, so this is another one.
    $full = $newEvent('Full', $newType([$siteB]), $siteB);
    $ticketType = TicketType::find()->ownerId($full->id)->siteId($siteB->id)->one();
    $ticketType->capacity = 0;
    $save($ticketType);
    $full = $ticketOf($full);
    $check($add($full, $siteB) === 0 && $picker($siteB)[$full->id] === false, 'A ticket with no seats left isn’t added.');

    // Visitors can still only buy tickets for the site they're on
    $app->request->setIsCpRequest(false);
    $check($add($onlyB, $siteB) === 0, 'A visitor on the primary site can’t buy the second site’s ticket.');
    $app->sites->setCurrentSite($siteB);
    $check($add($onlyB, $siteB) === 1, 'The second site still sells its ticket.');
    $app->sites->setCurrentSite($siteA);
    $app->request->setIsCpRequest(true);

    // Another plugin can still refuse it
    $refuse = static function(PurchasableAvailableEvent $event): void {
        $event->isAvailable = false;
    };
    YiiEvent::on(Purchasables::class, Purchasables::EVENT_PURCHASABLE_AVAILABLE, $refuse);
    $check($add($onlyB, $siteB) === 0, 'Another handler can still make it unavailable.');
    YiiEvent::off(Purchasables::class, Purchasables::EVENT_PURCHASABLE_AVAILABLE, $refuse);
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks other site order ticket checks on PHP " . PHP_VERSION . ".\n";
