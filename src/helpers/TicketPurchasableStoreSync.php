<?php
namespace verbb\events\helpers;

use Craft;
use craft\db\Query;
use craft\helpers\Db;
use craft\commerce\Plugin as Commerce;
use craft\commerce\records\PurchasableStore as PurchasableStoreRecord;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\jobs\QueueTicketCatalogPricing;

use yii\db\Expression;

use Throwable;

final class TicketPurchasableStoreSync
{
    // Constants
    // =========================================================================

    private const CHUNK_SIZE = 5000;


    // Static Methods
    // =========================================================================

    public static function syncTicketToAllStores(Ticket $ticket): void
    {
        if (!$ticket->id || $ticket->getIsDraft() || $ticket->getIsRevision()) {
            return;
        }

        if (!Craft::$app->getDb()->tableExists('{{%commerce_purchasables_stores}}')) {
            return;
        }

        $stores = Commerce::getInstance()->getStores()->getAllStores();

        if ($stores->isEmpty()) {
            return;
        }

        $template = PurchasableStoreRecord::find()
            ->where(['purchasableId' => $ticket->id])
            ->orderBy(['storeId' => SORT_ASC])
            ->one();

        foreach ($stores as $store) {
            $existing = PurchasableStoreRecord::findOne([
                'purchasableId' => $ticket->id,
                'storeId' => $store->id,
            ]);

            if ($existing) {
                continue;
            }

            $record = new PurchasableStoreRecord();
            $record->purchasableId = $ticket->id;
            $record->storeId = $store->id;

            if ($template) {
                $skip = ['id', 'purchasableId', 'storeId', 'shippingCategoryId', 'dateCreated', 'dateUpdated', 'uid'];
                $record->setAttributes($template->getAttributes(null, $skip), false);
                $record->shippingCategoryId = self::shippingCategoryIdForStore($ticket, $store->id);
            } else {
                self::populateRecordFromTicket($record, $ticket, $store->id);
            }

            try {
                $record->save(false);
            } catch (Throwable $e) {
                Craft::error(
                    'Failed saving commerce_purchasables_stores for ticket ' . $ticket->id . ', store ' . $store->id . ': ' . $e->getMessage(),
                    __METHOD__
                );
            }
        }
    }

    /**
     * Gives existing tickets their rows in a store that was just added, and queues their catalog pricing there. Without
     * one, Commerce skips a ticket when it works out catalog prices. Rows are copied from each ticket's first store in
     * bulk, as saving every ticket would take too long.
     */
    public static function syncAllTicketsToNewStore(int $storeId): void
    {
        $table = PurchasableStoreRecord::tableName();

        // Tickets in the trash are included, as restoring one doesn't add its rows
        $missing = (new Query())
            ->select(['tickets.id'])
            ->from(['tickets' => '{{%events_tickets}}'])
            ->where(['not', ['exists', (new Query())
                ->from(['stores' => $table])
                ->where('[[stores.purchasableId]] = [[tickets.id]]')
                ->andWhere(['stores.storeId' => $storeId]),
            ]])
            ->orderBy(['tickets.id' => SORT_ASC])
            ->limit(self::CHUNK_SIZE);

        $lastId = 0;

        // Look again for each chunk, as a ticket that's saved in the meantime gets its own row
        while ($ticketIds = (clone $missing)->andWhere(['>', 'tickets.id', $lastId])->column()) {
            $lastId = (int)end($ticketIds);

            // Indexed by ticket, so the first store's row is kept
            $rows = (new Query())
                ->from($table)
                ->where(['purchasableId' => $ticketIds])
                ->orderBy(['storeId' => SORT_DESC])
                ->indexBy('purchasableId')
                ->all();

            if (!$rows) {
                continue;
            }

            // Shipping categories belong to a store, so a new one can't have the event type's
            $values = [
                'storeId' => $storeId,
                'shippingCategoryId' => self::shippingCategoryIdForStoreId(null, $storeId),
            ];

            foreach ($rows as $ticketId => $row) {
                $rows[$ticketId] = array_merge(array_diff_key($row, array_flip(['id', 'dateCreated', 'dateUpdated', 'uid'])), $values);
            }

            // Together, so tickets never have rows without their catalog pricing being queued
            Craft::$app->getDb()->transaction(static function() use ($table, $rows, $storeId): void {
                Db::batchInsert($table, array_keys(reset($rows)), array_map('array_values', $rows));

                Craft::$app->getQueue()->push(new QueueTicketCatalogPricing(['ticketIdsByStore' => [$storeId => array_keys($rows)]]));
            });
        }
    }

    public static function syncTicketIdToAllStores(int $ticketId): void
    {
        if (!$ticketId) {
            return;
        }

        if (!Craft::$app->getDb()->tableExists('{{%commerce_purchasables_stores}}')) {
            return;
        }

        $stores = Commerce::getInstance()->getStores()->getAllStores();

        if ($stores->isEmpty()) {
            return;
        }

        $ticketData = self::ticketDataById($ticketId);

        if (!$ticketData) {
            return;
        }

        $template = PurchasableStoreRecord::find()
            ->where(['purchasableId' => $ticketId])
            ->orderBy(['storeId' => SORT_ASC])
            ->one();

        foreach ($stores as $store) {
            $existing = PurchasableStoreRecord::findOne([
                'purchasableId' => $ticketId,
                'storeId' => $store->id,
            ]);

            if ($existing) {
                continue;
            }

            $record = new PurchasableStoreRecord();
            $record->purchasableId = $ticketId;
            $record->storeId = $store->id;

            if ($template) {
                $skip = ['id', 'purchasableId', 'storeId', 'shippingCategoryId', 'dateCreated', 'dateUpdated', 'uid'];
                $record->setAttributes($template->getAttributes(null, $skip), false);
                $record->shippingCategoryId = self::shippingCategoryIdForStoreId($ticketData['shippingCategoryId'] ?? null, $store->id);
            } else {
                self::populateRecordFromTicketData($record, $ticketData, $store->id);
            }

            try {
                $record->save(false);
            } catch (Throwable $e) {
                Craft::error(
                    'Failed saving commerce_purchasables_stores for ticket ' . $ticketId . ', store ' . $store->id . ': ' . $e->getMessage(),
                    __METHOD__
                );
            }
        }
    }

    /**
     * Commerce also keeps its own copy of whether each ticket is promotable, which promotional catalog pricing rules
     * read. Bring it in line when a ticket type changes, and regenerate the tickets' catalog prices.
     */
    public static function syncTicketTypePromotable(TicketType $ticketType): void
    {
        if (!$ticketType->id || !Commerce::getInstance()) {
            return;
        }

        self::_syncStalePromotable(['tickets.typeId' => $ticketType->id], true);
    }

    /**
     * Does the same for an event's tickets, for those created while the setting was changing.
     */
    public static function syncEventTicketPromotable(int $eventId): void
    {
        if (Commerce::getInstance()) {
            self::_syncStalePromotable(['tickets.eventId' => $eventId], true);
        }
    }

    /**
     * Does the same for every ticket, for sites whose rows went stale before ticket type saves kept them in step. Returns
     * the corrected ticket IDs by store ID, and leaves queueing their catalog pricing to the caller.
     */
    public static function syncAllTicketTypePromotable(): array
    {
        return Commerce::getInstance() ? self::_syncStalePromotable([], false) : [];
    }

    /**
     * Tickets read their price live from their ticket type, but Commerce keeps its own copy in each store's
     * purchasable row, which its `price` query param and catalog pricing rules read. Existing tickets aren't
     * re-saved when their type changes, so bring those rows in line and regenerate the tickets' catalog prices.
     */
    public static function syncTicketTypePrice(TicketType $ticketType): void
    {
        if (!$ticketType->id || !Commerce::getInstance()) {
            return;
        }

        $price = (float)($ticketType->price ?? 0);

        $rows = (new Query())
            ->select(['stores.purchasableId', 'stores.storeId', 'stores.basePrice'])
            ->from(['stores' => PurchasableStoreRecord::tableName()])
            ->innerJoin(['tickets' => '{{%events_tickets}}'], '[[tickets.id]] = [[stores.purchasableId]]')
            ->where(['tickets.typeId' => $ticketType->id])
            ->all();

        foreach ($rows as $key => $row) {
            $rows[$key]['price'] = $price;
        }

        self::_syncStalePrices($rows, true);
    }

    /**
     * Brings an event's tickets in line with their ticket types' prices, for tickets created while a price was changing.
     */
    public static function syncEventTicketPrices(int $eventId): void
    {
        if (!Commerce::getInstance()) {
            return;
        }

        self::_syncStalePrices(self::_stalePricesQuery()->andWhere(['tickets.eventId' => $eventId])->all(), true);
    }

    /**
     * Brings every ticket's store rows in line with its ticket type's price, for sites whose rows went stale before
     * ticket type saves kept them in step. Returns the corrected ticket IDs by store ID, and leaves queueing their
     * catalog pricing to the caller.
     */
    public static function syncAllTicketTypePrices(): array
    {
        if (!Commerce::getInstance()) {
            return [];
        }

        return self::_syncStalePrices(self::_stalePricesQuery()->all(), false);
    }

    /**
     * Queues Commerce's catalog pricing job for tickets in one store, in chunks.
     */
    public static function queueCatalogPricing(array $ticketIds, int $storeId): void
    {
        foreach (array_chunk($ticketIds, self::CHUNK_SIZE) as $chunk) {
            Commerce::getInstance()->getCatalogPricing()->createCatalogPricingJob([
                'purchasableIds' => $chunk,
                'storeId' => $storeId,
            ]);
        }
    }

    private static function _syncStalePromotable(array $condition, bool $queueCatalogPricing): array
    {
        // The Events 2 upgrade saves ticket types before a later migration adds this column
        if (!Craft::$app->getDb()->columnExists('{{%events_ticket_types}}', 'promotable')) {
            return [];
        }

        // Only the stale rows
        $rows = (new Query())
            ->select(['stores.purchasableId', 'stores.storeId', 'ticketTypes.promotable'])
            ->from(['stores' => PurchasableStoreRecord::tableName()])
            ->innerJoin(['tickets' => '{{%events_tickets}}'], '[[tickets.id]] = [[stores.purchasableId]]')
            ->innerJoin(['ticketTypes' => '{{%events_ticket_types}}'], '[[ticketTypes.id]] = [[tickets.typeId]]')
            ->where(['not', ['stores.promotable' => new Expression('[[ticketTypes.promotable]]')]])
            ->andWhere($condition)
            ->all();

        $staleIds = [];

        foreach ($rows as $row) {
            $staleIds[(int)$row['storeId']][(int)$row['promotable']][] = (int)$row['purchasableId'];
        }

        $ticketIdsByStore = [];

        foreach ($staleIds as $storeId => $idsByPromotable) {
            foreach ($idsByPromotable as $promotable => $ticketIds) {
                foreach (array_chunk($ticketIds, self::CHUNK_SIZE) as $chunk) {
                    Db::update(PurchasableStoreRecord::tableName(), ['promotable' => (bool)$promotable], [
                        'purchasableId' => $chunk,
                        'storeId' => $storeId,
                    ]);
                }
            }

            $ticketIdsByStore[$storeId] = array_merge(...$idsByPromotable);

            if ($queueCatalogPricing) {
                self::queueCatalogPricing($ticketIdsByStore[$storeId], $storeId);
            }
        }

        return $ticketIdsByStore;
    }

    private static function populateRecordFromTicket(PurchasableStoreRecord $record, Ticket $ticket, int $storeId): void
    {
        $record->basePrice = (float)($ticket->basePrice ?? $ticket->getBasePrice());
        $record->basePromotionalPrice = $ticket->basePromotionalPrice;

        try {
            $record->stock = Commerce::getInstance()->getInventory()->getInventoryLevelsForPurchasable($ticket)->sum('availableTotal');
        } catch (Throwable) {
            $record->stock = null;
        }

        $record->inventoryTracked = Ticket::hasInventory() ? $ticket->inventoryTracked : false;

        // Commerce 5.3 added out-of-stock purchasing, so older stores have no column for it.
        if ($record->hasAttribute('allowOutOfStockPurchases')) {
            $record->allowOutOfStockPurchases = $ticket->allowOutOfStockPurchases;
        }

        $record->minQty = $ticket->minQty;
        $record->maxQty = $ticket->maxQty;
        $record->promotable = $ticket->promotable;
        $record->availableForPurchase = $ticket->availableForPurchase;
        $record->freeShipping = $ticket->freeShipping;
        $record->shippingCategoryId = self::shippingCategoryIdForStore($ticket, $storeId);

        if ($record->hasAttribute('hasUnlimitedStock')) {
            $record->hasUnlimitedStock = false;
        }
    }

    private static function populateRecordFromTicketData(PurchasableStoreRecord $record, array $ticketData, int $storeId): void
    {
        $record->basePrice = (float)($ticketData['price'] ?? 0);
        $record->basePromotionalPrice = null;
        $record->stock = null;
        $record->inventoryTracked = Ticket::hasInventory();

        // Commerce 5.3 added out-of-stock purchasing, so older stores have no column for it.
        if ($record->hasAttribute('allowOutOfStockPurchases')) {
            $record->allowOutOfStockPurchases = false;
        }

        $record->minQty = $ticketData['minQty'] !== null ? (int)$ticketData['minQty'] : null;
        $record->maxQty = $ticketData['maxQty'] !== null ? (int)$ticketData['maxQty'] : null;
        $record->promotable = (bool)($ticketData['promotable'] ?? true);
        $record->availableForPurchase = true;
        $record->freeShipping = true;
        $record->shippingCategoryId = self::shippingCategoryIdForStoreId($ticketData['shippingCategoryId'] ?? null, $storeId);

        if ($record->hasAttribute('hasUnlimitedStock')) {
            $record->hasUnlimitedStock = false;
        }
    }

    private static function shippingCategoryIdForStore(Ticket $ticket, int $storeId): int
    {
        return self::shippingCategoryIdForStoreId($ticket->getEvent()?->getType()?->shippingCategoryId ?? null, $storeId);
    }

    private static function shippingCategoryIdForStoreId(?int $preferredId, int $storeId): int
    {
        $shippingCategories = Commerce::getInstance()->getShippingCategories();

        if ($preferredId && ($category = $shippingCategories->getShippingCategoryById($preferredId))) {
            $forStore = $shippingCategories->getAllShippingCategories($storeId)->all();
            $ids = array_map(fn($c) => $c->id, $forStore);

            if (in_array($preferredId, $ids, true)) {
                return $preferredId;
            }
        }

        $default = $shippingCategories->getDefaultShippingCategory($storeId);

        if ($default) {
            return $default->id;
        }

        $forStore = $shippingCategories->getAllShippingCategories($storeId)->all();

        if (!empty($forStore)) {
            return reset($forStore)->id;
        }

        $all = $shippingCategories->getAllShippingCategories()->all();
        $fallback = reset($all);

        if ($fallback) {
            return $fallback->id;
        }

        throw new \RuntimeException('Unable to resolve a Commerce shipping category for store ' . $storeId);
    }

    private static function ticketDataById(int $ticketId): ?array
    {
        $ticketData = (new Query())
            ->select([
                'price' => 'ticketTypes.price',
                'minQty' => 'ticketTypes.minQty',
                'maxQty' => 'ticketTypes.maxQty',
                'promotable' => 'ticketTypes.promotable',
                'shippingCategoryId' => 'eventTypes.shippingCategoryId',
            ])
            ->from(['tickets' => '{{%events_tickets}}'])
            ->leftJoin(['ticketTypes' => '{{%events_ticket_types}}'], '[[ticketTypes.id]] = [[tickets.typeId]]')
            ->leftJoin(['events' => '{{%events_events}}'], '[[events.id]] = [[tickets.eventId]]')
            ->leftJoin(['eventTypes' => '{{%events_event_types}}'], '[[eventTypes.id]] = [[events.typeId]]')
            ->where(['tickets.id' => $ticketId])
            ->one();

        return $ticketData ?: null;
    }

    private static function _stalePricesQuery(): Query
    {
        // Only the stale rows. Both columns are decimal(14,4), so the comparison is exact.
        return (new Query())
            ->select(['stores.purchasableId', 'stores.storeId', 'stores.basePrice', 'ticketTypes.price'])
            ->from(['stores' => PurchasableStoreRecord::tableName()])
            ->innerJoin(['tickets' => '{{%events_tickets}}'], '[[tickets.id]] = [[stores.purchasableId]]')
            ->innerJoin(['ticketTypes' => '{{%events_ticket_types}}'], '[[ticketTypes.id]] = [[tickets.typeId]]')
            ->where(['or',
                ['stores.basePrice' => null],
                ['not', ['stores.basePrice' => new Expression('COALESCE([[ticketTypes.price]], 0)')]],
            ]);
    }

    private static function _syncStalePrices(array $rows, bool $queueCatalogPricing): array
    {
        // Compare at the column's precision so an unchanged price does no work.
        $staleIds = [];

        foreach ($rows as $row) {
            $price = round((float)($row['price'] ?? 0), 4);

            if ($row['basePrice'] === null || round((float)$row['basePrice'], 4) !== $price) {
                $staleIds[(int)$row['storeId']][(string)$price][] = (int)$row['purchasableId'];
            }
        }

        // Updates by store and price, then catalog pricing per store, as Commerce queues after saving a purchasable.
        // Chunked to stay well inside PostgreSQL's limit on bound parameters.
        $ticketIdsByStore = [];

        foreach ($staleIds as $storeId => $idsByPrice) {
            $ticketIdsByStore[$storeId] = [];

            foreach ($idsByPrice as $price => $ticketIds) {
                foreach (array_chunk($ticketIds, self::CHUNK_SIZE) as $chunk) {
                    Db::update(PurchasableStoreRecord::tableName(), ['basePrice' => (float)$price], [
                        'purchasableId' => $chunk,
                        'storeId' => $storeId,
                    ]);
                }

                $ticketIdsByStore[$storeId] = array_merge($ticketIdsByStore[$storeId], $ticketIds);
            }

            if ($queueCatalogPricing) {
                self::queueCatalogPricing($ticketIdsByStore[$storeId], $storeId);
            }
        }

        return $ticketIdsByStore;
    }
}
