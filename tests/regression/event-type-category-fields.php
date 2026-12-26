<?php

use craft\commerce\models\ShippingCategory;
use craft\commerce\models\TaxCategory;
use craft\commerce\Plugin as Commerce;
use craft\elements\User;
use craft\helpers\StringHelper;
use craft\web\View;
use verbb\events\Events;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// An event type with no tax or shipping category, or a deleted one, uses Commerce's default for its tickets. Its settings
// page has to show that category as well, as saving the page stores the one it shows.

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
$app->projectConfig->writeYamlAutomatically = false;
$app->user->setIdentity(User::find()->admin()->status(null)->one());
$siteId = $app->sites->getPrimarySite()->id;
$commerce = Commerce::getInstance();
$storeId = $commerce->getStores()->getPrimaryStore()->id;
$transaction = $app->db->beginTransaction();

// The categories the settings page shows, which are the first options when none is marked as selected
$shown = static function(EventType $eventType) use ($app): array {
    $html = $app->view->renderTemplate('events/event-types/_edit', ['eventTypeId' => $eventType->id, 'eventType' => $eventType, 'title' => 'Event type', 'brandNewEventType' => !$eventType->id], View::TEMPLATE_MODE_CP);
    $document = new DOMDocument();
    @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $xpath = new DOMXPath($document);

    return array_map(static function(string $name) use ($xpath): int {
        $select = "//select[@name=\"$name\"]";
        $option = $xpath->query("$select/option[@selected]")->item(0) ?? $xpath->query("$select/option")->item(0);

        return (int)$option?->getAttribute('value');
    }, ['taxCategoryId', 'shippingCategoryId']);
};

try {
    $create = static function(string $name, bool $default) use ($commerce, $storeId, $check): array {
        $handle = StringHelper::toCamelCase($name) . random_int(1000, 9999);
        $tax = new TaxCategory(['name' => $name, 'handle' => $handle, 'default' => $default]);
        $shipping = new ShippingCategory(['name' => $name, 'handle' => $handle, 'default' => $default, 'storeId' => $storeId]);
        $check($commerce->getTaxCategories()->saveTaxCategory($tax) && $commerce->getShippingCategories()->saveShippingCategory($shipping), "The $name categories can be saved.");

        return [$tax->id, $shipping->id];
    };
    $default = $create('Event tickets', true);
    $chosen = $create('Chosen', false);
    $deleted = $create('Deleted', false);
    $first = [(int)array_key_first($commerce->getTaxCategories()->getAllTaxCategoriesAsList()), (int)array_key_first($commerce->getShippingCategories()->getAllShippingCategoriesAsList())];
    $check($first[0] !== $default[0] && $first[1] !== $default[1], 'The default categories aren’t the first in their lists.');

    $type = static function(array $categories) use ($siteId, $check): EventType {
        $handle = 'categoryFields' . random_int(1000, 9999);
        $type = new EventType(['name' => $handle, 'handle' => $handle, 'taxCategoryId' => $categories[0], 'shippingCategoryId' => $categories[1]]);
        $type->setSiteSettings([$siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false])]);
        $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The event type can be saved.');

        return $type;
    };
    $none = $type([null, null]);
    $withChosen = $type($chosen);
    $withDeleted = $type($deleted);
    $check($commerce->getTaxCategories()->deleteTaxCategoryById($deleted[0]) && $commerce->getShippingCategories()->deleteShippingCategoryById($deleted[1]), 'Categories can be deleted.');

    foreach (['A new event type' => [new EventType(), $default], 'An event type with no categories' => [$none, $default], 'An event type with deleted categories' => [$withDeleted, $default], 'An event type with its own categories' => [$withChosen, $chosen]] as $label => [$eventType, $expected]) {
        $actual = $shown($eventType);
        $check($actual[0] === $expected[0], "$label shows the tax category its tickets use, expected $expected[0], got $actual[0].");
        $check($actual[1] === $expected[1], "$label shows the shipping category its tickets use, expected $expected[1], got $actual[1].");
    }
} finally {
    $transaction->rollBack();
}

echo "Passed $checks event type category field checks on PHP " . PHP_VERSION . ".\n";
