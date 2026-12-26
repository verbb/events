<?php

use craft\helpers\ProjectConfig as ProjectConfigHelper;
use verbb\events\Events;
use verbb\events\models\Settings;

// Clearing Release Capacity Order Statuses in the control panel turns automatic cancellation off. Craft leaves empty arrays
// out of project config, so an empty list has to be stored as something else to not bring the default statuses back.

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

require $appPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';

$checks = 0;
$check = static function(bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'An explicitly named disposable database is required.');
$check(!is_file($app->path->getConfigPath() . '/events.php'), 'The installation has no plugin config file.');
$app->projectConfig->writeYamlAutomatically = false;
$defaults = (new Settings())->releaseCapacityOrderStatusHandles;
$transaction = $app->db->beginTransaction();

// Saves settings as the settings page does, and returns the statuses the next request would load from project config
$save = static function(array $settings) use ($app, $check): array {
    $check($app->plugins->savePluginSettings(Events::$plugin, $settings), 'The settings can be saved.');
    $loaded = new Settings();
    $loaded->setAttributes(ProjectConfigHelper::unpackAssociativeArrays($app->projectConfig->get('plugins.events.settings') ?? []), false);

    return $loaded->releaseCapacityOrderStatusHandles;
};

try {
    $check($defaults !== [], 'The setting has default statuses.');
    $check($save(['pluginName' => 'Events']) === $defaults, 'The default statuses are used until the setting is saved.');

    foreach (['refunded' => ['refunded'], 'refunded, cancelled' => ['refunded', 'cancelled']] as $value => $expected) {
        $statuses = $save(['releaseCapacityOrderStatusHandles' => $value]);
        $check($statuses === $expected, "“{$value}” is kept, got " . json_encode($statuses) . '.');
    }

    $statuses = $save(['releaseCapacityOrderStatusHandles' => '']);
    $check($statuses === [], 'A cleared field stays empty, got ' . json_encode($statuses) . '.');
    $check(Events::$plugin->getSettings()->releaseCapacityOrderStatusHandles === [], 'It’s also empty for the rest of the request.');
    $statuses = $save(['releaseCapacityOrderStatusHandles' => []]);
    $check($statuses === [], 'An empty array saved by code stays empty, got ' . json_encode($statuses) . '.');
    $statuses = $save(['releaseCapacityOrderStatusHandles' => '', 'pluginName' => 'Tickets']);
    $check($statuses === [], 'It stays empty when saved with other settings, got ' . json_encode($statuses) . '.');
    $statuses = $save(['releaseCapacityOrderStatusHandles' => 'cancelled']);
    $check($statuses === ['cancelled'], 'A status can be added again, got ' . json_encode($statuses) . '.');
} finally {
    $transaction->rollBack();
}

echo "Passed $checks release status setting checks on PHP " . PHP_VERSION . ".\n";
