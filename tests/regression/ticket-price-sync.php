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

// Changing a ticket type's price or Promotable setting must reach the Commerce store rows its tickets keep
// (`purchasables_stores`), which Commerce's `price` query param and catalog pricing read. Needs a disposable application with an event
// type. Fixtures, including the catalog pricing rule, roll back.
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

$fixture = static function(float $price, int $sessionCount = 1) use ($save, $type, $siteId): array {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Price sync regression', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    for ($i = 0; $i < $sessionCount; $i++) {
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+6 months +' . $i . ' days'), 'endDate' => new DateTime('+6 months +' . $i . ' days +2 hours')]));
    }
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Standard', 'price' => $price, 'capacity' => 10]);
    $save($ticketType);
    $event->updateTickets();
    return [$event, $ticketType, Ticket::find()->eventId($event->id)->siteId($siteId)->orderBy(['id' => SORT_ASC])->ids()];
};
// The distinct stored prices across every store.
$storePrices = static fn(array $ticketIds): array => array_map('floatval', (new Query())
    ->select('basePrice')->distinct()
    ->from(CommerceTable::PURCHASABLES_STORES)
    ->where(['purchasableId' => $ticketIds])
    ->column());
$queuedIds = static function() use ($storeId): array {
    $ids = [];
    foreach (CatalogPricingQueueRecord::findAll(['storeId' => $storeId, 'type' => CatalogPricingQueueRecord::TYPE_PURCHASABLE]) as $record) {
        $ids = array_merge($ids, $record->getIds() ?? []);
    }
    return array_map('intval', $ids);
};
$resetRules = static fn() => (new ReflectionMethod($commerce->getCatalogPricingRules(), '_clearCaches'))->invoke($commerce->getCatalogPricingRules());

$transaction = $app->db->beginTransaction();
try {
    // Without catalog pricing rules, Commerce's `price` param filters on the store row.
    [$event, $ticketType, $ticketIds] = $fixture(10, 2);
    $check(count($ticketIds) === 2 && $storePrices($ticketIds) === [10.0], 'New tickets must store the ticket type price.');
    $ticketType->price = 30;
    $save($ticketType);
    $check(Ticket::find()->id($ticketIds[0])->one()->getPrice() === 30.0, 'Tickets must read the new ticket type price.');
    $check($storePrices($ticketIds) === [30.0], 'Every ticket’s store row must follow a ticket type price change.');
    $check(Ticket::find()->eventId($event->id)->price(30)->ids() == $ticketIds, 'The `price` query param must match the new price.');
    $check(Ticket::find()->eventId($event->id)->price('< 20')->ids() === [], 'The `price` query param must not match the old price.');

    // Saving the ticket type again without a price change leaves the store rows and catalog pricing queue alone.
    $app->db->createCommand()->delete(CommerceTable::CATALOG_PRICING_QUEUE)->execute();
    $save($ticketType);
    $check($queuedIds() === [], 'An unchanged price must not queue catalog pricing work.');

    // Catalog pricing rules build prices from the store row.
    [$event, $ticketType, $ticketIds] = $fixture(50);
    $rule = new CatalogPricingRule();
    $rule->storeId = $storeId;
    $rule->name = 'Price sync regression';
    $rule->enabled = true;
    $rule->apply = 'byPercent';
    $rule->applyAmount = -0.1;
    $rule->applyPriceType = 'price';
    $rule->isPromotionalPrice = true;
    $condition = $rule->getPurchasableCondition();
    $conditionRule = new PurchasableConditionRule();
    $conditionRule->setElementIds([Ticket::class => $ticketIds]);
    $condition->addConditionRule($conditionRule);
    $rule->setPurchasableCondition($condition);
    $check($commerce->getCatalogPricingRules()->saveCatalogPricingRule($rule), 'The catalog pricing rule must save: ' . json_encode($rule->getErrors()));
    $commerce->getCatalogPricing()->generateCatalogPrices($ticketIds);
    $ticket = Ticket::find()->id($ticketIds[0])->one();
    $check($ticket->getPromotionalPrice() === 45.0 && $ticket->getSalePrice() === 45.0, 'The rule must take 10% off the original price.');

    $app->db->createCommand()->delete(CommerceTable::CATALOG_PRICING_QUEUE)->execute();
    $ticketType->price = 100;
    $save($ticketType);
    $check(in_array($ticketIds[0], $queuedIds(), true), 'A price change must queue catalog pricing for the type’s tickets.');

    // What the queued catalog pricing job does.
    $commerce->getCatalogPricing()->generateCatalogPrices($ticketIds);
    $ticket = Ticket::find()->id($ticketIds[0])->one();
    $check($ticket->getPrice() === 100.0, 'The ticket must read the new price.');
    $check($ticket->getPromotionalPrice() === 90.0 && $ticket->getSalePrice() === 90.0, 'The rule must take 10% off the new price, not the old one.');

    // Promotional rules only cover tickets whose store row is promotable.
    foreach ([false, true] as $promotable) {
        $app->db->createCommand()->delete(CommerceTable::CATALOG_PRICING_QUEUE)->execute();
        $ticketType->promotable = $promotable;
        $save($ticketType);
        $label = $promotable ? 'on' : 'off';
        $stored = (new Query())->select('promotable')->distinct()->from(CommerceTable::PURCHASABLES_STORES)->where(['purchasableId' => $ticketIds])->column();
        $check(array_map('boolval', $stored) === [$promotable], "Every store row must follow Promotable being turned $label.");
        $check($queuedIds() === array_map('intval', $ticketIds), "Turning Promotable $label must queue catalog pricing for the type’s tickets.");

        // A new request's rules, as Commerce keeps the tickets each one matched.
        $resetRules();
        $commerce->getCatalogPricing()->generateCatalogPrices($ticketIds);
        $salePrice = Ticket::find()->id($ticketIds[0])->one()->getSalePrice();
        $check($salePrice === ($promotable ? 90.0 : 100.0), "The rule must follow Promotable being turned $label: $salePrice");
    }

    $app->db->createCommand()->delete(CommerceTable::CATALOG_PRICING_QUEUE)->execute();
    $save($ticketType);
    $check($queuedIds() === [], 'An unchanged Promotable setting must not queue catalog pricing work.');
} finally {
    $transaction->rollBack();
}
echo "Passed $checks ticket price sync checks on PHP " . PHP_VERSION . ".\n";
