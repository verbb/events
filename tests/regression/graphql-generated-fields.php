<?php

use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\GqlSchema;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// An event type’s Generated Fields can be selected in GraphQL, as an entry type’s can, and not only used as arguments.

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
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ACCEPT'] = 'application/json';
$_SERVER['REQUEST_URI'] = '/actions/graphql/api';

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
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$siteId = $app->sites->getPrimarySite()->id;
$app->sites->setCurrentSite($siteId);
$app->user->setIdentity(null);
$app->request->setIsCpRequest(false);
$app->config->general->enableGraphqlCaching = false;
$app->projectConfig->writeYamlAutomatically = false;
$newType = static function(string $name, array $siteIds, array $config = [], ?callable $layout = null) use ($check): EventType {
    $type = new EventType(['name' => $name, 'handle' => lcfirst($name) . strtolower(StringHelper::randomString(8)), ...$config]);
    $type->setSiteSettings(array_combine($siteIds, array_map(static fn(int $id) => new EventTypeSite(['siteId' => $id, 'hasUrls' => false]), $siteIds)));

    if ($layout) {
        $layout($type->getFieldLayout());
    }

    $check(Events::$plugin->getEventTypes()->saveEventType($type), "The $name event type can be saved: " . json_encode($type->getErrors()));

    return $type;
};
$newEvent = static function(EventType $type, string $title, array $config = []) use ($save, $siteId): Event {
    $save($event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-1 day'), ...$config]));

    return $event;
};
// Runs a query as a schema that can read these event types
$execute = static function(string $query, EventType ...$types) use ($app, $siteId): array {
    $schema = new GqlSchema(['name' => 'Test', 'uid' => StringHelper::UUID(), 'isPublic' => true, 'scope' => ['sites.' . $app->sites->getSiteById($siteId)->uid . ':read']]);

    foreach ($types as $type) {
        array_push($schema->scope, "eventsEventTypes.$type->uid:read", "eventsPurchasedTickets.$type->uid:read");
    }

    $app->gql->flushCaches();
    $app->gql->setActiveSchema($schema);

    return $app->gql->executeQuery($schema, $query, [], null, true);
};
$transaction = $app->db->beginTransaction();

try {
    $generated = static fn(array $fields) => static fn(FieldLayout $layout) => $layout->setGeneratedFields(array_map(static fn(array $field) => ['uid' => StringHelper::UUID(), ...$field], $fields));
    $type = $newType('Generated', [$siteId], [], $generated([['name' => 'Event Label', 'handle' => 'eventLabel', 'template' => '{title} label'], ['name' => 'No handle', 'handle' => '', 'template' => 'x'], ['name' => 'Start Date', 'handle' => 'startDate', 'template' => 'starts soon'], ['name' => 'Capacity', 'handle' => 'capacity', 'template' => 'plenty']]));
    $plain = $newType('Plain', [$siteId]);
    foreach ([[$type, 'Pottery'], [$plain, 'Painting']] as [$eventType, $title]) {
        $event = $newEvent($eventType, $title, ['capacity' => 20]);
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('2040-01-01 10:00'), 'endDate' => new DateTime('2040-01-01 12:00')]));
    }

    $check(Event::find()->typeId($type->id)->one()->eventLabel === 'Pottery label', 'The value is stored.');
    $result = $execute("{ eventsEvents(type: \"$type->handle\") { title ... on {$type->handle}_Event { eventLabel } } }", $type, $plain);
    $check(empty($result['errors']) && $result['data']['eventsEvents'] === [['title' => 'Pottery', 'eventLabel' => 'Pottery label']], 'A Generated Field can be selected: ' . json_encode($result));
    // The event's own fields are kept when a Generated Field has the same handle
    $builtIn = static fn(EventType $eventType): array => $execute("{ eventsEvents(type: \"$eventType->handle\") { startDate capacity ... on {$eventType->handle}_Event { startDate capacity } } }", $type, $plain);
    $check(empty($builtIn($type)['errors']) && $builtIn($type) === $builtIn($plain) && $builtIn($type)['data']['eventsEvents'][0]['capacity'] === 20 && $builtIn($type)['data']['eventsEvents'][0]['startDate'], 'Generated Fields named after an event’s own fields don’t replace them: ' . json_encode([$builtIn($type), $builtIn($plain)]));
    $fields = static fn(EventType $type): array => array_column($execute("{ __type(name: \"{$type->handle}_Event\") { fields { name } } }", $type)['data']['__type']['fields'], 'name');
    $check(in_array('eventLabel', $fields($type)) && !in_array('', $fields($type)) && !in_array('eventLabel', $fields($plain)), 'Only the event type with the field has it, and one without a handle is left out.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks GraphQL generated field checks on PHP " . PHP_VERSION . ".\n";
