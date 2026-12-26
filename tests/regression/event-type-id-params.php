<?php

use craft\elements\User;
use craft\mcp\capabilities\Elements as ElementTools;
use craft\mcp\elements\ElementAdapterRegistry;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Server\RequestContext;
use Mcp\Server\Session\InMemorySessionStore;
use Mcp\Server\Session\Session as McpSession;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;
use verbb\events\Events;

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
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'An explicitly named disposable database is required.');
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$siteId = $app->sites->getPrimarySite()->id;
$app->sites->setCurrentSite($siteId);
$types = array_values(array_filter(Events::$plugin->getEventTypes()->getAllEventTypes(), static fn($type) => isset($type->getSiteSettings()[$siteId])));
$check(count($types) >= 2, 'Two event types on the primary site are required.');
[$typeId, $otherTypeId] = [(int)$types[0]->id, (int)$types[1]->id];
$transaction = $app->db->beginTransaction();

try {
    $eventIds = [];

    foreach ([$typeId, $otherTypeId] as $id) {
        $event = new Event(['typeId' => $id, 'siteId' => $siteId, 'title' => 'Event type criteria', 'postDate' => new DateTime('-1 day')]);
        $save($event);
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+3 months'), 'endDate' => new DateTime('+3 months +2 hours')]));
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'General', 'price' => 10, 'capacity' => 5]));
        $eventIds[$id] = (int)$event->id;
    }

    foreach ([Session::class => 'sessions', TicketType::class => 'ticketTypes'] as $class => $variable) {
        $find = static fn() => $class::find()->siteId($siteId)->status(null)->eventId(array_values($eventIds));
        $events = static function($query): array {
            $ids = array_map(static fn($element): int => (int)$element->getOwnerId(), $query->all());
            sort($ids);

            return $ids;
        };
        $both = array_values($eventIds);
        sort($both);

        foreach ([
            'an ID' => [$typeId, [$eventIds[$typeId]]],
            'a string ID' => [(string)$otherTypeId, [$eventIds[$otherTypeId]]],
            'a list' => [[$typeId, $otherTypeId], $both],
            'a negated ID' => ["not $typeId", [$eventIds[$otherTypeId]]],
            'a negated list' => [['not', $typeId, $otherTypeId], []],
            'a missing ID' => [99999999, []],
            'an empty list' => [[], []],
            'null' => [null, $both],
        ] as $label => [$value, $expected]) {
            $check($events($find()->typeId($value)) === $expected, "$variable typeId() with $label.");
            $check((int)$find()->typeId($value)->count() === count($expected), "$variable typeId() count with $label.");
        }

        $check($events(Craft::configure($find(), ['typeId' => $typeId])) === [$eventIds[$typeId]], "$variable typeId as a criterion.");
        $output = $app->view->renderString("{{ craft.events.$variable({ typeId: type, eventId: events, status: null }).count() }}", ['type' => $typeId, 'events' => $both]);
        $check($output === '1', "$variable typeId in Twig: $output");
    }

    // What an AI client sends, where the site has Craft's MCP server
    if (class_exists(ElementAdapterRegistry::class)) {
        $app->user->setIdentity(User::find()->admin()->status(null)->one());
        $tools = $app->get('mcp')->getCapabilityContainer()->get(ElementTools::class);
        $first = (new ReflectionMethod($tools, 'list'))->getParameters()[0]->getType();
        $list = static function(string $type, array $criteria) use ($tools, $first): array {
            $arguments = ['type' => $type, 'criteria' => $criteria];

            // Craft 5.12.1 added a request context argument
            if ($first instanceof ReflectionNamedType && $first->getName() === RequestContext::class) {
                $arguments = ['context' => new RequestContext(new McpSession(new InMemorySessionStore()), new CallToolRequest('elements_list', $arguments)), ...$arguments];
            }

            return array_map('intval', array_column($tools->list(...$arguments)->structuredContent['elements'], 'eventId'));
        };

        foreach (['events-sessions', 'events-ticket-types'] as $type) {
            $schema = $app->get('mcp')->getElementAdapterRegistry()->find($type)->schema();
            $check(isset($schema['criteria']['properties']['typeId']), "$type offers typeId.");
            $check($list($type, ['typeId' => $typeId, 'eventId' => $both]) === [$eventIds[$typeId]], "$type can be listed by event type.");
            $listed = $list($type, ['typeId' => [$typeId, $otherTypeId], 'eventId' => $both]);
            sort($listed);
            $check($listed === $both, "$type can be listed by several event types.");
        }
    }
} finally {
    $transaction->rollBack();
}

echo "Event type ID param checks passed: $checks\n";
