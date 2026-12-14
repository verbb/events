<?php

use craft\elements\db\ElementQuery;
use craft\elements\ElementCollection;
use craft\elements\User;
use craft\events\EagerLoadElementsEvent;
use craft\helpers\StringHelper;
use craft\models\GqlSchema;
use craft\services\Elements;
use GraphQL\Language\Parser;
use GraphQL\Type\Definition\ResolveInfo;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;
use verbb\events\gql\resolvers\EventResolver;
use yii\base\Event as YiiEvent;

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
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);

$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$create = static function(int $number) use ($type, $siteId, $save): Event {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => "GraphQL list $number", 'postDate' => new DateTime('-1 day')]);
    $save($event);

    // The second session and ticket type are disabled, so neither they nor their tickets are listed.
    foreach ([true, false, true] as $i => $enabled) {
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'enabled' => $enabled, 'startDate' => new DateTime('+' . (9 - $i) . ' months'), 'endDate' => new DateTime('+' . (9 - $i) . ' months +1 hour')]));
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'enabled' => $enabled, 'title' => "Type $number-$i", 'price' => 10 + $i, 'capacity' => 5]));
    }

    $event->updateTickets();

    return $event;
};
$scope = ['eventsEventTypes.' . $type->uid . ':read', 'sites.' . $app->sites->getSiteById($siteId)->uid . ':read', 'elements.drafts:read', 'elements.revisions:read', 'elements.inactive:read'];
$schema = new GqlSchema(['name' => 'Nested lists', 'uid' => StringHelper::UUID(), 'isPublic' => true, 'scope' => $scope]);
$execute = static function(string $query) use ($app, $check, $schema): array {
    $app->gql->flushCaches();
    $app->gql->setActiveSchema($schema);
    $result = $app->gql->executeQuery($schema, $query);
    $check(empty($result['errors']), 'GraphQL execution failed: ' . json_encode($result['errors'] ?? []));

    return $result['data'];
};

$queries = 0;
YiiEvent::on(ElementQuery::class, ElementQuery::EVENT_BEFORE_PREPARE, static function() use (&$queries): void {
    $queries++;
});
$eagerLoads = 0;
YiiEvent::on(Elements::class, Elements::EVENT_BEFORE_EAGER_LOAD_ELEMENTS, static function(EagerLoadElementsEvent $event) use (&$eagerLoads): void {
    $eagerLoads += $event->elementType === Event::class ? 1 : 0;
});

$transaction = $app->db->beginTransaction();

try {
    $events = array_map($create, range(1, 6));
    $ids = array_column($events, 'id');
    $fields = 'id title sessions { id startDate event { id title } } ticketTypes { id title price event { id } } tickets { id title price sku }';
    $list = static function(array $ids, string $fields, string $extra = '') use ($execute): array {
        return $execute("{ eventsEvents(id: [" . implode(',', $ids) . "], orderBy: \"elements.id\"$extra) { $fields } }")['eventsEvents'];
    };

    // Looking an event up through its getters is how every nested list used to load.
    $expected = array_map(static function(Event $event): array {
        $event = Event::find()->id($event->id)->siteId($event->siteId)->one();

        return [
            array_map('strval', $event->getSessions()->ids()->values()->all()),
            array_map('strval', $event->getTicketTypes()->ids()->values()->all()),
            array_map('strval', $event->getTickets()->ids()->values()->all()),
        ];
    }, $events);

    $rows = $list($ids, $fields);
    $check(count($rows) === 6, 'Every event must be listed.');

    foreach ($rows as $i => $row) {
        $got = [array_column($row['sessions'], 'id'), array_column($row['ticketTypes'], 'id'), array_column($row['tickets'], 'id')];
        $check($got === $expected[$i] && count($got[0]) === 2 && count($got[1]) === 2 && count($got[2]) === 4, 'Each event must list its own enabled sessions, ticket types and tickets in order: ' . json_encode([$got, $expected[$i]]));
        $check(array_unique(array_column(array_column($row['sessions'], 'event'), 'id')) === [$row['id']] && array_unique(array_column(array_column($row['ticketTypes'], 'event'), 'id')) === [$row['id']], 'Nested sessions and ticket types must return their own event.');
    }

    $counts = [];
    $simple = 'id title sessions { id startDate } ticketTypes { id title price } tickets { id title price sku }';

    foreach ([2, 6] as $size) {
        $list(array_slice($ids, 0, $size), $simple);
        $queries = 0;
        $list(array_slice($ids, 0, $size), $simple);
        $counts[$size] = $queries;
    }

    $check($counts[2] === $counts[6], "Listing more events must not run more element queries; ran {$counts[2]} for 2 events and {$counts[6]} for 6.");
    $eagerLoads = 0;
    $single = $list([$ids[0]], $simple)[0];
    $check($eagerLoads === 0, 'A single event must load its own lists, which takes fewer queries.');
    $check($list($ids, $simple)[0] === $single && $eagerLoads === 1, 'Several events must load the same lists together.');

    // An Events field resolves once for each element, so it must leave events that are shared between elements alone.
    $info = (new ReflectionClass(ResolveInfo::class))->newInstanceWithoutConstructor();
    $info->fieldName = 'related';
    $info->path = ['related'];
    $info->fragments = [];
    $info->fieldNodes = [Parser::parse('{ related { sessions { id } tickets { id } } }')->definitions[0]->selectionSet->selections[0]];
    $related = ElementCollection::make(Event::find()->id($ids)->siteId($siteId)->all());
    $queries = $eagerLoads = 0;
    $check(EventResolver::resolve((object)['related' => $related], [], null, $info) === $related && $queries === 0 && $eagerLoads === 0, 'An Events field must not load the lists again for each element.');

    $denied = new GqlSchema(['name' => 'No events', 'uid' => StringHelper::UUID(), 'isPublic' => true, 'scope' => [$scope[1]]]);
    $app->gql->setActiveSchema($denied);
    $info->fieldName = 'eventsEvents';
    $info->path = ['eventsEvents'];
    $check(count(EventResolver::resolve(null, [], null, $info)) === 0, 'A schema without events must return nothing.');

    $fragment = $execute('query { eventsEvents(id: [' . implode(',', $ids) . '], orderBy: "elements.id") { ...Lists ... on EventInterface { offers: ticketTypes { id } } } } fragment Lists on EventInterface { dates: sessions { id } tickets { id } }')['eventsEvents'];

    foreach ($fragment as $i => $row) {
        $check([array_column($row['dates'], 'id'), array_column($row['offers'], 'id'), array_column($row['tickets'], 'id')] === $expected[$i], 'Aliases and fragments must return the same lists.');
    }

    $draft = $app->drafts->createDraft($events[0], User::find()->admin()->one()->id);
    $draft->title = 'Draft title';
    $save($draft);
    $drafted = $list([$draft->id], $fields, ', drafts: true')[0];
    $check(count($drafted['sessions']) === 2 && count($drafted['ticketTypes']) === 2, 'A draft must list its sessions and ticket types.');

    foreach ([...$drafted['sessions'], ...$drafted['ticketTypes']] as $row) {
        $check((int)$row['event']['id'] === $draft->id, 'The sessions and ticket types of a draft must return the draft.');
    }

    $revisionId = $app->revisions->createRevision($events[0], null, null, [], true);
    $revision = Event::find()->id($revisionId)->revisions(true)->siteId($siteId)->one();
    $listed = array_column($list([$revisionId], $fields, ', revisions: true')[0]['sessions'], 'id');
    $check($listed === array_map('strval', $revision->getSessions()->ids()->values()->all()), 'A revision must list the same sessions as its getter.');

    // Loading the lists in PHP keeps the event too, with no lookup for each one.
    $event = Event::find()->id($ids[0])->siteId($siteId)->with(['sessions', 'ticketTypes'])->one();
    $queries = 0;

    foreach ([...$event->getSessions(), ...$event->getTicketTypes()] as $element) {
        $check($element->getOwner() === $event && $element->getPrimaryOwner() === $event, 'Eager-loaded sessions and ticket types must share their event.');
    }

    $check($queries === 0, 'Reading the event of eager-loaded sessions and ticket types must not query for it.');

    if ($otherSiteId = array_map('intval', array_keys($type->getSiteSettings()))[1] ?? null) {
        $event = Event::find()->id($ids[0])->siteId($siteId)->with([['sessions', ['siteId' => $otherSiteId]], ['ticketTypes', ['siteId' => $otherSiteId]]])->one();
        $elements = [...$event->getSessions(), ...$event->getTicketTypes()];
        $check(count($elements) === 4 && array_unique(array_column($elements, 'siteId')) === [$otherSiteId], 'Sessions and ticket types loaded from another site must keep their site.');
        $check($elements[0]->getOwner()->siteId === $otherSiteId, 'A session loaded from another site must return the event on that site.');
    }
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks GraphQL nested event list checks on PHP " . PHP_VERSION . ".\n";
