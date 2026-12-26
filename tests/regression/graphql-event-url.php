<?php

use craft\helpers\StringHelper;
use craft\models\GqlSchema;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// GraphQL events have a `url`, as entries and products do.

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
    $type = $newType('Urls', [$siteId]);
    $noUrls = $newType('NoUrls', [$siteId]);
    $type->setSiteSettings([$siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => true, 'uriFormat' => 'url-test/{slug}', 'template' => 'event'])]);
    $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The event type can have URLs: ' . json_encode($type->getErrors()));
    $event = $newEvent($type, 'With a page');
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('2040-01-01 10:00'), 'endDate' => new DateTime('2040-01-01 12:00')]));
    $without = $newEvent($noUrls, 'Without a page');
    $url = Event::find()->id($event->id)->one()->getUrl();
    $check($url !== null && str_ends_with($url, "url-test/$event->slug"), "The event has a URL: $url");
    $result = $execute("{ eventsEvents(id: [$event->id, $without->id], orderBy: \"title asc\") { title url ... on {$type->handle}_Event { page: url } } }", $type, $noUrls);
    $check(empty($result['errors']) && $result['data']['eventsEvents'] === [['title' => 'With a page', 'url' => $url, 'page' => $url], ['title' => 'Without a page', 'url' => null]], 'Events have their URL, or null without one: ' . json_encode($result));
    $result = $execute("{ eventsSessions(eventId: $event->id) { event { title url } } }", $type);
    $check(empty($result['errors']) && $result['data']['eventsSessions'] === [['event' => ['title' => 'With a page', 'url' => $url]]], 'A session’s event has it too: ' . json_encode($result));
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks GraphQL event URL checks on PHP " . PHP_VERSION . ".\n";
