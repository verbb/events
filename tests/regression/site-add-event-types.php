<?php

use craft\models\Site;
use verbb\events\Events;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;
use verbb\events\services\EventTypes;

$appPath = getenv('VERBB_TEST_APP');
$database = getenv('VERBB_TEST_DISPOSABLE_DATABASE');

if (!$appPath || !$database) {
    throw new RuntimeException('Set VERBB_TEST_APP and VERBB_TEST_DISPOSABLE_DATABASE to a disposable, populated Craft test installation.');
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

$primarySite = $app->sites->getPrimarySite();
$otherSite = null;

foreach ($app->sites->getAllSites() as $site) {
    if (!$site->primary) {
        $otherSite = $site;
        break;
    }
}

if (!$otherSite) {
    echo json_encode(['skipped' => 'A second site is required.']), "\n";
    return;
}

// Adding a site in devMode turns PHP warnings into exceptions, which is where this failed.
$check((bool)(error_reporting() & E_WARNING), 'PHP warnings must be reported, as they are in devMode.');
$app->projectConfig->writeYamlAutomatically = false;

$transaction = $app->db->beginTransaction();

try {
    $types = Events::$plugin->getEventTypes();
    $otherOnly = new EventType(['name' => 'Site add regression', 'handle' => 'siteAddRegression']);
    $otherOnly->setSiteSettings([$otherSite->id => new EventTypeSite(['siteId' => $otherSite->id, 'hasUrls' => false])]);
    $check($types->saveEventType($otherOnly), 'An event type can be saved for a non-primary site only.');

    $both = new EventType(['name' => 'Site add regression both', 'handle' => 'siteAddRegressionBoth']);
    $both->setSiteSettings([
        $primarySite->id => new EventTypeSite(['siteId' => $primarySite->id, 'hasUrls' => true, 'uriFormat' => 'site-add/{slug}', 'template' => 'events/_event']),
        $otherSite->id => new EventTypeSite(['siteId' => $otherSite->id, 'hasUrls' => false]),
    ]);
    $check($types->saveEventType($both), 'An event type can be saved for both sites.');

    $newSite = new Site([
        'groupId' => $primarySite->groupId,
        'name' => 'Site add regression',
        'handle' => 'siteAddRegression',
        'language' => 'fr-FR',
        'hasUrls' => true,
        'baseUrl' => '@web/site-add-regression/',
        'primary' => false,
    ]);

    try {
        $saved = $app->sites->saveSite($newSite);
        $error = null;
    } catch (Throwable $e) {
        $saved = false;
        $error = $e;
    }

    $check($saved && !$error, 'A site can be added while an event type isn’t enabled for the primary site (got ' . ($error ? $error::class . ': ' . $error->getMessage() : json_encode($newSite->getErrors())) . ').');

    $config = $app->projectConfig;
    $check($config->get('sites.' . $newSite->uid) !== null, 'The new site is in the project config.');
    $check($config->get(EventTypes::CONFIG_EVENTTYPES_KEY . '.' . $otherOnly->uid . '.siteSettings.' . $newSite->uid) === null, 'An event type that isn’t on the primary site stays disabled for the new site.');
    $copied = $config->get(EventTypes::CONFIG_EVENTTYPES_KEY . '.' . $both->uid . '.siteSettings.' . $newSite->uid);
    $check(is_array($copied) && ($copied['uriFormat'] ?? null) === 'site-add/{slug}', 'An event type on the primary site still gets its primary-site settings for the new site.');

    echo "Passed $checks site creation checks on PHP " . PHP_VERSION . ".\n";
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}
