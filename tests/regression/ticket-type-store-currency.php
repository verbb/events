<?php

use craft\commerce\Plugin as Commerce;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// A ticket type has one price, which each store charges in its own currency. An event's edit page lists its ticket types
// and tickets for the site being edited, while the control panel's current store is the primary site's, so their Price
// columns must use the edited site's store. Needs an event type on two sites with their own stores, and skips without one.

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
$commerce = Commerce::getInstance();
$primarySiteId = (int)$app->sites->getPrimarySite()->id;
$primaryStore = $commerce->getStores()->getStoreBySiteId($primarySiteId);
$type = null;
$otherStore = null;
$otherSiteId = null;

foreach (Events::$plugin->getEventTypes()->getAllEventTypes() as $candidate) {
    $siteIds = array_map('intval', array_keys($candidate->getSiteSettings()));

    foreach (in_array($primarySiteId, $siteIds, true) ? $siteIds : [] as $id) {
        $store = $commerce->getStores()->getStoreBySiteId($id);

        if ($store && $store->id !== $primaryStore->id) {
            [$type, $otherStore, $otherSiteId] = [$candidate, $store, $id];
            break 2;
        }
    }
}

if (!$type) {
    echo "Skipped: an event type on two sites with their own stores is required.\n";

    return;
}

$app->sites->setCurrentSite($primarySiteId);
$primaryStore->setCurrency('USD');
$transaction = $app->db->beginTransaction();

try {
    $event = new Event(['typeId' => $type->id, 'siteId' => $primarySiteId, 'title' => 'Store currency fixture', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $primarySiteId, 'startDate' => new DateTime('+1 month'), 'endDate' => new DateTime('+1 month +2 hours')]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $primarySiteId, 'title' => 'Adult', 'price' => 100, 'capacity' => 10]));
    $event->updateTickets();
    $check($commerce->getStores()->getCurrentStore()->id === $primaryStore->id, 'The primary site’s store is current, as in the control panel.');

    // The queries an event's edit page lists its rows from
    $prices = static fn(int $siteId): array => [
        'ticket type' => TicketType::find()->eventId($event->id)->siteId($siteId)->status(null)->one()->getAttributeHtml('price'),
        'ticket' => Ticket::find()->eventId($event->id)->siteId($siteId)->status(null)->one()->getAttributeHtml('price'),
    ];
    $check($prices($primarySiteId) === ['ticket type' => '$100.00', 'ticket' => '$100.00'], 'The primary site shows its store’s currency: ' . json_encode($prices($primarySiteId), JSON_UNESCAPED_UNICODE));

    // Two currencies, one without decimals
    foreach (['EUR' => '€100.00', 'JPY' => '¥100'] as $currency => $expected) {
        $otherStore->setCurrency($currency);
        $check($prices($otherSiteId) === ['ticket type' => $expected, 'ticket' => $expected], "The other site shows its store’s $currency: " . json_encode($prices($otherSiteId), JSON_UNESCAPED_UNICODE));
    }

    $check($prices($primarySiteId)['ticket type'] === '$100.00', 'The primary site still shows its own.');
    $free = TicketType::find()->eventId($event->id)->siteId($otherSiteId)->status(null)->one();
    $free->setPrice(null);
    $check($free->getAttributeHtml('price') === '¥0', 'A ticket type without a price shows zero, as before: ' . $free->getAttributeHtml('price'));
} finally {
    $transaction->rollBack();
}

echo "Passed $checks ticket type store currency checks on PHP " . PHP_VERSION . ".\n";
