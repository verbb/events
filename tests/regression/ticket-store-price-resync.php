<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\db\Table as CommerceTable;
use craft\commerce\elements\conditions\purchasables\PurchasableConditionRule;
use craft\commerce\models\CatalogPricingRule;
use craft\commerce\records\CatalogPricingQueue as CatalogPricingQueueRecord;
use craft\db\Query;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\jobs\QueueTicketCatalogPricing;
use verbb\events\migrations\m261215_000100_resync_ticket_store_prices;
use verbb\events\migrations\m261225_000100_resync_ticket_promotable;

// Store rows that went stale before ticket type saves kept them in step must be corrected by the upgrade migrations,
// in every store, with catalog pricing queued per store for the corrected tickets only. Needs a disposable application
// with an event type. Fixtures, including the catalog pricing rule, roll back.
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
$app->user->setIdentity(null);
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
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0];
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$storeId = $commerce->getStores()->getStoreBySiteId($siteId)->id;
$storeIds = array_map(static fn($store) => (int)$store->id, $commerce->getStores()->getAllStores()->all());

// The distinct stored prices across every store, and how many stores hold a row for the tickets.
$storePrices = static fn(array $ticketIds): array => array_map('floatval', (new Query())
    ->select('basePrice')->distinct()
    ->from(CommerceTable::PURCHASABLES_STORES)
    ->where(['purchasableId' => $ticketIds])
    ->column());
$rowStoreIds = static fn(array $ticketIds): array => array_map('intval', (new Query())
    ->select('storeId')->distinct()
    ->from(CommerceTable::PURCHASABLES_STORES)
    ->where(['purchasableId' => $ticketIds])
    ->orderBy(['storeId' => SORT_ASC])
    ->column());
$queuedIds = static function(int $storeId): array {
    $ids = [];
    foreach (CatalogPricingQueueRecord::findAll(['storeId' => $storeId, 'type' => CatalogPricingQueueRecord::TYPE_PURCHASABLE]) as $record) {
        $ids = array_merge($ids, $record->getIds() ?? []);
    }
    sort($ids);
    return array_map('intval', $ids);
};
$clearQueue = static fn() => $app->db->createCommand()->delete(CommerceTable::CATALOG_PRICING_QUEUE)->execute();
// The Events jobs the migration pushed to Craft's queue, newest last.
$eventsJobs = static function() use ($app): array {
    $jobs = [];
    foreach ((new Query())->select(['job', 'delay'])->from('{{%queue}}')->orderBy(['id' => SORT_ASC])->all() as $row) {
        $job = $app->getQueue()->serializer->unserialize(is_resource($row['job']) ? stream_get_contents($row['job']) : $row['job']);
        if ($job instanceof QueueTicketCatalogPricing) {
            $jobs[] = ['job' => $job, 'delay' => (int)$row['delay']];
        }
    }
    return $jobs;
};
$clearEventsJobs = static function() use ($app, $eventsJobs): void {
    foreach ((new Query())->select(['id', 'job'])->from('{{%queue}}')->all() as $row) {
        $job = $app->getQueue()->serializer->unserialize(is_resource($row['job']) ? stream_get_contents($row['job']) : $row['job']);
        if ($job instanceof QueueTicketCatalogPricing) {
            $app->db->createCommand()->delete('{{%queue}}', ['id' => $row['id']])->execute();
        }
    }
};
// Pretend Commerce's own update is pending, as when it's deployed alongside Events.
$setCommercePending = static function(bool $pending) use ($app, $commerce): void {
    $plugins = $app->getPlugins();
    $plugins->isPluginUpdatePending($commerce);
    $property = new ReflectionProperty($plugins, '_storedPluginInfo');
    $info = $property->getValue($plugins);
    static $stored = null;
    $stored ??= $info['commerce']['schemaVersion'];
    $info['commerce']['schemaVersion'] = $pending ? '0.0.1' : $stored;
    $property->setValue($plugins, $info);
};
$queue = new class {
    public function setProgress(): void {}
};

$transaction = $app->db->beginTransaction();
try {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Price resync regression', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    for ($i = 0; $i < 2; $i++) {
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+6 months +' . $i . ' days'), 'endDate' => new DateTime('+6 months +' . $i . ' days +2 hours')]));
    }
    $stale = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Stale', 'price' => 50, 'capacity' => 10]);
    $save($stale);
    $current = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Current', 'price' => 20, 'capacity' => 10]);
    $save($current);
    $event->updateTickets();
    $staleIds = Ticket::find()->eventId($event->id)->typeId($stale->id)->siteId($siteId)->orderBy(['id' => SORT_ASC])->ids();
    $currentIds = Ticket::find()->eventId($event->id)->typeId($current->id)->siteId($siteId)->orderBy(['id' => SORT_ASC])->ids();
    $staleIds = array_map('intval', $staleIds);
    $check(count($staleIds) === 2 && count($currentIds) === 2, 'Each ticket type must have a ticket per session.');
    $check($rowStoreIds($staleIds) === $storeIds, 'Tickets must have a store row in every store.');

    // A 10% promotional rule built from the stored $50.
    $rule = new CatalogPricingRule();
    $rule->storeId = $storeId;
    $rule->name = 'Price resync regression';
    $rule->enabled = true;
    $rule->apply = 'byPercent';
    $rule->applyAmount = -0.1;
    $rule->applyPriceType = 'price';
    $rule->isPromotionalPrice = true;
    $condition = $rule->getPurchasableCondition();
    $conditionRule = new PurchasableConditionRule();
    $conditionRule->setElementIds([Ticket::class => array_merge($staleIds, $currentIds)]);
    $condition->addConditionRule($conditionRule);
    $rule->setPurchasableCondition($condition);
    $check($commerce->getCatalogPricingRules()->saveCatalogPricingRule($rule), 'The catalog pricing rule must save: ' . json_encode($rule->getErrors()));
    $commerce->getCatalogPricing()->generateCatalogPrices(array_merge($staleIds, $currentIds));
    $check(Ticket::find()->id($staleIds[0])->one()->getPromotionalPrice() === 45.0, 'The rule must take 10% off the stored price.');

    // An older version changed the ticket type's price without touching its tickets' store rows.
    $app->db->createCommand()->update('{{%events_ticket_types}}', ['price' => 100], ['id' => $stale->id])->execute();
    $check($storePrices($staleIds) === [50.0], 'The fixture must leave the store rows stale.');
    $clearQueue();
    $clearEventsJobs();
    $check(class_exists(m261215_000100_resync_ticket_store_prices::class), 'Nothing corrects the stale store rows: the resync migration is missing.');

    (new m261215_000100_resync_ticket_store_prices())->safeUp();

    $check($storePrices($staleIds) === [100.0], 'The migration must correct every store’s row for the stale tickets.');
    $check($storePrices($currentIds) === [20.0], 'The migration must leave up-to-date rows at their price.');
    $jobs = $eventsJobs();
    $check(count($jobs) === 1, 'The migration must push one Events job for catalog pricing: ' . count($jobs));
    $job = $jobs[0]['job'] ?? new QueueTicketCatalogPricing();
    foreach ($storeIds as $id) {
        $jobIds = $job->ticketIdsByStore[$id] ?? [];
        sort($jobIds);
        $check($jobIds === $staleIds, "The job must cover only the corrected tickets in store $id.");
        $check($queuedIds($id) === [], "The migration itself must leave Commerce's catalog pricing queue alone in store $id.");
    }

    // While Commerce's own update is pending, the job tries again later rather than touching its tables.
    $clearEventsJobs();
    $setCommercePending(true);
    try {
        $job->execute($queue);
    } finally {
        $setCommercePending(false);
    }
    $retries = $eventsJobs();
    $check(count($retries) === 1 && $retries[0]['delay'] > 0 && $retries[0]['job']->ticketIdsByStore == $job->ticketIdsByStore, 'With Commerce’s update pending, the job must push a delayed copy of itself.');
    foreach ($storeIds as $id) {
        $check($queuedIds($id) === [], "With Commerce’s update pending, nothing is queued for catalog pricing in store $id.");
    }

    // Once Commerce is up to date, the job queues catalog pricing per store.
    $clearEventsJobs();
    $job->execute($queue);
    foreach ($storeIds as $id) {
        $check($queuedIds($id) === $staleIds, "The job must queue catalog pricing for only the corrected tickets in store $id.");
    }

    // What the queued catalog pricing job does.
    $commerce->getCatalogPricing()->generateCatalogPrices($staleIds);
    $ticket = Ticket::find()->id($staleIds[0])->one();
    $check($ticket->getPromotionalPrice() === 90.0 && $ticket->getSalePrice() === 90.0, 'The rule must take 10% off the corrected price.');
    $check(Ticket::find()->eventId($event->id)->price(100)->ids() == $staleIds, 'The `price` query param must match the corrected price.');

    // Running it again finds nothing to correct.
    $clearQueue();
    $clearEventsJobs();
    (new m261215_000100_resync_ticket_store_prices())->safeUp();
    $check($eventsJobs() === [], 'A second run must push no job.');
    foreach ($storeIds as $id) {
        $check($queuedIds($id) === [], "A second run must queue nothing in store $id.");
    }

    // An older version turned off Promotable on the ticket type the same way.
    $storePromotable = static fn(array $ticketIds): array => array_map('boolval', (new Query())
        ->select('promotable')->distinct()
        ->from(CommerceTable::PURCHASABLES_STORES)
        ->where(['purchasableId' => $ticketIds])
        ->column());
    $app->db->createCommand()->update('{{%events_ticket_types}}', ['promotable' => false], ['id' => $stale->id])->execute();
    $check($storePromotable($staleIds) === [true], 'The fixture must leave the promotable rows stale.');
    $check(class_exists(m261225_000100_resync_ticket_promotable::class), 'Nothing corrects the stale promotable rows: the resync migration is missing.');

    (new m261225_000100_resync_ticket_promotable())->safeUp();

    $check($storePromotable($staleIds) === [false], 'The migration must correct every store’s row for the stale tickets.');
    $check($storePromotable($currentIds) === [true] && $storePrices($staleIds) === [100.0], 'The migration must leave other rows and prices alone.');
    $jobs = $eventsJobs();
    $check(count($jobs) === 1, 'The migration must push one Events job for catalog pricing: ' . count($jobs));
    foreach ($storeIds as $id) {
        $jobIds = $jobs[0]['job']->ticketIdsByStore[$id] ?? [];
        sort($jobIds);
        $check($jobIds === $staleIds, "The job must cover only the corrected tickets in store $id.");
    }

    $clearEventsJobs();
    (new m261225_000100_resync_ticket_promotable())->safeUp();
    $check($eventsJobs() === [], 'A second run must push no job for promotable.');
} finally {
    $transaction->rollBack();
}
echo "Passed $checks ticket store price resync checks on PHP " . PHP_VERSION . ".\n";
