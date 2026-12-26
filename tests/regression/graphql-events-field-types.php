<?php

use craft\fieldlayoutelements\CustomField;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\GqlSchema;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\fields\Events as EventsField;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// An Events field can hold events of types a GraphQL schema doesn’t include. They’re left out, as they are from other queries,
// rather than causing an error.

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
    $field = new EventsField(['name' => 'Related events', 'handle' => 'relatedEvents' . strtolower(StringHelper::randomString(6)), 'sources' => '*']);
    $check($app->fields->saveField($field), 'The field can be saved: ' . json_encode($field->getErrors()));
    $conference = $newType('Conference', [$siteId]);
    $workshop = $newType('Workshop', [$siteId]);
    $page = $newType('Page', [$siteId], [], static function(FieldLayout $layout) use ($field): void {
        $tabs = $layout->getTabs();
        $tabs[0]->setElements([...$tabs[0]->getElements(), new CustomField($field)]);
        $layout->setTabs($tabs);
    });
    $related = [$newEvent($workshop, 'Workshop 1'), $newEvent($conference, 'Conference 1'), $newEvent($workshop, 'Workshop 2'), $newEvent($conference, 'Conference 2')];
    $ids = array_map(static fn(Event $event) => $event->id, $related);
    $newEvent($page, 'Mixed', ['fieldValues' => [$field->handle => $ids]]);
    $newEvent($page, 'Workshops only', ['fieldValues' => [$field->handle => [$ids[0]]]]);
    $select = static fn(string $arguments = '', string $fields = 'title'): string => "{ eventsEvents(type: \"$page->handle\", orderBy: \"title asc\") { title ... on {$page->handle}_Event { $field->handle$arguments { $fields } } } }";
    $titles = static function(array $result) use ($check, $field): array {
        $check(empty($result['errors']), 'The query has no errors: ' . json_encode($result['errors'] ?? null));

        return array_map(static fn(array $event) => array_column($event[$field->handle], 'title'), $result['data']['eventsEvents']);
    };
    $check($titles($execute($select(), $page, $conference, $workshop)) === [['Workshop 1', 'Conference 1', 'Workshop 2', 'Conference 2'], ['Workshop 1']], 'A schema with every type has every event, in order.');
    $check($titles($execute($select(), $page, $conference)) === [['Conference 1', 'Conference 2'], []], 'Events of a type the schema doesn’t include are left out.');
    $check($titles($execute($select("(type: \"$conference->handle\")"), $page, $conference, $workshop)) === [['Conference 1', 'Conference 2'], []], 'The type argument still works.');
    $check($titles($execute($select("(type: \"$workshop->handle\")"), $page, $conference)) === [[], []], 'Asking for a type the schema doesn’t include returns nothing.');
    $check($titles($execute($select("(typeId: $workshop->id)"), $page, $conference, $workshop)) === [['Workshop 1', 'Workshop 2'], ['Workshop 1']], 'The typeId argument still works.');
    $check($titles($execute($select("(type: \"not $workshop->handle\")"), $page, $conference, $workshop)) === [['Conference 1', 'Conference 2'], []], 'The type argument can leave a type out.');
    $check($titles($execute($select('(limit: 1)'), $page, $conference)) === [['Conference 1'], []], 'A limit counts only the events that are included.');
    $check($titles($execute($select('', 'title eventTypeHandle sessions { id }'), $page, $conference)) === [['Conference 1', 'Conference 2'], []], 'Nested fields still load.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks GraphQL Events field checks on PHP " . PHP_VERSION . ".\n";
