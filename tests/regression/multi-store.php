<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\commerce\models\CatalogPricingRule;
use craft\commerce\records\CatalogPricingRule as CatalogPricingRuleRecord;
use craft\commerce\services\Purchasables;
use craft\db\Query;
use craft\helpers\StringHelper;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// Tickets on a site mapped to a non-primary Commerce store. Needs a second site mapped to its own store, and an event type
// with site settings for the primary site and that site.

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
$failures = [];
$check = static function(bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$case = static function(string $name, callable $test) use (&$failures): void {
    try {
        $test();
        echo "PASS $name\n";
    } catch (Throwable $e) {
        $failures[] = $name;
        echo "FAIL $name: " . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n";
    }
};
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'An explicitly named disposable database is required.');
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};

$commerce = Commerce::getInstance();
$stores = $commerce->getStores();
$primarySite = $app->sites->getPrimarySite();
$primaryStore = $stores->getStoreBySiteId($primarySite->id);
$otherSite = null;

foreach ($app->sites->getAllSites() as $site) {
    if ($stores->getStoreBySiteId($site->id)?->id !== $primaryStore->id) {
        $otherSite = $site;
        break;
    }
}

$check($otherSite !== null, 'This suite needs a site mapped to a non-primary Commerce store.');
$otherStore = $stores->getStoreBySiteId($otherSite->id);
$type = null;

foreach (Events::$plugin->getEventTypes()->getAllEventTypes() as $eventType) {
    $siteSettings = $eventType->getSiteSettings();

    if (isset($siteSettings[$primarySite->id], $siteSettings[$otherSite->id])) {
        $type = $eventType;
        break;
    }
}

$check($type !== null, "This suite needs an event type enabled for the primary site and site {$otherSite->handle}.");
$check($commerce->getCatalogPricingRules()->canUseCatalogPricingRules(), 'Catalog pricing must be in use (no legacy sales).');
echo "Primary site {$primarySite->handle} (store {$primaryStore->handle}), other site {$otherSite->handle} (store {$otherStore->handle}), event type {$type->handle}\n";

// Default event type settings: no shipping category, so tickets use each store's default.
$originalShippingCategoryId = $type->shippingCategoryId;
$type->shippingCategoryId = null;
$app->user->setIdentity(null);
$app->sites->setCurrentSite($primarySite);

$forgetPurchasables = static function() use ($commerce): void {
    // Commerce memoises purchasables by ID for the request, whichever site they were loaded for.
    $property = new ReflectionProperty(Purchasables::class, '_purchasableById');
    $property->setValue($commerce->getPurchasables(), null);
};
$setRule = static function(int $storeId) use ($commerce, $check): void {
    $rules = $commerce->getCatalogPricingRules();

    foreach ($commerce->getStores()->getAllStores() as $store) {
        foreach ($rules->getAllCatalogPricingRules($store->id) as $rule) {
            $rules->deleteCatalogPricingRuleById($rule->id);
        }
    }

    $rule = new CatalogPricingRule([
        'storeId' => $storeId,
        'name' => 'Multi-store regression 50% off',
        'apply' => CatalogPricingRuleRecord::APPLY_BY_PERCENT,
        'applyAmount' => -0.5,
        'applyPriceType' => CatalogPricingRuleRecord::APPLY_PRICE_TYPE_PRICE,
        'enabled' => true,
        'isPromotionalPrice' => true,
    ]);
    $check($rules->saveCatalogPricingRule($rule), 'The catalog pricing rule fixture must save: ' . json_encode($rule->getErrors()));
};
$generate = static function(int $ticketId) use ($commerce): void {
    $commerce->getCatalogPricing()->generateCatalogPrices([$ticketId]);
};
$newOrder = static fn($site, $store) => new Order([
    'number' => StringHelper::UUID(),
    'orderSiteId' => $site->id,
    'storeId' => $store->id,
]);

$transaction = $app->db->beginTransaction();

try {
    $event = new Event([
        'typeId' => $type->id, 'siteId' => $primarySite->id,
        'title' => 'Multi-store regression', 'postDate' => new DateTime('-2 days'),
    ]);
    $save($event);
    $session = new Session([
        'primaryOwner' => $event, 'owner' => $event, 'siteId' => $primarySite->id,
        'startDate' => new DateTime('+40 days'), 'endDate' => new DateTime('+40 days +2 hours'),
    ]);
    $save($session);
    $ticketType = new TicketType([
        'primaryOwner' => $event, 'owner' => $event, 'siteId' => $primarySite->id,
        'title' => 'Standard ticket', 'price' => 100, 'capacity' => 20,
    ]);
    $save($ticketType);
    $event->updateTickets();
    $ticketId = (int)Ticket::find()->eventId($event->id)->status(null)->ids()[0];
    $storeRows = (new Query())->from('{{%commerce_purchasables_stores}}')->where(['purchasableId' => $ticketId])->indexBy('storeId')->all();
    $check(isset($storeRows[$primaryStore->id], $storeRows[$otherStore->id]), 'Ticket generation must write a purchasable row for every store.');
    $check(Event::find()->id($event->id)->siteId($otherSite->id)->exists(), 'The event must exist on the other site.');

    $case('tickets fetched for a site carry that site’s store', function() use ($check, $ticketId, $primarySite, $otherSite, $primaryStore, $otherStore) {
        $ticket = Ticket::find()->id($ticketId)->siteId($otherSite->id)->one();
        $check($ticket !== null, 'The ticket must be found for the other site.');
        $check($ticket->getStore()->id === $otherStore->id, "A ticket fetched for {$otherSite->handle} must use store {$otherStore->handle}, got {$ticket->getStore()->handle}.");
        $check($ticket->getStoreId() === $otherStore->id, 'getStoreId() must match getStore().');
        $check((int)$ticket->siteId === $primarySite->id, 'Tickets stay on the primary site row.');

        $ticket = Ticket::find()->id($ticketId)->siteId($primarySite->id)->one();
        $check($ticket->getStore()->id === $primaryStore->id, 'A ticket fetched for the primary site must use the primary store.');

        $ticket = Ticket::find()->id($ticketId)->siteId('*')->one();
        $check($ticket->getStore()->id === $primaryStore->id, 'A ticket fetched across all sites keeps the primary store.');

        $ticket = Ticket::find()->id($ticketId)->siteId([$otherSite->id])->one();
        $check($ticket->getStore()->id === $otherStore->id, 'A single-site array must behave like that site ID.');
    });

    $case('the requested site survives repeated execution', function() use ($check, $ticketId, $otherSite, $otherStore, $primaryStore, $primarySite) {
        $query = Ticket::find()->id($ticketId)->siteId($otherSite->id);
        $check((int)$query->count() === 1, 'The count must find the ticket.');
        $check($query->one()->getStore()->id === $otherStore->id, 'Running the same query again must keep the requested site’s store.');
        $check($query->all()[0]->getStore()->id === $otherStore->id, 'And again.');

        $query->siteId($primarySite->id);
        $check($query->one()->getStore()->id === $primaryStore->id, 'Changing the site afterwards must be respected.');
    });

    $case('tickets fetched without a site follow the current site', function() use ($app, $check, $ticketId, $otherSite, $otherStore, $primarySite, $primaryStore) {
        try {
            $app->sites->setCurrentSite($otherSite);
            $check(Ticket::find()->id($ticketId)->one()->getStore()->id === $otherStore->id, 'The current site’s store must be used.');
        } finally {
            $app->sites->setCurrentSite($primarySite);
        }

        $check(Ticket::find()->id($ticketId)->one()->getStore()->id === $primaryStore->id, 'The primary site must keep the primary store.');
    });

    $case('catalog pricing follows the requested site’s store', function() use ($check, $setRule, $generate, $ticketId, $primarySite, $otherSite, $primaryStore, $otherStore) {
        $setRule($otherStore->id);
        $generate($ticketId);
        $other = Ticket::find()->id($ticketId)->siteId($otherSite->id)->one();
        $primary = Ticket::find()->id($ticketId)->siteId($primarySite->id)->one();
        $check($other->getPromotionalPrice() === 50.0, 'The other store’s rule must discount tickets fetched for its site, got ' . var_export($other->getPromotionalPrice(), true) . '.');
        $check($other->getSalePrice() === 50.0, 'The other store’s sale price must be 50.');
        $check($primary->getPromotionalPrice() === null, 'The other store’s rule must not discount primary-site tickets.');

        $setRule($primaryStore->id);
        $generate($ticketId);
        $other = Ticket::find()->id($ticketId)->siteId($otherSite->id)->one();
        $primary = Ticket::find()->id($ticketId)->siteId($primarySite->id)->one();
        $check($other->getPromotionalPrice() === null, 'The primary store’s rule must not discount tickets fetched for the other site, got ' . var_export($other->getPromotionalPrice(), true) . '.');
        $check($primary->getPromotionalPrice() === 50.0, 'The primary store’s rule must still discount primary-site tickets.');
    });

    $case('a ticket can be added to the other store’s cart with default event type settings', function() use ($app, $check, $commerce, $forgetPurchasables, $newOrder, $setRule, $generate, $ticketId, $primarySite, $otherSite, $otherStore) {
        $setRule($otherStore->id);
        $generate($ticketId);

        // Front end: the current site is the order's site. Control panel: the current site stays the primary site.
        foreach ([$otherSite, $primarySite] as $currentSite) {
            try {
                $app->sites->setCurrentSite($currentSite);
                $forgetPurchasables();
                $order = $newOrder($otherSite, $otherStore);
                $lineItem = $commerce->getLineItems()->create($order, ['purchasableId' => $ticketId, 'qty' => 1]);
                $shippingCategoryIds = $commerce->getShippingCategories()->getAllShippingCategories($otherStore->id)->pluck('id')->all();
                $check(in_array($lineItem->shippingCategoryId, $shippingCategoryIds), "Current site {$currentSite->handle}: the line item must use a shipping category of store {$otherStore->handle}, got {$lineItem->shippingCategoryId}.");
                $check($lineItem->getPurchasable()->getStore()->id === $otherStore->id, "Current site {$currentSite->handle}: the line item’s ticket must use the order’s store.");
                $check((float)$lineItem->price === 100.0 && (float)$lineItem->salePrice === 50.0, "Current site {$currentSite->handle}: the line item must use the order store’s catalog price, got price {$lineItem->price}, sale price {$lineItem->salePrice}.");
            } finally {
                $app->sites->setCurrentSite($primarySite);
            }
        }

        $forgetPurchasables();
        $order = $newOrder($primarySite, $commerce->getStores()->getStoreBySiteId($primarySite->id));
        $lineItem = $commerce->getLineItems()->create($order, ['purchasableId' => $ticketId, 'qty' => 1]);
        $check((float)$lineItem->salePrice === 100.0, 'A primary-store cart must not get the other store’s rule.');
    });
} finally {
    $transaction->rollBack();
    $type->shippingCategoryId = $originalShippingCategoryId;
}

echo count($failures) ? 'FAILED ' . count($failures) . " case(s)\n" : "OK ($checks checks)\n";
exit(count($failures) ? 1 : 0);
