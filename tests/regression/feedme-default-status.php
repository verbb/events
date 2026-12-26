<?php

use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\feedme\Plugin as FeedMe;
use craft\feedme\models\FeedModel;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// Events that Feed Me creates follow the event type's Default Status, as ones created in the control panel do. A feed that
// maps Enabled still decides for itself, and updating an event leaves its status alone. Needs Feed Me installed and two sites.

$appPath = getenv('VERBB_TEST_APP');
$database = getenv('VERBB_TEST_DISPOSABLE_DATABASE');

if (!$appPath || !$database) {
    throw new RuntimeException('Set VERBB_TEST_APP and VERBB_TEST_DISPOSABLE_DATABASE to a disposable, populated Craft installation.');
}

require $appPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

$checks = 0;
$check = static function(bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'An explicitly named disposable database is required.');
$check($app->plugins->isPluginEnabled('feed-me'), 'Feed Me must be installed and enabled.');
$sites = $app->sites->getAllSites();
$check(count($sites) >= 2, 'Two sites are required.');
[$siteA, $siteB] = $sites;
$app->user->setIdentity(User::find()->admin()->status(null)->one());
// Project config changes stay in memory: this script never ends a request, and the database rows roll back.
$app->projectConfig->writeYamlAutomatically = false;

$service = Events::$plugin->getEventTypes();
$newType = static function(string $handle, array $defaults) use ($service, $check): EventType {
    $handle .= random_int(1000, 9999);
    $eventType = new EventType(['name' => $handle, 'handle' => $handle]);
    $siteSettings = [];

    foreach ($defaults as $siteId => $default) {
        $siteSettings[$siteId] = new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false, 'enabledByDefault' => $default]);
    }

    $eventType->setSiteSettings($siteSettings);
    $check($service->saveEventType($eventType), "Event type $handle can be saved.");

    return $service->getEventTypeByHandle($handle);
};

// Imports one event through Feed Me's own steps and returns its overall status, then its status on each site.
$import = static function(EventType $type, ?int $siteId, string $title, ?string $enabled = null): array {
    $mapping = ['title' => ['attribute' => 'true', 'node' => 'title', 'default' => '']];

    if ($enabled !== null) {
        $mapping['enabled'] = ['attribute' => 'true', 'node' => 'usedefault', 'default' => $enabled];
    }

    $feed = new FeedModel([
        'name' => 'Default status regression',
        'feedType' => 'json',
        'elementType' => Event::class,
        'elementGroup' => [Event::class => (string)$type->id],
        'siteId' => $siteId,
        'duplicateHandle' => ['add', 'update'],
        'fieldMapping' => $mapping,
        'fieldUnique' => ['title' => '1'],
    ]);
    $row = ['title' => $title];
    $ids = [];
    $process = FeedMe::$plugin->getProcess();
    $process->processFeed(0, $process->getFeedSettings($feed, [$row]), $ids, $row);
    $enabledOnSites = (new Query())->from(Table::ELEMENTS_SITES)->where(['elementId' => $ids[0]])->select(['enabled', 'siteId'])->indexBy('siteId')->column();

    return [(int)(new Query())->from(Table::ELEMENTS)->where(['id' => $ids[0]])->select('enabled')->scalar(), array_map('intval', $enabledOnSites)];
};
$transaction = $app->db->beginTransaction();

try {
    $on = $newType('feedMeOn', [$siteA->id => true, $siteB->id => true]);
    $off = $newType('feedMeOff', [$siteA->id => false, $siteB->id => false]);
    $mixed = $newType('feedMeMixed', [$siteA->id => true, $siteB->id => false]);
    $single = $newType('feedMeSingle', [$siteA->id => false]);

    foreach ([
        // label, event type, target site, Enabled mapping, expected overall status, expected status on each site
        ['Default Status on', $on, $siteA->id, null, 1, [$siteA->id => 1, $siteB->id => 1]],
        ['Default Status off', $off, $siteA->id, null, 1, [$siteA->id => 0, $siteB->id => 0]],
        ['Default Status off, no target site', $off, null, null, 1, [$siteA->id => 0, $siteB->id => 0]],
        ['Default Status off, importing to the second site', $off, $siteB->id, null, 1, [$siteA->id => 0, $siteB->id => 0]],
        ['Default Status off on the second site, importing there', $mixed, $siteB->id, null, 1, [$siteA->id => 1, $siteB->id => 0]],
        ['Default Status off on an event type’s only site', $single, $siteA->id, null, 0, [$siteA->id => 1]],
        ['Default Status off with Enabled mapped to enabled', $off, $siteA->id, '1', 1, [$siteA->id => 1, $siteB->id => 0]],
        ['Default Status off on an only site with Enabled mapped to enabled', $single, $siteA->id, '1', 1, [$siteA->id => 1]],
        ['Default Status on with Enabled mapped to disabled', $on, $siteA->id, '0', 1, [$siteA->id => 0, $siteB->id => 1]],
    ] as $i => [$label, $type, $siteId, $enabled, $overall, $perSite]) {
        $result = $import($type, $siteId, "Imported event $i", $enabled);
        ksort($result[1]);
        ksort($perSite);
        $check($result === [$overall, $perSite], "$label: " . json_encode($result));
    }

    // Updating an event that was enabled by hand doesn't turn it off again.
    $event = Event::find()->typeId($off->id)->siteId($siteA->id)->title('Imported event 1')->status(null)->one();
    $event->setEnabledForSite(true);
    $check($app->elements->saveElement($event), 'An imported event can be enabled.');
    $result = $import($off, $siteA->id, 'Imported event 1');
    $check($result[1][$siteA->id] === 1, 'Importing an existing event keeps its status: ' . json_encode($result));
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks Feed Me default status checks on PHP " . PHP_VERSION . ".\n";
