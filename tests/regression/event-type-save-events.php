<?php

use verbb\events\Events;
use verbb\events\events\EventTypeEvent;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;
use verbb\events\services\EventTypes;
use yii\base\Event as YiiEvent;

// The documented `beforeSaveEventType` and `afterSaveEventType` events report whether the event type is new.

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
// Project config changes stay in memory: this script never ends a request, and the database rows roll back.
$app->projectConfig->writeYamlAutomatically = false;

$seen = [];
YiiEvent::on(EventTypes::class, EventTypes::EVENT_BEFORE_SAVE_EVENTTYPE, function(EventTypeEvent $event) use (&$seen) {
    $seen[] = ['before', $event->eventType->handle, $event->isNew];
});
YiiEvent::on(EventTypes::class, EventTypes::EVENT_AFTER_SAVE_EVENTTYPE, function(EventTypeEvent $event) use (&$seen) {
    $seen[] = ['after', $event->eventType->handle, $event->isNew];
});

$service = Events::$plugin->getEventTypes();
$siteId = $app->sites->getPrimarySite()->id;
$handle = 'saveEventsRegression' . random_int(1000, 9999);
$transaction = $app->db->beginTransaction();

try {
    $eventType = new EventType(['name' => 'Save events regression', 'handle' => $handle]);
    $eventType->setSiteSettings([$siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false])]);
    $check($service->saveEventType($eventType), 'A new event type can be saved.');
    $check($seen === [['before', $handle, true], ['after', $handle, true]], 'Both save events report a new event type as new: ' . json_encode($seen));

    $seen = [];
    $saved = $service->getEventTypeByHandle($handle);
    $saved->name = 'Save events regression (renamed)';
    $check($service->saveEventType($saved), 'An existing event type can be saved.');
    $check($seen === [['before', $handle, false], ['after', $handle, false]], 'Both save events report an existing event type as not new: ' . json_encode($seen));
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks event type save event checks on PHP " . PHP_VERSION . ".\n";
