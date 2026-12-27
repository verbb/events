<?php

use craft\commerce\db\Table as CommerceTable;
use craft\commerce\models\Discount;
use craft\commerce\models\Sale;
use craft\commerce\Plugin as Commerce;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\Json;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\LegacyTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\migrations\m240921_000000_events3;
use verbb\events\migrations\m261227_000100_list_ticket_promotions;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// The Events 2 upgrade gives tickets new IDs, and must move Commerce discounts and sales limited to the old ones. Sites that
// upgraded before it did that must only be told which ones they are, as moving them changes prices. Fixtures roll back.
$appPath = getenv('VERBB_TEST_APP');
$database = getenv('VERBB_TEST_DISPOSABLE_DATABASE');

if (!$appPath || !$database) {
    throw new RuntimeException('Set VERBB_TEST_APP and VERBB_TEST_DISPOSABLE_DATABASE to a disposable Craft installation.');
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
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'The connected database must match the explicitly named disposable database.');

$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$commerce = Commerce::getInstance();
$storeId = $commerce->getStores()->getPrimaryStore()->id;
$siteId = $app->sites->getPrimarySite()->id;
$app->user->setIdentity(User::find()->admin()->status(null)->one());
// Project config changes stay in memory: this script never ends a request, and the database rows roll back.
$app->projectConfig->writeYamlAutomatically = false;
$logger = Yii::getLogger();
$logger->flushInterval = PHP_INT_MAX;

$add = static function(string $table, string $column, int $id, array $purchasableIds): void {
    foreach ($purchasableIds as $purchasableId) {
        Db::insert($table, [$column => $id, 'purchasableId' => $purchasableId, 'purchasableType' => Ticket::class]);
    }
};
$discount = static function(string $name, ?array $purchasableIds) use ($commerce, $storeId, $check, $add): int {
    $model = new Discount(['storeId' => $storeId, 'name' => $name, 'percentDiscount' => -0.1, 'allPurchasables' => $purchasableIds === null, 'allCategories' => true, 'enabled' => true]);
    $check($commerce->getDiscounts()->saveDiscount($model), 'The discount can be saved: ' . json_encode($model->getErrors()));

    if ($purchasableIds !== null) {
        $add(CommerceTable::DISCOUNT_PURCHASABLES, 'discountId', $model->id, $purchasableIds);
        // Commerce 5's own update stores these as strings
        Db::update(CommerceTable::DISCOUNTS, ['purchasableIds' => Json::encode(array_map('strval', $purchasableIds))], ['id' => $model->id]);
    }

    return $model->id;
};
$sale = static function(string $name, array $purchasableIds) use ($commerce, $check, $add): int {
    $model = new Sale(['name' => $name, 'apply' => 'byPercent', 'applyAmount' => -0.2, 'allGroups' => true, 'allPurchasables' => false, 'allCategories' => true, 'enabled' => true]);
    $check($commerce->getSales()->saveSale($model), 'The sale can be saved: ' . json_encode($model->getErrors()));
    $add(CommerceTable::SALE_PURCHASABLES, 'saleId', $model->id, $purchasableIds);

    return $model->id;
};
$sorted = static function(array $ids): array {
    $ids = array_map('intval', $ids);
    sort($ids);

    return $ids;
};
$discountIds = static fn(int $id): array => $sorted((new Query())->select('purchasableId')->from(CommerceTable::DISCOUNT_PURCHASABLES)->where(['discountId' => $id])->column());
$storedIds = static fn(int $id): array => $sorted(Json::decode((new Query())->select('purchasableIds')->from(CommerceTable::DISCOUNTS)->where(['id' => $id])->scalar()));
$saleIds = static fn(int $id): array => $sorted((new Query())->select('purchasableId')->from(CommerceTable::SALE_PURCHASABLES)->where(['saleId' => $id])->column());
$state = static fn(): array => array_map(static fn(string $table) => (new Query())->from($table)->orderBy(['id' => SORT_ASC])->all(), [CommerceTable::DISCOUNTS, CommerceTable::DISCOUNT_PURCHASABLES, CommerceTable::SALES, CommerceTable::SALE_PURCHASABLES]);

// Runs the migration, and returns what it prints and logs
$list = static function() use ($check, $logger): array {
    $logger->messages = [];
    ob_start();
    $result = (new m261227_000100_list_ticket_promotions())->safeUp();
    $printed = ob_get_clean();
    $check($result, 'The migration runs.');

    return [$printed, implode("\n", array_map(static fn(array $message) => is_string($message[0]) ? $message[0] : '', array_filter($logger->messages, static fn(array $message) => str_contains((string)$message[2], 'm261227_000100'))))];
};

$transaction = $app->db->beginTransaction();

try {
    $handle = 'promotions' . random_int(1000, 999999);
    $type = new EventType(['name' => $handle, 'handle' => $handle]);
    $type->setSiteSettings([$siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false])]);
    $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The event type can be saved: ' . json_encode($type->getErrors()));
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $handle, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+1 month'), 'endDate' => new DateTime('+1 month +2 hours')]));

    foreach (range(1, 6) as $number) {
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => "Type $number", 'price' => 10]));
    }

    $event->updateTickets();
    // Three from Events 2, one of which is in the trash, the new tickets the first two became, and an unrelated one. The new ones
    // don't say which they came from, as events that weren't live when a site upgraded got their tickets later.
    [$old, $otherOld, $trashed, $new, $otherNew, $unrelated] = array_map('intval', Ticket::find()->eventId($event->id)->status(null)->orderBy(['elements.id' => SORT_ASC])->ids());
    Db::update(Table::ELEMENTS, ['type' => LegacyTicket::class], ['id' => [$old, $otherOld, $trashed]]);
    Db::update(Table::ELEMENTS, ['dateDeleted' => Db::prepareDateForDb(new DateTime())], ['id' => $trashed]);

    $one = $discount("$handle one", [$old]);
    $several = $discount("$handle several", [$old, $otherOld, $trashed, $unrelated]);
    $none = $discount("$handle none", [$trashed, $unrelated]);
    $all = $discount("$handle all", null);
    $oneSale = $sale("$handle one sale", [$old]);
    $severalSale = $sale("$handle several sale", [$otherOld, $unrelated]);
    $noneSale = $sale("$handle none sale", [$unrelated]);
    $row = static fn(int $id): array => (new Query())->from(CommerceTable::DISCOUNTS)->where(['id' => $id])->one();
    $untouched = [$row($none), $row($all)];

    // A site that's already upgraded
    $before = $state();
    [$printed, $logged] = $list();
    $check($state() === $before, 'Updating a site that’s already upgraded doesn’t change its discounts and sales.');

    foreach (['printed' => $printed, 'logged' => $logged] as $how => $text) {
        foreach (["$handle one”" => $one, "$handle several”" => $several, "$handle one sale”" => $oneSale, "$handle several sale”" => $severalSale] as $name => $id) {
            $check(substr_count($text, "“$name (ID $id)") === 1, "The ones for Events 2 tickets are $how once: $text");
        }

        $check(!str_contains($text, "$handle none") && !str_contains($text, "$handle all"), "The others aren’t $how: $text");
    }

    // A new upgrade
    (new ReflectionMethod(m240921_000000_events3::class, '_updatePromotions'))->invoke(new m240921_000000_events3(['compact' => true]), [$old => $new, $otherOld => $otherNew]);
    $check($discountIds($one) === [$new] && $storedIds($one) === [$new], 'A discount follows its ticket, in both places Commerce keeps it.');
    $check($discountIds($several) === $sorted([$new, $otherNew, $trashed, $unrelated]) && $storedIds($several) === $discountIds($several), 'Only a discount’s upgraded tickets change.');
    $check([$row($none), $row($all)] === $untouched && $discountIds($none) === [$trashed, $unrelated], 'Discounts without an upgraded ticket don’t change.');
    $check($saleIds($oneSale) === [$new] && $saleIds($severalSale) === [$otherNew, $unrelated] && $saleIds($noneSale) === [$unrelated], 'Sales follow their tickets too.');

    $before = $state();
    [$printed, $logged] = $list();
    $check(!str_contains($printed . $logged, $handle) && $state() === $before, "A new upgrade has nothing to list: $printed");
} finally {
    $transaction->rollBack();
}

echo "Passed $checks upgraded ticket promotion checks on PHP " . PHP_VERSION . ".\n";
