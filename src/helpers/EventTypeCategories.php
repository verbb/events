<?php
namespace verbb\events\helpers;

use verbb\events\Events;

use Craft;
use craft\db\Query;

use craft\commerce\db\Table as CommerceTable;

/**
 * Event types keep their Commerce tax and shipping categories as database IDs, which differ between environments.
 * Project config carries each category's handle beside its ID, so applying it resolves the handle to this
 * environment's category. Config written before the handles were added still applies by ID.
 *
 * Categories are read straight from Commerce's tables, so this works while Commerce is disabled.
 */
final class EventTypeCategories
{
    // Static Methods
    // =========================================================================

    public static function getTaxCategoryHandle(?int $id): ?string
    {
        if (!$id || !self::_tableExists(CommerceTable::TAXCATEGORIES)) {
            return null;
        }

        return self::_handleById(CommerceTable::TAXCATEGORIES, $id);
    }

    public static function getShippingCategoryHandle(?int $id): ?string
    {
        if (!$id || !self::_tableExists(CommerceTable::SHIPPINGCATEGORIES)) {
            return null;
        }

        return self::_handleById(CommerceTable::SHIPPINGCATEGORIES, $id);
    }

    public static function getTaxCategoryIdFromConfig(array $config): ?int
    {
        return self::_idFromConfig($config, 'taxCategory', CommerceTable::TAXCATEGORIES);
    }

    public static function getShippingCategoryIdFromConfig(array $config): ?int
    {
        return self::_idFromConfig($config, 'shippingCategory', CommerceTable::SHIPPINGCATEGORIES);
    }

    private static function _idFromConfig(array $config, string $key, string $table): ?int
    {
        $id = !empty($config[$key . 'Id']) ? (int)$config[$key . 'Id'] : null;
        $handle = $config[$key . 'Handle'] ?? null;

        // Without Commerce's tables there's nothing to resolve against, so keep the ID as before
        if (!self::_tableExists($table)) {
            return $id;
        }

        $params = [
            'kind' => $key === 'taxCategory' ? 'tax' : 'shipping',
            'handle' => $handle,
            'id' => $id,
            'eventType' => $config['handle'] ?? $config['name'] ?? '',
        ];

        if ($handle) {
            // The ID is exact on this environment, or on a copy of it, as long as it still has the handle. Shipping
            // category handles repeat across stores, so this keeps a category from a store other than the primary one.
            if ($id && self::_handleById($table, $id) === $handle) {
                return $id;
            }

            // A handle is what matches between environments
            $query = (new Query())
                ->select(['category.id'])
                ->from(['category' => $table])
                ->where(['category.handle' => $handle, 'category.dateDeleted' => null]);

            // Shipping category handles are only unique within a store. The event type's setting lists the primary
            // store's categories, so look there first.
            if ($table === CommerceTable::SHIPPINGCATEGORIES) {
                $query
                    ->leftJoin(['stores' => CommerceTable::STORES], '[[stores.id]] = [[category.storeId]]')
                    ->orderBy(['stores.primary' => SORT_DESC, 'stores.sortOrder' => SORT_ASC, 'category.id' => SORT_ASC]);
            }

            $resolvedId = $query->scalar();

            if ($resolvedId) {
                return (int)$resolvedId;
            }

            // No category has the handle here, for example after it was renamed, so fall back to the ID
            if ($id && self::_idExists($table, $id)) {
                Events::warning('No Commerce {kind} category has the handle “{handle}” for the “{eventType}” event type, so it keeps the {kind} category with the ID {id}.', $params);

                return $id;
            }

            Events::warning('No Commerce {kind} category has the handle “{handle}” for the “{eventType}” event type, so its tickets will use the default {kind} category.', $params);

            return null;
        }

        // Older config only has the ID. Keep it when it exists here, as a missing one would fail the apply.
        if ($id && !self::_idExists($table, $id)) {
            Events::warning('No Commerce {kind} category has the ID {id} for the “{eventType}” event type, so its tickets will use the default {kind} category.', $params);

            return null;
        }

        return $id;
    }

    private static function _handleById(string $table, int $id): ?string
    {
        $handle = (new Query())
            ->select(['handle'])
            ->from($table)
            ->where(['id' => $id, 'dateDeleted' => null])
            ->scalar();

        return $handle ?: null;
    }

    private static function _idExists(string $table, int $id): bool
    {
        return (new Query())->from($table)->where(['id' => $id])->exists();
    }

    private static function _tableExists(string $table): bool
    {
        return Craft::$app->getDb()->tableExists($table);
    }
}
