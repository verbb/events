<?php

// Ticket line items and purchasable store rows must work on every Commerce release Events supports (5.0 and later).
// Commerce 5.3 added `Purchasable::getIsOutOfStockPurchasingAllowed()` and the `allowOutOfStockPurchases` store column.
// Run it against a disposable installation on the oldest supported Commerce release and on a current one.

use craft\commerce\Plugin as Commerce;
use craft\commerce\base\Purchasable;
use craft\commerce\elements\Order;
use craft\db\Query;
use craft\helpers\StringHelper;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\helpers\TicketPurchasableStoreSync;
use verbb\events\migrations\m260409_120000_ticket_purchasable_stores;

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

// Each case runs on its own so one fatal error doesn't hide the others.
$case = static function(string $name, callable $fn) use (&$failures): void {
    try {
        $fn();
        echo "PASS $name\n";
    } catch (Throwable $e) {
        $failures[] = $name;
        echo "FAIL $name: " . get_class($e) . ': ' . $e->getMessage() . "\n";
    }
};

$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'An explicitly named disposable database is required.');
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};

$commerce = Commerce::getInstance();
$outOfStockApi = method_exists(Purchasable::class, 'getIsOutOfStockPurchasingAllowed');
$storeColumns = $app->db->getTableSchema('{{%commerce_purchasables_stores}}', true)->getColumnNames();
$outOfStockColumn = in_array('allowOutOfStockPurchases', $storeColumns, true);
$storeIds = $commerce->getStores()->getAllStores()->map(fn($store) => (int)$store->id)->sort()->values()->all();
echo 'Craft ' . $app->getVersion() . ', Commerce ' . $commerce->getVersion() . ', PHP ' . PHP_VERSION . "\n";
echo 'getIsOutOfStockPurchasingAllowed(): ' . ($outOfStockApi ? 'yes' : 'no') . ', allowOutOfStockPurchases column: ' . ($outOfStockColumn ? 'yes' : 'no') . "\n";

$app->user->setIdentity(null);
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0];
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$newOrder = static fn() => new Order([
    'number' => StringHelper::UUID(), 'orderSiteId' => $siteId,
    'storeId' => $commerce->getStores()->getCurrentStore()->id,
]);
$storeRows = static fn(int $ticketId) => (new Query())
    ->from('{{%commerce_purchasables_stores}}')
    ->where(['purchasableId' => $ticketId])
    ->orderBy(['storeId' => SORT_ASC])
    ->all();
$transaction = $app->db->beginTransaction();

try {
    $event = new Event([
        'typeId' => $type->id, 'siteId' => $siteId,
        'title' => 'Commerce compatibility regression', 'postDate' => new DateTime('-2 days'),
    ]);
    $save($event);
    $save(new Session([
        'primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId,
        'startDate' => new DateTime('+1 month'), 'endDate' => new DateTime('+1 month +2 hours'),
    ]));
    $save(new TicketType([
        'primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId,
        'title' => 'Standard ticket', 'price' => 25, 'capacity' => 2,
    ]));
    $app->sites->setCurrentSite($siteId);
    $event->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->siteId($siteId)->status(null)->one();
    $check($ticket !== null && $ticket->getStock() === 2, 'The fixture ticket must exist with two tickets in stock.');

    $case('line item creation', function() use ($check, $commerce, $newOrder, $ticket): void {
        $lineItem = $commerce->getLineItems()->createLineItem($newOrder(), $ticket->id, [], 1);
        $check($lineItem->purchasableId === $ticket->id && $lineItem->qty === 1, 'A ticket line item must be created with its quantity.');
        $check((float)$lineItem->price === 25.0, 'A ticket line item must use the ticket price.');
        $check($lineItem->refresh(), 'Refreshing a ticket line item on an incomplete order must succeed.');
    });

    $case('line item quantity above stock', function() use ($check, $commerce, $newOrder, $ticket): void {
        $order = $newOrder();
        $lineItem = $commerce->getLineItems()->createLineItem($order, $ticket->id, [], 3);
        $check($lineItem->qty === 2, 'A ticket quantity above stock must be reduced to the remaining stock.');
        $notices = array_filter($order->getNotices(), fn($notice) => $notice->type === 'lineItemMaxStockReached');
        $check(count($notices) === 1, 'Reducing a ticket quantity must add one stock notice to the cart.');
    });

    $case('m260409 backfill of missing store rows', function() use ($app, $check, $outOfStockColumn, $storeIds, $storeRows, $ticket): void {
        $app->db->createCommand()->delete('{{%commerce_purchasables_stores}}', ['purchasableId' => $ticket->id])->execute();
        $check($storeRows($ticket->id) === [], 'The fixture ticket must start without store rows.');
        $check((new m260409_120000_ticket_purchasable_stores())->safeUp(), 'The migration must report success.');
        $rows = $storeRows($ticket->id);
        $check(array_map('intval', array_column($rows, 'storeId')) === $storeIds, 'The migration must add a store row for every store.');

        foreach ($rows as $row) {
            $check((float)$row['basePrice'] === 25.0, 'Backfilled store rows must use the ticket type price.');
            $check(!$row['inventoryTracked'], 'Backfilled store rows must not track Commerce inventory.');

            if ($outOfStockColumn) {
                $check((int)$row['allowOutOfStockPurchases'] === 0, 'Backfilled store rows must not allow out-of-stock purchases.');
            }
        }
    });

    $case('element sync of missing store rows', function() use ($app, $check, $outOfStockColumn, $storeIds, $storeRows, $ticket): void {
        $app->db->createCommand()->delete('{{%commerce_purchasables_stores}}', ['purchasableId' => $ticket->id])->execute();
        TicketPurchasableStoreSync::syncTicketToAllStores($ticket);
        $rows = $storeRows($ticket->id);
        $check(array_map('intval', array_column($rows, 'storeId')) === $storeIds, 'Syncing a ticket must add a store row for every store.');

        foreach ($rows as $row) {
            $check((float)$row['basePrice'] === 25.0, 'Synced store rows must use the ticket price.');

            if ($outOfStockColumn) {
                $check((int)$row['allowOutOfStockPurchases'] === (int)$ticket->allowOutOfStockPurchases, 'Synced store rows must copy the ticket out-of-stock setting.');
            }
        }
    });
} finally {
    $transaction->rollBack();
}

if ($failures) {
    // Output has already started, so report through the exit code rather than Craft's web error handler.
    echo count($failures) . ' case(s) failed: ' . implode(', ', $failures) . " ($checks checks passed).\n";
    exit(1);
}

echo "Commerce compatibility regression passed ($checks checks).\n";
