<?php
namespace verbb\events\migrations;

use Craft;
use craft\db\Migration;

class m261215_120000_stop_sales_when_sessions_end extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        $projectConfig = Craft::$app->getProjectConfig();

        // Don't make the change again when project config from an environment that already ran this is applied
        $schemaVersion = (string)$projectConfig->get('plugins.events.schemaVersion', true);

        if (version_compare($schemaVersion, '1.2.5', '>=')) {
            return true;
        }

        // New installs stop selling tickets once their session has ended. Existing sites keep selling them, as before,
        // until the setting is turned on.
        $path = 'plugins.events.settings.stopSalesWhenSessionsEnd';

        if ($projectConfig->get($path) === null) {
            $projectConfig->set($path, false, 'Keep selling tickets for ended sessions on existing Events sites');
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261215_120000_stop_sales_when_sessions_end cannot be reverted.\n";

        return false;
    }
}
