<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\db\Table as CommerceTable;
use craft\commerce\models\ShippingCategory;
use craft\commerce\models\TaxCategory;
use craft\db\Query;
use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use Symfony\Component\Yaml\Yaml;
use verbb\events\Events;
use verbb\events\migrations\m261215_000200_event_type_category_handles;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;
use verbb\events\services\EventTypes;

// Event type tax and shipping categories are database IDs, which differ between environments. Project config carries
// their handles beside the IDs and applies by handle, while config without handles still applies by ID. The migration
// adds the handles to existing config. Needs a disposable application. Fixtures and project config changes roll back,
// and project config files are read from and written to a temporary folder only.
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
$check = static function(bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'The connected database must match the explicitly named disposable database.');

$projectConfig = $app->getProjectConfig();
$projectConfig->writeYamlAutomatically = false;
$projectConfig->readOnly = false;
$projectConfig->folderName = 'project-' . StringHelper::randomString(12);
$folder = $app->getPath()->getConfigPath() . DIRECTORY_SEPARATOR . $projectConfig->folderName;
$incoming = static function(string $schemaVersion) use ($projectConfig, $folder): void {
    FileHelper::writeToFile($folder . '/project.yaml', Yaml::dump(['dateModified' => time(), 'plugins' => ['events' => ['schemaVersion' => $schemaVersion]]]));
    (new ReflectionProperty($projectConfig, '_externalConfig'))->setValue($projectConfig, null);
};
$commerce = Commerce::getInstance();
$stores = $commerce->getStores()->getAllStores()->all();
$primaryStoreId = $commerce->getStores()->getPrimaryStore()->id;
$siteId = $app->getSites()->getPrimarySite()->id;
// What applying the event type's config stores.
$stored = static fn(string $uid): array => array_values(array_map(static fn($id) => $id === null ? null : (int)$id, (new Query())
    ->select(['taxCategoryId', 'shippingCategoryId'])
    ->from('{{%events_event_types}}')
    ->where(['uid' => $uid])
    ->one()));
// Apply config as `project-config/apply` would, through the event type's config handler.
$apply = static function(string $path, array $config) use ($projectConfig): void {
    $projectConfig->set($path, $config);
};
// Change config without applying it, as config written by an older version would be.
$write = static function(string $path, array $config) use ($projectConfig): void {
    $projectConfig->muteEvents = true;
    $projectConfig->set($path, $config);
    $projectConfig->muteEvents = false;
};
$migrate = static fn() => (new m261215_000200_event_type_category_handles())->safeUp();
$transaction = $app->db->beginTransaction();

try {
    $suffix = strtolower(StringHelper::randomString(8));
    $tax = new TaxCategory(['name' => 'Tickets tax', 'handle' => 'ticketsTax' . $suffix]);
    $check($commerce->getTaxCategories()->saveTaxCategory($tax), 'The tax category fixture saves: ' . json_encode($tax->getErrors()));
    $shipping = new ShippingCategory(['name' => 'Tickets shipping', 'handle' => 'ticketsShipping' . $suffix, 'storeId' => $primaryStoreId]);
    $check($commerce->getShippingCategories()->saveShippingCategory($shipping), 'The shipping category fixture saves: ' . json_encode($shipping->getErrors()));
    $otherTaxId = (int)$commerce->getTaxCategories()->getDefaultTaxCategory()->id;
    $otherShippingId = (int)$commerce->getShippingCategories()->getDefaultShippingCategory($primaryStoreId)->id;
    $check($otherTaxId !== $tax->id && $otherShippingId !== $shipping->id, 'The default categories are different categories.');
    $missingId = 900000000;

    $create = static function(?int $taxId, ?int $shippingId) use ($siteId): EventType {
        $handle = 'categories' . StringHelper::randomString(8);
        $type = new EventType(['name' => $handle, 'handle' => $handle, 'taxCategoryId' => $taxId, 'shippingCategoryId' => $shippingId]);
        $type->setSiteSettings([$siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false, 'enabledByDefault' => true])]);
        if (!Events::$plugin->getEventTypes()->saveEventType($type)) {
            throw new RuntimeException(json_encode($type->getErrors()));
        }
        return $type;
    };

    // Saving writes each category's handle beside its ID.
    $type = $create($tax->id, $shipping->id);
    $path = EventTypes::CONFIG_EVENTTYPES_KEY . '.' . $type->uid;
    $config = $projectConfig->get($path);
    $check(($config['taxCategoryHandle'] ?? null) === $tax->handle && (int)($config['taxCategoryId'] ?? 0) === $tax->id, 'Project config has the tax category handle beside its ID: ' . json_encode($config));
    $check(($config['shippingCategoryHandle'] ?? null) === $shipping->handle && (int)($config['shippingCategoryId'] ?? 0) === $shipping->id, 'Project config has the shipping category handle beside its ID.');
    $check($stored($type->uid) === [$tax->id, $shipping->id], 'The event type stores the chosen categories: ' . json_encode([$stored($type->uid), $tax->id, $shipping->id]));

    $plainType = $create(null, null);
    $plainPath = EventTypes::CONFIG_EVENTTYPES_KEY . '.' . $plainType->uid;
    $plainConfig = $projectConfig->get($plainPath);
    $check(!array_key_exists('taxCategoryHandle', $plainConfig) && !array_key_exists('shippingCategoryHandle', $plainConfig), 'An event type without categories gets no handle keys.');

    // Config from an environment where the categories have other IDs. One ID doesn't exist here, which used to fail
    // the apply, and the other belongs to the default category, which used to be applied silently.
    $apply($path, array_merge($config, ['taxCategoryId' => $missingId, 'shippingCategoryId' => $otherShippingId]));
    $check($stored($type->uid) === [$tax->id, $shipping->id], 'Handles win over IDs from another environment: ' . json_encode($stored($type->uid)));
    $apply($path, array_merge($config, ['taxCategoryId' => $otherTaxId, 'shippingCategoryId' => $missingId, 'name' => $config['name'] . ' 2']));
    $check($stored($type->uid) === [$tax->id, $shipping->id], 'Handles win over IDs from another environment, the other way round.');

    // A handle that doesn't exist here, for example after it was renamed, falls back to the ID when that exists, and
    // to the default category when it doesn't. Either way the warning names the event type.
    $warnings = static function() use ($type): array {
        return array_values(array_filter(array_map(static fn($message) => is_string($message[0]) ? $message[0] : '', Craft::getLogger()->messages), static fn($text) => str_contains($text, '“' . $type->handle . '” event type')));
    };
    $apply($path, array_merge($config, ['taxCategoryHandle' => 'missing' . $suffix, 'taxCategoryId' => $otherTaxId, 'shippingCategoryHandle' => 'missing' . $suffix, 'shippingCategoryId' => $otherShippingId]));
    $check($stored($type->uid) === [$otherTaxId, $otherShippingId], 'A handle that doesn’t exist here falls back to the ID: ' . json_encode($stored($type->uid)));
    $check(count(array_filter($warnings(), static fn($text) => str_contains($text, 'has the handle “missing' . $suffix . '”') && str_contains($text, 'keeps the'))) === 2, 'Falling back to the ID logs a warning naming the event type: ' . json_encode($warnings()));
    $apply($path, array_merge($config, ['taxCategoryHandle' => 'missing' . $suffix, 'taxCategoryId' => $missingId, 'shippingCategoryHandle' => 'missing' . $suffix, 'shippingCategoryId' => $missingId, 'name' => $config['name'] . ' 3']));
    $check($stored($type->uid) === [null, null], 'A handle and an ID that don’t exist here fall back to the default category: ' . json_encode($stored($type->uid)));
    $check(count(array_filter($warnings(), static fn($text) => str_contains($text, 'will use the default'))) === 2, 'Falling back to the default category logs a warning naming the event type: ' . json_encode($warnings()));
    $apply($path, $config);
    $check($stored($type->uid) === [$tax->id, $shipping->id], 'Applying the current config restores the categories.');

    // A renamed tax category keeps the event type's ID when its config is applied again on the same environment.
    $renamedHandle = 'renamedTax' . $suffix;
    $app->db->createCommand()->update(CommerceTable::TAXCATEGORIES, ['handle' => $renamedHandle], ['id' => $tax->id])->execute();
    $apply($path, array_merge($config, ['name' => $config['name'] . ' 4']));
    $check($stored($type->uid) === [$tax->id, $shipping->id], 'A renamed category handle keeps the ID on the same environment: ' . json_encode($stored($type->uid)));
    $app->db->createCommand()->update(CommerceTable::TAXCATEGORIES, ['handle' => $tax->handle], ['id' => $tax->id])->execute();

    // Older config without handles still applies by ID, and an ID that doesn't exist here no longer fails the apply.
    $legacy = $config;
    unset($legacy['taxCategoryHandle'], $legacy['shippingCategoryHandle']);
    $apply($path, $legacy);
    $check($stored($type->uid) === [$tax->id, $shipping->id], 'Config without handles applies by ID.');
    $apply($path, array_merge($legacy, ['taxCategoryId' => $missingId, 'shippingCategoryId' => $missingId]));
    $check($stored($type->uid) === [null, null], 'Config without handles and with IDs that don’t exist here applies without the categories.');
    $apply($path, $config);
    $check($stored($type->uid) === [$tax->id, $shipping->id], 'Applying the current config restores the categories.');

    // Events 2 config, which upgraded event types have until they're saved, has no categories, so the event type's own stay.
    // It has no `enableVersioning` either, which can be a PHP warning.
    @$apply($path, array_intersect_key($config, array_flip(['handle', 'siteSettings'])) + ['name' => $config['name'] . ' 5']);
    $check($stored($type->uid) === [$tax->id, $shipping->id], 'Events 2 config keeps the event type’s categories: ' . json_encode($stored($type->uid)));
    $apply($path, $config);

    // Shipping category handles are unique per store, so the primary store's category wins.
    if (count($stores) > 1) {
        $otherStore = null;
        foreach ($stores as $store) {
            if ((int)$store->id !== (int)$primaryStoreId) {
                $otherStore = $store;
            }
        }
        $twin = new ShippingCategory(['name' => 'Tickets shipping', 'handle' => $shipping->handle, 'storeId' => $otherStore->id]);
        $check($commerce->getShippingCategories()->saveShippingCategory($twin), 'The other store’s shipping category fixture saves.');
        $check($twin->id > $shipping->id, 'The other store’s category has the later ID.');
        $apply($path, array_merge($config, ['shippingCategoryId' => $missingId]));
        $check($stored($type->uid)[1] === $shipping->id, 'A shipping category handle resolves to the primary store’s category.');
        $apply($path, $config);

        // An event type set to the other store's twin keeps it, as its ID still has the handle.
        $twinType = $create($tax->id, $twin->id);
        $twinPath = EventTypes::CONFIG_EVENTTYPES_KEY . '.' . $twinType->uid;
        $twinConfig = $projectConfig->get($twinPath);
        $check(($twinConfig['shippingCategoryHandle'] ?? null) === $shipping->handle && $stored($twinType->uid)[1] === $twin->id, 'An event type saves the other store’s twin shipping category.');
        $apply($twinPath, array_merge($twinConfig, ['name' => $twinConfig['name'] . ' 2']));
        $check($stored($twinType->uid)[1] === $twin->id, 'Applying config keeps the other store’s twin shipping category: ' . json_encode($stored($twinType->uid)));
        $twinLegacy = $twinConfig;
        unset($twinLegacy['taxCategoryHandle'], $twinLegacy['shippingCategoryHandle']);
        $write($twinPath, $twinLegacy);
        $incoming('1.2.4');
        $migrate();
        $check(($projectConfig->get($twinPath)['shippingCategoryHandle'] ?? null) === $shipping->handle && $stored($twinType->uid)[1] === $twin->id, 'The migration keeps the other store’s twin shipping category: ' . json_encode($stored($twinType->uid)));
    }

    // The migration adds handles to config written before them, read from this environment.
    $write($path, $legacy);
    $write($plainPath, $plainConfig);
    $incoming('1.2.5');
    $migrate();
    $check($projectConfig->get($path) == $legacy, 'Config from a site that has already updated is left alone.');

    $incoming('1.2.4');
    $migrate();
    $migrated = $projectConfig->get($path);
    $check(($migrated['taxCategoryHandle'] ?? null) === $tax->handle && ($migrated['shippingCategoryHandle'] ?? null) === $shipping->handle, 'The migration adds both handles: ' . json_encode($migrated));
    $check((int)$migrated['taxCategoryId'] === $tax->id && (int)$migrated['shippingCategoryId'] === $shipping->id, 'The migration keeps the IDs.');
    $check($stored($type->uid) === [$tax->id, $shipping->id], 'The migration keeps the stored categories.');
    $check($projectConfig->get($plainPath) == $plainConfig, 'An event type without categories is left alone.');

    $migrate();
    $check($projectConfig->get($path) == $migrated, 'A second run changes nothing.');
} finally {
    FileHelper::removeDirectory($folder);
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks event type category handle checks on PHP " . PHP_VERSION . ".\n";
