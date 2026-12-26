<?php

use craft\db\Query;
use craft\queue\jobs\ResaveElements;
use verbb\events\Events;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;
use verbb\events\services\EventTypes;
use yii\base\Event as YiiEvent;
use yii\queue\PushEvent;
use yii\queue\Queue;

// An event type needs at least one site, so saving one with every site turned off gives a validation message. One can still
// end up without any, when its only site is deleted, and that project config has to apply on other environments.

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
$handle = 'sitesRequired' . random_int(1000, 9999);
$storedSites = static fn(int $typeId): array => array_map('intval', (new Query())->select('siteId')->from('{{%events_event_types_sites}}')->where(['eventTypeId' => $typeId])->column());

// Remember the sites that resave jobs are queued with.
$resaveSites = [];
YiiEvent::on(Queue::class, Queue::EVENT_AFTER_PUSH, function(PushEvent $event) use (&$resaveSites) {
    if ($event->job instanceof ResaveElements) {
        $resaveSites[] = $event->job->criteria['siteId'] ?? null;
    }
});

// Saves an event type with no sites and returns its validation errors.
$saveWithoutSites = static function(EventType $type, string $label) use ($service): array {
    $type->setSiteSettings([]);

    try {
        return $service->saveEventType($type) ? [] : $type->getErrors('siteSettings');
    } catch (Throwable $e) {
        throw new RuntimeException("Saving $label with no sites gives an error page: " . $e->getMessage());
    }
};
$transaction = $app->db->beginTransaction();

try {
    $message = ['At least one site must be enabled for the event type.'];
    $errors = $saveWithoutSites(new EventType(['name' => 'Sites required', 'handle' => $handle]), 'a new event type');
    $check($errors === $message, 'A new event type with no sites isn’t saved: ' . json_encode($errors));
    $check($service->getEventTypeByHandle($handle) === null, 'Nothing is stored for it.');

    $type = new EventType(['name' => 'Sites required', 'handle' => $handle]);
    $type->setSiteSettings([$siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false])]);
    $check($service->saveEventType($type), 'An event type with a site saves.');

    $errors = $saveWithoutSites($service->getEventTypeByHandle($handle), 'an existing event type');
    $check($errors === $message, 'An existing event type can’t have its last site turned off: ' . json_encode($errors));
    $check($storedSites($type->id) === [$siteId], 'The existing event type keeps its site.');

    // The project config leaves out empty arrays, so an event type without sites has no `siteSettings` at all.
    $path = EventTypes::CONFIG_EVENTTYPES_KEY . '.' . $type->uid;
    $config = $app->projectConfig->get($path);
    unset($config['siteSettings']);
    // A new format would normally resave the sessions as well as the events.
    $config['sessionTitleFormat'] = 'Starts {startDate|date("Y-m-d")}';
    $resaveSites = [];

    try {
        $app->projectConfig->set($path, $config);
    } catch (Throwable $e) {
        throw new RuntimeException('Project config with an event type that has no sites applies: ' . $e->getMessage());
    }

    $check($storedSites($type->id) === [], 'Applying project config without sites removes the event type’s site.');
    $check(!in_array([], $resaveSites, true), 'Nothing is resaved with an empty list of sites, which Craft reads as the current site: ' . json_encode($resaveSites));
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks event type site requirement checks on PHP " . PHP_VERSION . ".\n";
