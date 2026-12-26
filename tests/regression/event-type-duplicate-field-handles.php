<?php

use craft\fieldlayoutelements\CustomField;
use craft\fields\PlainText;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// Two fields with the same handle in one layout overwrite each other's values, so Craft refuses to save them. That goes for an
// event type's session and ticket type layouts as well as its event layout.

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
// Project config changes stay in memory: this script never ends a request, and the database rows roll back.
$app->projectConfig->writeYamlAutomatically = false;

$service = Events::$plugin->getEventTypes();
$siteId = $app->sites->getPrimarySite()->id;
$suffix = random_int(1000, 9999);
$behaviors = [
    'Event Fields' => ['eventFieldLayout', Event::class],
    'Session Fields' => ['sessionFieldLayout', Session::class],
    'Ticket Type Fields' => ['ticketFieldLayout', TicketType::class],
];
$transaction = $app->db->beginTransaction();

try {
    $fields = [];

    foreach (['Room', 'Notes'] as $name) {
        $field = new PlainText(['name' => $name, 'handle' => strtolower($name) . $suffix]);
        $check($app->fields->saveField($field), "The $name field saves.");
        $fields[] = $field;
    }

    // Builds an event type the way the settings page does: a new model with posted layouts, and no layout IDs.
    $build = static function(?int $id, ?string $notesHandle, string $label) use ($behaviors, $fields, $siteId, $suffix): EventType {
        $type = new EventType(['id' => $id, 'name' => 'Duplicate handles', 'handle' => 'duplicateHandles' . $suffix]);
        $type->setSiteSettings([$siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false])]);

        foreach ($behaviors as $tab => [$behavior, $elementType]) {
            $layout = new FieldLayout(['type' => $elementType]);
            $layoutTab = new FieldLayoutTab(['name' => 'Content', 'layout' => $layout]);
            $layoutTab->setElements([
                new CustomField($fields[0]),
                new CustomField($fields[1], $tab === $label ? ['handle' => $notesHandle] : []),
            ]);
            $layout->setTabs([$layoutTab]);
            $type->getBehavior($behavior)->setFieldLayout($layout);
        }

        return $type;
    };

    $type = $build(null, null, '');
    $check($service->saveEventType($type), 'An event type with both fields in every layout saves: ' . json_encode($type->getErrors()));
    $typeId = $type->id;

    foreach (array_keys($behaviors) as $label) {
        $type = $build($typeId, $fields[0]->handle, $label);
        $check(!$service->saveEventType($type), "Two fields with the same handle in $label aren’t saved.");
        $check(str_contains(json_encode($type->getErrors()), 'has already been taken'), "The error for $label says the handle is taken: " . json_encode($type->getErrors()));
    }

    $type = $build($typeId, 'details' . $suffix, 'Session Fields');
    $check($service->saveEventType($type), 'A field can still have its own handle in Session Fields: ' . json_encode($type->getErrors()));
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks event type field handle checks on PHP " . PHP_VERSION . ".\n";
