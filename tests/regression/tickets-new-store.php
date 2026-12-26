<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\db\Table as CommerceTable;
use craft\commerce\models\CatalogPricingRule;
use craft\commerce\models\ShippingCategory;
use craft\commerce\models\Store;
use craft\commerce\records\CatalogPricingQueue as CatalogPricingQueueRecord;
use craft\commerce\records\CatalogPricingRule as CatalogPricingRuleRecord;
use craft\commerce\services\CatalogPricing;
use craft\commerce\services\ShippingCategories;
use craft\db\Query;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\jobs\QueueTicketCatalogPricing;
use yii\queue\PushEvent;
use yii\queue\Queue;

// Commerce works out catalog prices from a row for each purchasable and store, which tickets are given when they're
// saved. Tickets that exist when a store is added need theirs too, or the store's catalog pricing rules miss them.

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
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$commerce = Commerce::getInstance();
$stores = $commerce->getStores();
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0];
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$app->user->setIdentity(null);

// Keep the fixtures out of the project config files
$app->projectConfig->writeYamlAutomatically = false;

$newEvent = static function(string $title, array $ticketType = []) use ($type, $siteId, $save): int {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+40 days 10:00'), 'endDate' => new DateTime('+40 days 12:00')]));
    $save(new TicketType($ticketType + ['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 25]));
    $event->updateTickets();

    return (int)Ticket::find()->eventId($event->id)->one()->id;
};
$newStore = static function(string $handle) use ($stores, $check): Store {
    $store = new Store(['name' => "Store $handle", 'handle' => $handle, 'primary' => false, 'currency' => 'EUR']);
    $check($stores->saveStore($store), "Store $handle saves: " . json_encode($store->getErrors()));

    return $stores->getStoreByHandle($handle);
};
// A ticket's rows for a store, without what differs between any two rows
$rows = static fn(int $ticketId, int $storeId): array => array_map(
    static fn(array $row) => array_diff_key($row, array_flip(['id', 'purchasableId', 'storeId', 'shippingCategoryId', 'dateCreated', 'dateUpdated', 'uid'])),
    (new Query())->from(CommerceTable::PURCHASABLES_STORES)->where(['purchasableId' => $ticketId, 'storeId' => $storeId])->all(),
);
$shippingCategoryId = static fn(int $ticketId, int $storeId): int => (int)(new Query())->select('shippingCategoryId')->from(CommerceTable::PURCHASABLES_STORES)->where(['purchasableId' => $ticketId, 'storeId' => $storeId])->scalar();
$queuedIds = static function(int $storeId): array {
    $ids = [];

    foreach (CatalogPricingQueueRecord::findAll(['storeId' => $storeId, 'type' => CatalogPricingQueueRecord::TYPE_PURCHASABLE]) as $record) {
        $ids = array_merge($ids, $record->getIds() ?? []);
    }

    return array_map('intval', $ids);
};
// Runs the jobs that were pushed for a store's tickets, and returns how many there were
$pushed = [];
$app->getQueue()->on(Queue::EVENT_AFTER_PUSH, static function(PushEvent $event) use (&$pushed): void {
    if ($event->job instanceof QueueTicketCatalogPricing) {
        $pushed[] = $event->job;
    }
});
$runJobs = static function() use (&$pushed, $app): int {
    [$jobs, $pushed] = [$pushed, []];

    foreach ($jobs as $job) {
        $job->execute($app->getQueue());
    }

    return count($jobs);
};
$transaction = $app->db->beginTransaction();

try {
    $primaryStoreId = $stores->getPrimaryStore()->id;
    $existing = [
        'plain' => $newEvent('Before the store'),
        'limited' => $newEvent('Before the store, limited', ['price' => 12.5, 'minQty' => 2, 'maxQty' => 4, 'promotable' => false]),
        'trashed' => $newEvent('Before the store, trashed'),
    ];
    $trashedEventId = Ticket::find()->id($existing['trashed'])->one()->eventId;
    $check($app->elements->deleteElementById($trashedEventId, Event::class), 'The third event can be moved to the trash.');

    // Commerce adds a new store's order status and project config after the event that Events listens for. An error in
    // any step of ours must not stop it.
    $shippingCategories = $commerce->getShippingCategories();
    $catalogPricing = $commerce->getCatalogPricing();
    $failPush = static function(PushEvent $event): void {
        if ($event->job instanceof QueueTicketCatalogPricing) {
            throw new RuntimeException('Forced queue error');
        }
    };
    $failures = [
        'shipping category' => [
            static fn() => $commerce->set('shippingCategories', new class extends ShippingCategories {
                public function getDefaultShippingCategory(int $storeId): ShippingCategory
                {
                    throw new RuntimeException('Forced shipping category error');
                }
            }),
            static fn() => $commerce->set('shippingCategories', $shippingCategories),
        ],
        // A category that doesn't exist, so the database refuses the rows
        'insert' => [
            static fn() => $commerce->set('shippingCategories', new class extends ShippingCategories {
                public function getDefaultShippingCategory(int $storeId): ShippingCategory
                {
                    return new ShippingCategory(['id' => 2147483647]);
                }
            }),
            static fn() => $commerce->set('shippingCategories', $shippingCategories),
        ],
        'queue' => [
            static fn() => $app->getQueue()->on(Queue::EVENT_BEFORE_PUSH, $failPush),
            static fn() => $app->getQueue()->off(Queue::EVENT_BEFORE_PUSH, $failPush),
        ],
        'catalog pricing' => [
            static fn() => $commerce->set('catalogPricing', new class extends CatalogPricing {
                public function createCatalogPricingJob(array $config = [], int $priority = 100): void
                {
                    throw new RuntimeException('Forced catalog pricing error');
                }
            }),
            static fn() => $commerce->set('catalogPricing', $catalogPricing),
        ],
    ];

    foreach ($failures as $step => [$break, $restore]) {
        $handle = 'failed' . str_replace(' ', '', ucwords($step));
        $error = null;
        $break();

        try {
            $stores->saveStore(new Store(['name' => "Store $handle", 'handle' => $handle, 'primary' => false, 'currency' => 'EUR']));
        } catch (Throwable $e) {
            $error = $e->getMessage();
        } finally {
            $restore();
        }

        $check($error === null, "A $step error doesn’t reach Commerce, got: $error");
        $failed = $stores->getStoreByHandle($handle);
        $check($failed !== null && count($commerce->getOrderStatuses()->getAllOrderStatuses($failed->id)) === 1, "After a $step error, the store still has its order status.");
        $app->projectConfig->saveModifiedConfigData();
        $check((new Query())->from('{{%projectconfig}}')->where(['like', 'path', "commerce.stores.$failed->uid.%", false])->exists(), "After a $step error, the store is still saved to project config.");

        // Rows and the job for their prices are saved together or not at all
        $check($pushed !== [] || $rows($existing['plain'], $failed->id) === [], "A $step error leaves no rows without a price update.");
        $pushed = [];
    }

    $store = $newStore('laterStore');
    $jobCount = $runJobs();

    foreach ($existing as $name => $ticketId) {
        $added = $rows($ticketId, $store->id);
        $check(count($added) === 1, "The $name ticket has one row in the new store, got " . count($added));
        $check($added === $rows($ticketId, $primaryStoreId), "The $name ticket’s row matches its row in the primary store: " . json_encode($added));
        $check($shippingCategoryId($ticketId, $store->id) === $commerce->getShippingCategories()->getDefaultShippingCategory($store->id)->id, "The $name ticket uses the new store’s own shipping category.");
        $check(in_array($ticketId, $queuedIds($store->id), true), "Catalog pricing is queued for the $name ticket in the new store.");
    }

    $check($jobCount === 1, "One job updates the new store’s prices, got $jobCount");

    // A ticket made after the store, as the control
    $later = $newEvent('After the store');
    $check($rows($later, $store->id) === $rows($existing['plain'], $store->id), 'A ticket made after the store has the same row as one made before it.');

    // A promotion in the new store applies to both
    $rule = new CatalogPricingRule(['storeId' => $store->id, 'name' => '10% off', 'apply' => CatalogPricingRuleRecord::APPLY_BY_PERCENT, 'applyAmount' => -0.1, 'applyPriceType' => CatalogPricingRuleRecord::APPLY_PRICE_TYPE_PRICE, 'enabled' => true, 'isPromotionalPrice' => true]);
    $check($commerce->getCatalogPricingRules()->saveCatalogPricingRule($rule), 'The rule saves: ' . json_encode($rule->getErrors()));
    $commerce->getCatalogPricing()->generateCatalogPrices([$existing['plain'], $later]);

    foreach (['before' => $existing['plain'], 'after' => $later] as $when => $ticketId) {
        $price = (new Query())->select('price')->from(CommerceTable::CATALOG_PRICING)->where(['purchasableId' => $ticketId, 'storeId' => $store->id, 'isPromotionalPrice' => true])->scalar();
        $check((float)$price === 22.5, "The new store’s promotion applies to a ticket made $when it, got " . json_encode($price));
    }

    // Saving the store again leaves the rows alone, even if they've been changed since
    $app->db->createCommand()->update(CommerceTable::PURCHASABLES_STORES, ['availableForPurchase' => false], ['purchasableId' => $existing['plain'], 'storeId' => $store->id])->execute();
    $changed = $rows($existing['plain'], $store->id);
    $store->name = 'Renamed store';
    $check($stores->saveStore($store), 'The store can be saved again.');
    $check($rows($existing['plain'], $store->id) === $changed, 'Saving the store again leaves its rows alone.');

    // Another store gets a row for every ticket, without repeating any in the others
    $third = $newStore('thirdStore');

    foreach ([...$existing, 'later' => $later] as $name => $ticketId) {
        $check(count($rows($ticketId, $third->id)) === 1 && count($rows($ticketId, $store->id)) === 1 && count($rows($ticketId, $primaryStoreId)) === 1, "The $name ticket has one row in each store.");
    }

    // Saving a ticket finds the rows it has
    $save(Ticket::find()->id($existing['plain'])->one());
    $check(count($rows($existing['plain'], $third->id)) === 1, 'Saving a ticket doesn’t add a second row.');
} finally {
    $transaction->rollBack();
}

echo "Passed $checks new store ticket checks on PHP " . PHP_VERSION . ".\n";
