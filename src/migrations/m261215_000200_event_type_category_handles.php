<?php
namespace verbb\events\migrations;

use verbb\events\helpers\EventTypeCategories;
use verbb\events\services\EventTypes;

use Craft;
use craft\db\Migration;

class m261215_000200_event_type_category_handles extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        $projectConfig = Craft::$app->getProjectConfig();

        // Project config that's already been through this migration elsewhere is applied as it is
        if (version_compare($projectConfig->get('plugins.events.schemaVersion', true) ?? '0', '1.2.5', '>=')) {
            return true;
        }

        // Event types store their tax and shipping categories as database IDs, which differ between environments. Add
        // each category's handle beside its ID, read from this environment, so the next deploy can match it by handle.
        foreach ($projectConfig->get(EventTypes::CONFIG_EVENTTYPES_KEY) ?? [] as $uid => $eventType) {
            if (!is_array($eventType)) {
                continue;
            }

            $handles = array_filter([
                'taxCategoryHandle' => EventTypeCategories::getTaxCategoryHandle(!empty($eventType['taxCategoryId']) ? (int)$eventType['taxCategoryId'] : null),
                'shippingCategoryHandle' => EventTypeCategories::getShippingCategoryHandle(!empty($eventType['shippingCategoryId']) ? (int)$eventType['shippingCategoryId'] : null),
            ]);

            // Event types without categories, or already carrying these handles, are left alone
            if (!$handles || array_intersect_key($eventType, $handles) == $handles) {
                continue;
            }

            $projectConfig->set(EventTypes::CONFIG_EVENTTYPES_KEY . '.' . $uid, array_merge($eventType, $handles), 'Add event type tax and shipping category handles');
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261215_000200_event_type_category_handles cannot be reverted.\n";

        return false;
    }
}
