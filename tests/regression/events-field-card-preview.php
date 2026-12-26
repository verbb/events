<?php

use craft\elements\Entry;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\helpers\Cp;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\fields\Events as EventsField;

// Craft's card designer shows a placeholder for a relation field, made from an empty element. An Events field's
// placeholder has no event type, which must not stop the preview, as the same preview is on the settings page.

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
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$admin = User::find()->admin()->status(null)->one();
$check($type !== null && $admin !== null, 'An event type and an admin user are required.');
$app->getUser()->setIdentity($admin);
$try = static function(callable $callback): string {
    try {
        return (string)$callback();
    } catch (Throwable $e) {
        return get_class($e) . ': ' . $e->getMessage();
    }
};
$transaction = $app->db->beginTransaction();

try {
    $field = new EventsField(['name' => 'Card event', 'handle' => 'cardEventFixture', 'sources' => '*']);
    $check($app->getFields()->saveField($field), 'The Events field saves: ' . json_encode($field->getErrors()));

    // An entry type layout with the field ticked under Card Attributes, as its settings page shows it
    $element = new CustomField($field, ['uid' => StringHelper::UUID()]);
    $layout = new FieldLayout(['type' => Entry::class]);
    $layout->setTabs([['name' => 'Content', 'elements' => [new EntryTitleField(), $element]]]);
    $layout->setCardView(["layoutElement:$element->uid"]);
    $preview = $try(static fn() => Cp::cardPreviewHtml($layout));
    $check(str_contains($preview, 'Related Event Title'), 'The card preview shows a placeholder for the Events field: ' . strip_tags($preview));

    // An event without a type has no field layout. One with a type still has its own.
    $check((new Event())->getFieldLayout() === null, 'An event without a type has no field layout.');
    $event = new Event(['typeId' => $type->id]);
    $check($event->getFieldLayout()?->id === $type->getFieldLayout()->id, 'An event has its type’s field layout.');

    // The missing type is still reported wherever it's needed
    $check(str_contains($try(static fn() => (new Event())->getType()->name), 'missing its event type ID'), '`getType()` still throws without a type.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks Events field card preview checks on PHP " . PHP_VERSION . ".\n";
