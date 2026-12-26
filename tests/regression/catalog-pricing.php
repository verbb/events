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

// Ticket prices under Commerce catalog pricing rules, on the primary site and store.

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
$check($commerce->getCatalogPricingRules()->canUseCatalogPricingRules(), 'Catalog pricing must be in use (no legacy sales).');
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0];
$site = $app->sites->getPrimarySite();
$store = $commerce->getStores()->getStoreBySiteId($site->id);
$app->user->setIdentity(null);
$app->sites->setCurrentSite($site);

$forgetPurchasables = static function() use ($commerce): void {
    // Commerce memoises purchasables by ID for the request.
    $property = new ReflectionProperty(Purchasables::class, '_purchasableById');
    $property->setValue($commerce->getPurchasables(), null);
};
$setRule = static function(?float $amount, bool $promotional) use ($commerce, $check, $store): void {
    $rules = $commerce->getCatalogPricingRules();

    foreach ($rules->getAllCatalogPricingRules($store->id) as $rule) {
        $rules->deleteCatalogPricingRuleById($rule->id);
    }

    if ($amount === null) {
        return;
    }

    $rule = new CatalogPricingRule([
        'storeId' => $store->id,
        'name' => 'Catalog pricing regression',
        'apply' => CatalogPricingRuleRecord::APPLY_BY_PERCENT,
        'applyAmount' => $amount,
        'applyPriceType' => CatalogPricingRuleRecord::APPLY_PRICE_TYPE_PRICE,
        'enabled' => true,
        'isPromotionalPrice' => $promotional,
    ]);
    $check($rules->saveCatalogPricingRule($rule), 'The catalog pricing rule fixture must save: ' . json_encode($rule->getErrors()));
};
$load = static fn(int $id): Ticket => Ticket::find()->id($id)->siteId($site->id)->status(null)->one();
$lineItem = static function(int $ticketId) use ($commerce, $forgetPurchasables, $site, $store) {
    $forgetPurchasables();
    $order = new Order(['number' => StringHelper::UUID(), 'orderSiteId' => $site->id, 'storeId' => $store->id]);

    return $commerce->getLineItems()->create($order, ['purchasableId' => $ticketId, 'qty' => 1]);
};

$transaction = $app->db->beginTransaction();

try {
    $event = new Event([
        'typeId' => $type->id, 'siteId' => $site->id,
        'title' => 'Catalog pricing regression', 'postDate' => new DateTime('-2 days'),
    ]);
    $save($event);
    $save(new Session([
        'primaryOwner' => $event, 'owner' => $event, 'siteId' => $site->id,
        'startDate' => new DateTime('+40 days'), 'endDate' => new DateTime('+40 days +2 hours'),
    ]));
    $ticketType = new TicketType([
        'primaryOwner' => $event, 'owner' => $event, 'siteId' => $site->id,
        'title' => 'Standard ticket', 'price' => 50, 'capacity' => 20,
    ]);
    $save($ticketType);
    $event->updateTickets();
    $ticketId = (int)Ticket::find()->eventId($event->id)->status(null)->ids()[0];
    $generate = static fn() => $commerce->getCatalogPricing()->generateCatalogPrices([$ticketId]);

    $case('without rules the ticket type price is used', function() use ($check, $setRule, $generate, $load, $lineItem, $ticketId) {
        $setRule(null, false);
        $generate();
        $ticket = $load($ticketId);
        $check($ticket->getPrice() === 50.0 && $ticket->getSalePrice() === 50.0, 'The ticket must cost the ticket type price, got ' . $ticket->getPrice() . '.');
        $check((float)$lineItem($ticketId)->salePrice === 50.0, 'The line item must cost the ticket type price.');
    });

    $case('regular-price catalog pricing rules set the ticket price', function() use ($check, $setRule, $generate, $load, $lineItem, $ticketId) {
        $setRule(-0.2, false);
        $generate();
        $ticket = $load($ticketId);
        $check($ticket->getPrice() === 40.0, 'A 20% regular-price rule must price the ticket at 40, got ' . $ticket->getPrice() . '.');
        $check($ticket->getPromotionalPrice() === null && $ticket->getSalePrice() === 40.0, 'The sale price must follow the rule.');
        $item = $lineItem($ticketId);
        $check((float)$item->price === 40.0 && (float)$item->salePrice === 40.0, "The line item must cost 40, got price {$item->price}, sale price {$item->salePrice}.");
    });

    $case('promotional catalog pricing rules keep the regular price', function() use ($check, $setRule, $generate, $load, $lineItem, $ticketId) {
        $setRule(-0.1, true);
        $generate();
        $ticket = $load($ticketId);
        $check($ticket->getPrice() === 50.0 && $ticket->getPromotionalPrice() === 45.0 && $ticket->getSalePrice() === 45.0, 'A 10% promotional rule must leave price 50 and set the sale price to 45, got ' . $ticket->getPrice() . ' / ' . var_export($ticket->getPromotionalPrice(), true) . '.');
        $check((float)$lineItem($ticketId)->salePrice === 45.0, 'The line item must cost 45.');
    });

    $case('an outdated stored base price never brings back an old price', function() use ($check, $setRule, $generate, $load, $ticketId, $ticketType, $store) {
        $setRule(-0.2, false);
        $generate();

        // Changing the ticket type's price leaves Commerce's stored copy and catalog prices at the old price until
        // they are synced, so the ticket must fall back to the live ticket type price.
        Craft::$app->getDb()->createCommand()->update('{{%events_ticket_types}}', ['price' => 60], ['id' => $ticketType->id])->execute();
        $ticket = $load($ticketId);
        $check($ticket->getType()->price === 60.0, 'The fixture needs the ticket type price to be 60.');
        $stored = (new Query())->select('basePrice')->from('{{%commerce_purchasables_stores}}')->where(['purchasableId' => $ticketId, 'storeId' => $store->id])->scalar();
        $check((float)$stored === 50.0, 'The fixture needs the stored base price to still be 50.');
        $check($ticket->getPrice() === 60.0, 'With an outdated stored base price the ticket must cost the ticket type price, got ' . $ticket->getPrice() . '.');

        // Once the stored price is synced and catalog prices regenerated, the rule applies to the new price.
        Craft::$app->getDb()->createCommand()->update('{{%commerce_purchasables_stores}}', ['basePrice' => 60], ['purchasableId' => $ticketId])->execute();
        $generate();
        $ticket = $load($ticketId);
        $check($ticket->getPrice() === 48.0, 'After syncing, the rule must apply to the new price (48), got ' . $ticket->getPrice() . '.');
    });

    $case('catalog prices waiting for the pricing job never bring back an old price', function() use ($check, $setRule, $generate, $load, $save, $commerce, $ticketId, $ticketType, $store) {
        $setRule(-0.2, false);
        $generate();
        $check($load($ticketId)->getPrice() === 48.0, 'The fixture needs the rule to price the ticket at 48.');

        $db = Craft::$app->getDb();
        $baseRow = static fn() => (new Query())
            ->select(['price', 'hasUpdatePending'])
            ->from('{{%commerce_catalogpricing}}')
            ->where(['purchasableId' => $ticketId, 'storeId' => $store->id, 'catalogPricingRuleId' => null, 'isPromotionalPrice' => false])
            ->one();

        // A ticket type price sync updates Commerce's stored copy straight away, but only queues the catalog pricing job.
        $db->createCommand()->update('{{%events_ticket_types}}', ['price' => 70], ['id' => $ticketType->id])->execute();
        $db->createCommand()->update('{{%commerce_purchasables_stores}}', ['basePrice' => 70], ['purchasableId' => $ticketId, 'storeId' => $store->id])->execute();
        $commerce->getCatalogPricing()->createCatalogPricingJob(['purchasableIds' => [$ticketId], 'storeId' => $store->id]);
        $row = $baseRow();
        $check((float)$row['price'] === 60.0 && (bool)$row['hasUpdatePending'], 'The fixture needs catalog prices still built from 60 and waiting for the job.');
        $check($load($ticketId)->getPrice() === 70.0, 'Before the job runs after a sync, the ticket must cost the ticket type price (70), got ' . $load($ticketId)->getPrice() . '.');
        $generate();
        $check($load($ticketId)->getPrice() === 56.0, 'After the job runs, the rule must apply to the new price (56), got ' . $load($ticketId)->getPrice() . '.');

        // Re-saving a ticket also writes the stored copy and queues the job.
        $db->createCommand()->update('{{%events_ticket_types}}', ['price' => 80], ['id' => $ticketType->id])->execute();
        $save($load($ticketId));
        $stored = (new Query())->select('basePrice')->from('{{%commerce_purchasables_stores}}')->where(['purchasableId' => $ticketId, 'storeId' => $store->id])->scalar();
        $check((float)$stored === 80.0 && (float)$baseRow()['price'] === 70.0, 'The fixture needs the re-save to update the stored copy (80) but not the catalog prices (70).');
        $check($load($ticketId)->getPrice() === 80.0, 'Before the job runs after a re-save, the ticket must cost the ticket type price (80), got ' . $load($ticketId)->getPrice() . '.');
        $generate();
        $check($load($ticketId)->getPrice() === 64.0, 'After the job runs, the rule must apply to the new price (64), got ' . $load($ticketId)->getPrice() . '.');

        // A re-save that doesn't change the price keeps the rule while the job waits.
        $save($load($ticketId));
        $check((bool)$baseRow()['hasUpdatePending'], 'The fixture needs the re-save to queue the job.');
        $check($load($ticketId)->getPrice() === 64.0, 'A re-save without a price change must keep the rule price (64), got ' . $load($ticketId)->getPrice() . '.');
    });

    $case('a listing looks up its base prices together', function() use ($app, $check, $commerce, $save, $setRule, $load, $type, $site) {
        $event = new Event(['typeId' => $type->id, 'siteId' => $site->id, 'title' => 'Catalog pricing listing', 'postDate' => new DateTime('-2 days')]);
        $save($event);

        foreach (range(1, 3) as $i) {
            $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $site->id, 'startDate' => new DateTime("+4$i days"), 'endDate' => new DateTime("+4$i days +2 hours")]));
        }

        foreach ([50, 80] as $price) {
            $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $site->id, 'title' => "Ticket type $price", 'price' => $price, 'capacity' => 20]));
        }

        $event->updateTickets();
        $query = static fn() => Ticket::find()->eventId($event->id)->siteId($site->id)->status(null);
        $ids = $query()->ids();
        $check(count($ids) === 6, 'The fixture needs six tickets.');
        $generate = static fn() => $commerce->getCatalogPricing()->generateCatalogPrices($ids);
        $setRule(-0.1, false);
        $generate();

        $app->db->enableProfiling = true;
        $logger = Yii::getLogger();
        $logger->flushInterval = PHP_INT_MAX;
        $prices = static fn(array $tickets): array => array_map(static fn(Ticket $ticket) => $ticket->getPrice(), $tickets);
        $queryCount = static function(callable $callback) use ($logger): int {
            $logger->messages = [];
            $callback();

            return $logger->getDbProfiling()[0];
        };

        $tickets = $query()->all();
        $queries = $queryCount(static fn() => $prices($tickets));
        $check($queries === 1, "Reading the price of every ticket in a list must take one query, got $queries.");
        $check($prices($tickets) === array_map(static fn($id) => $load((int)$id)->getPrice(), $ids), 'Tickets in a list must cost the same as on their own.');
        $check(array_count_values(array_map('strval', $prices($tickets))) === ['45' => 3, '72' => 3], 'The rule must apply to every ticket.');

        // As event pages read them
        $event = Event::find()->id($event->id)->siteId($site->id)->with(['tickets'])->one();
        $queries = $queryCount(static fn() => $prices($event->getTickets()->all()));
        $check($queries <= 1, "Reading the price of eager-loaded tickets must take one query, got $queries.");

        // Each ticket is still checked against its own base price. These two are missing theirs, or have an outdated one.
        $db = $app->getDb();
        $db->createCommand()->delete('{{%commerce_catalogpricing}}', ['purchasableId' => $ids[0], 'catalogPricingRuleId' => null])->execute();
        $db->createCommand()->update('{{%commerce_catalogpricing}}', ['price' => 40], ['purchasableId' => $ids[1], 'catalogPricingRuleId' => null])->execute();
        $tickets = $query()->all();
        $expected = array_map(static fn(Ticket $ticket, int $i) => $ticket->getType()->price * ($i < 2 ? 1 : 0.9), $tickets, array_keys($tickets));
        $check($prices($tickets) === $expected, 'Tickets without a current base price must cost the ticket type price, got ' . json_encode([$prices($tickets), $expected]) . '.');

        // A price change in the same request, with a list that's only been partly read
        $generate();
        $tickets = $query()->all();
        $check($tickets[0]->getPrice() === 45.0, 'The fixture needs the first ticket to cost 45.');
        $ticketType = TicketType::find()->id($tickets[0]->typeId)->siteId($site->id)->one();
        $ticketType->price = 60;
        $save($ticketType);
        $new = array_values(array_filter($query()->all(), static fn(Ticket $ticket) => $ticket->typeId === $ticketType->id));
        $check($prices($new) === [60.0, 60.0, 60.0], 'Until catalog prices are regenerated, tickets must cost the new ticket type price, got ' . json_encode($prices($new)) . '.');
        $db->createCommand()->update('{{%commerce_purchasables_stores}}', ['basePrice' => 60], ['purchasableId' => array_map(static fn(Ticket $ticket) => $ticket->id, $new)])->execute();
        $generate();
        $new = array_values(array_filter($query()->all(), static fn(Ticket $ticket) => $ticket->typeId === $ticketType->id));
        $check($prices($new) === [54.0, 54.0, 54.0], 'Tickets loaded after that must cost the rule’s new price, got ' . json_encode($prices($new)) . '.');
        $app->db->enableProfiling = false;
    });
} finally {
    $transaction->rollBack();
}

echo count($failures) ? 'FAILED ' . count($failures) . " case(s)\n" : "OK ($checks checks)\n";
exit(count($failures) ? 1 : 0);
