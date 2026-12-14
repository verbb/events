<?php
namespace verbb\events\migrations;

use verbb\events\services\EventTypes;

use Craft;
use craft\db\Migration;

class m261209_000003_event_type_card_views extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        $projectConfig = Craft::$app->getProjectConfig();

        // Project config that's already been through this migration elsewhere is applied as it is
        if (version_compare($projectConfig->get('plugins.events.schemaVersion', true) ?? '0', '1.2.3', '>=')) {
            return true;
        }

        // Craft 5.9 moved the thumbnail and card settings from each field to the field layout. Its migration updated every
        // layout in the database, but only finds project config layouts under a `fieldLayouts` key, which event types
        // don't use. Events aren't muted, so a database that has since lost the settings to the old config gets them back.
        foreach ($projectConfig->get(EventTypes::CONFIG_EVENTTYPES_KEY) ?? [] as $uid => $eventType) {
            $updated = false;

            foreach (['eventFieldLayouts', 'sessionFieldLayouts', 'ticketFieldLayouts'] as $key) {
                foreach ($eventType[$key] ?? [] as $layoutUid => $layout) {
                    if (is_array($layout) && $this->_updateLayout($layout)) {
                        $eventType[$key][$layoutUid] = $layout;
                        $updated = true;
                    }
                }
            }

            if ($updated) {
                $projectConfig->set(EventTypes::CONFIG_EVENTTYPES_KEY . '.' . $uid, $eventType, 'Update event type card views');
            }
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261209_000003_event_type_card_views cannot be reverted.\n";

        return false;
    }


    // Private Methods
    // =========================================================================

    private function _updateLayout(array &$layout): bool
    {
        $cardView = [];
        $thumbFieldKey = null;

        foreach ($layout['tabs'] ?? [] as $tabKey => $tab) {
            foreach ($tab['elements'] ?? [] as $elementKey => $element) {
                if (!isset($element['uid'])) {
                    continue;
                }

                if (!empty($element['includeInCards'])) {
                    $cardView[] = "layoutElement:{$element['uid']}";
                }

                if (!empty($element['providesThumbs'])) {
                    $thumbFieldKey = "layoutElement:{$element['uid']}";
                }

                unset($layout['tabs'][$tabKey]['elements'][$elementKey]['includeInCards'], $layout['tabs'][$tabKey]['elements'][$elementKey]['providesThumbs']);
            }
        }

        // Layouts without either setting have nothing to lose, and don't need saving again
        if (!$cardView && !$thumbFieldKey) {
            return false;
        }

        // As in Craft's migration, settings already on the layout win
        $layout['cardView'] = ($layout['cardView'] ?? null) ?: $cardView;
        $layout['thumbFieldKey'] = ($layout['thumbFieldKey'] ?? null) ?: $thumbFieldKey;

        return true;
    }
}
