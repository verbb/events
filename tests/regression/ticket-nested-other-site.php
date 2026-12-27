<?php

use craft\helpers\StringHelper;
use craft\models\GqlSchema;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\Events;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// The tickets of an event, session or ticket type loaded from another site come from that site too, not the current one.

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

$siteA = $app->sites->getPrimarySite();
$siteB = null;

foreach ($app->sites->getAllSites() as $site) {
    if (!$site->primary) {
        $siteB = $site;
        break;
    }
}

if (!$siteB) {
    echo json_encode(['skipped' => 'A second site is required.']), "\n";
    return;
}

$app->projectConfig->writeYamlAutomatically = false;
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$service = Events::$plugin->getEventTypes();
$newType = static function(array $sites) use ($service, $check): EventType {
    $handle = 'siteType' . random_int(10000, 99999);
    $eventType = new EventType(['name' => $handle, 'handle' => $handle, 'ticketTitleFormat' => '{event.title} {type.title}', 'purchasedTicketTitleFormat' => '{event.title}']);
    $eventType->setSiteSettings(array_combine(array_column($sites, 'id'), array_map(static fn($site) => new EventTypeSite(['siteId' => $site->id, 'hasUrls' => false]), $sites)));
    $check($service->saveEventType($eventType), 'The event type can be saved.');

    return $service->getEventTypeByHandle($handle);
};
$newEvent = static function(string $title, EventType $eventType, $site) use ($save): Event {
    $event = new Event(['title' => $title, 'typeId' => $eventType->id, 'siteId' => $site->id, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $site->id, 'startDate' => new DateTime('+1 month 10:00'), 'endDate' => new DateTime('+1 month 12:00')]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $site->id, 'title' => 'Adult', 'price' => 25, 'capacity' => 20]));
    Event::find()->id($event->id)->siteId($site->id)->status(null)->one()->updateTickets();

    return Event::find()->id($event->id)->siteId($site->id)->status(null)->one();
};
$transaction = $app->db->beginTransaction();

try {
    $type = $newType([$siteA, $siteB]);
    $ids = [];

    foreach (['One', 'Two'] as $title) {
        $event = $newEvent($title, $type, $siteA);
        $ids[] = $event->id;

        foreach ([Event::find()->id($event->id), TicketType::find()->ownerId($event->id)] as $query) {
            $element = $query->siteId($siteB->id)->status(null)->one();
            $element->title .= ' B';
            $save($element);
        }
    }

    $app->sites->setCurrentSite($siteA);
    $titles = static fn($tickets): array => array_values(array_map(static fn(Ticket $ticket) => $ticket->title, $tickets->all()));
    $get = static fn(string $class, $site) => $class::find()->siteId($site->id)->status(null)->{$class === Event::class ? 'id' : 'ownerId'}($ids[0])->one();

    foreach ([Event::class, Session::class, TicketType::class] as $class) {
        $ticket = $get($class, $siteB)->getTickets()->first();
        $parents = [$ticket?->getEvent()?->siteId, $ticket?->getSession()?->siteId, $ticket?->getType()?->siteId];
        $check($ticket?->title === 'One B Adult B' && $parents === [$siteB->id, $siteB->id, $siteB->id], $class::displayName() . ' tickets come from its own site: ' . json_encode([$ticket?->title, $parents]));
        $check($titles($get($class, $siteA)->getTickets()) === ['One Adult'], $class::displayName() . ' tickets on the current site don’t change.');
        $check($titles($get($class, $siteB)->getAvailableTickets()) === ['One B Adult B'], $class::displayName() . ' tickets are still available.');
    }

    // Eager-loaded tickets match
    $eager = static fn($siteId): array => array_map(static fn(Event $event) => $titles($event->getTickets()), Event::find()->id($ids)->siteId($siteId)->orderBy(['elements.id' => SORT_ASC, 'elements_sites.siteId' => SORT_ASC])->with(['tickets'])->all());
    $check($eager($siteB->id) === [['One B Adult B'], ['Two B Adult B']], 'Eager-loaded tickets come from their event’s site: ' . json_encode($eager($siteB->id)));
    $check($eager([$siteA->id, $siteB->id]) === [['One Adult'], ['One B Adult B'], ['Two Adult'], ['Two B Adult B']], 'Events from several sites each get their own: ' . json_encode($eager([$siteA->id, $siteB->id])));

    // A session that's disabled on the event's site has no tickets to list there, and the current site doesn't matter
    $session = Session::find()->ownerId($ids[1])->siteId($siteA->id)->one();
    $session->setEnabledForSite([$siteA->id => false, $siteB->id => true]);
    $save($session);
    $event = static fn($site): Event => Event::find()->id($ids[1])->siteId($site->id)->one();
    $check($titles($event($siteB)->getTickets()) === ['Two B Adult B'] && $titles($event($siteA)->getTickets()) === [], 'Tickets are listed by their session’s status on the event’s site.');
    $check($event($siteB)->getAvailableTickets()->isEmpty(), 'They’re still only on sale where the visitor is.');

    // GraphQL
    $scope = ["eventsEventTypes.$type->uid:read", "sites.$siteB->uid:read"];
    $schema = new GqlSchema(['name' => 'Nested tickets', 'uid' => StringHelper::UUID(), 'isPublic' => true, 'scope' => $scope]);
    $execute = static function(string $query) use ($app, $schema, $check): array {
        $app->gql->flushCaches();
        $app->gql->setActiveSchema($schema);
        $result = $app->gql->executeQuery($schema, $query);
        $check(empty($result['errors']), 'GraphQL works: ' . json_encode($result['errors'] ?? []));

        return $result['data'];
    };
    $row = $execute("{ eventsEvent(id: $ids[0], site: \"$siteB->handle\") { title tickets { title event { title } } } }")['eventsEvent'];
    $check($row === ['title' => 'One B', 'tickets' => [['title' => 'One B Adult B', 'event' => ['title' => 'One B']]]], 'A GraphQL event’s tickets come from its site: ' . json_encode($row));
    $rows = $execute('{ eventsEvents(id: [' . implode(',', $ids) . "], site: \"$siteB->handle\", orderBy: \"elements.id\") { tickets { title } } }")['eventsEvents'];
    $check(array_column(array_merge(...array_column($rows, 'tickets')), 'title') === ['One B Adult B', 'Two B Adult B'], 'So do the tickets of several events: ' . json_encode($rows));

    // From the second site
    $app->sites->setCurrentSite($siteB);
    $check($titles($get(Event::class, $siteB)->getTickets()) === ['One B Adult B'] && $titles($get(Event::class, $siteA)->getTickets()) === ['One Adult'], 'It works the same way from the second site.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks nested other site ticket checks on PHP " . PHP_VERSION . ".\n";
