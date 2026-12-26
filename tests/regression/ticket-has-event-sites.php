<?php

use craft\db\Query;
use craft\db\Table;
use craft\helpers\StringHelper;
use craft\models\GqlSchema;
use craft\models\Site;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\Events;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// Tickets aren't localized, so they only have a primary site row. The `hasEvent` param matches their events on whichever
// site the events are queried for, in PHP, Twig, GraphQL ticket queries and `resave/events-tickets`.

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
$newType = static function(string $name, array $sites) use ($service, $check): EventType {
    $handle = 'hasEvent' . $name . random_int(1000, 9999);
    $eventType = new EventType(['name' => $handle, 'handle' => $handle, 'ticketTitleFormat' => '{event.title} {type.title}']);
    $eventType->setSiteSettings(array_combine(array_column($sites, 'id'), array_map(static fn($site) => new EventTypeSite(['siteId' => $site->id, 'hasUrls' => false]), $sites)));
    $check($service->saveEventType($eventType), "The $name event type can be saved.");

    return $service->getEventTypeByHandle($handle);
};
// Creates an event with one ticket, and returns their IDs.
$newEvent = static function(string $title, EventType $eventType, $site) use ($save, $check): array {
    $event = new Event(['title' => $title, 'typeId' => $eventType->id, 'siteId' => $site->id, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $site->id, 'startDate' => new DateTime('+1 month 10:00'), 'endDate' => new DateTime('+1 month 12:00')]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $site->id, 'title' => 'Adult', 'price' => 25, 'capacity' => 20, 'minQty' => 2]));
    Event::find()->id($event->id)->siteId($site->id)->status(null)->one()->updateTickets();
    $ticketIds = Ticket::find()->eventId($event->id)->status(null)->ids();
    $check(count($ticketIds) === 1, "The $title event has one ticket.");

    return [(int)$event->id, (int)$ticketIds[0]];
};
$sorted = static function(array $ids): array {
    $ids = array_map('intval', $ids);
    sort($ids);

    return $ids;
};
$stored = static fn(int $id) => (new Query())->select(['p.sku', 'p.description', 'e.enabled'])->from(['p' => '{{%commerce_purchasables}}'])->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[p.id]]')->where(['p.id' => $id])->one();
// How many queries a ticket query's results take, once anything Craft remembers for the request has been loaded.
$app->db->enableProfiling = true;
$logger = Yii::getLogger();
$logger->flushInterval = PHP_INT_MAX;
$countQueries = static function(callable $query) use ($logger): int {
    $query()->all();
    $logger->messages = [];
    $query()->all();

    return count($logger->getProfiling(['yii\db\Command::query']));
};
$disableOn = static function(int $eventId, $site) use ($save): void {
    $event = Event::find()->id($eventId)->siteId($site->id)->status(null)->one();
    $event->setEnabledForSite(false);
    $save($event);
};
$transaction = $app->db->beginTransaction();

try {
    $bothType = $newType('Both', [$siteA, $siteB]);
    $onlyBType = $newType('OnlyB', [$siteB]);
    [$bothId, $bothTicket] = $newEvent('Both', $bothType, $siteA);
    [$hiddenId, $hiddenTicket] = $newEvent('Hidden on second', $bothType, $siteA);
    [$onlyBId, $onlyBTicket] = $newEvent('Second only', $onlyBType, $siteB);
    $hidden = Event::find()->id($hiddenId)->siteId($siteB->id)->status(null)->one();
    $hidden->setEnabledForSite(false);
    $save($hidden);

    // Its own title on the second site
    $event = Event::find()->id($bothId)->siteId($siteB->id)->one();
    $event->title = 'Beide';
    $save($event);
    $titles = static function(array $criteria) use ($bothId): array {
        $ticket = Ticket::find()->eventId($bothId)->hasEvent($criteria)->one();

        return [$ticket?->title, $ticket?->getEvent()?->siteId, $ticket?->getSession()?->siteId, $ticket?->getType()?->siteId];
    };

    // The documented param, on each site.
    $types = [$bothType->handle, $onlyBType->handle];
    $app->sites->setCurrentSite($siteA);
    $ids = $sorted(Ticket::find()->hasEvent(['type' => $types, 'status' => 'live'])->ids());
    $check($ids === [$bothTicket, $hiddenTicket], 'The primary site finds the tickets of its live events: ' . json_encode($ids));
    $app->sites->setCurrentSite($siteB);
    $ids = $sorted(Ticket::find()->hasEvent(['type' => $types, 'status' => 'live'])->ids());
    $check($ids === [$bothTicket, $onlyBTicket], 'The second site finds the tickets of its live events: ' . json_encode($ids));
    $ids = $sorted(Ticket::find()->hasEvent(Event::find()->typeId([$bothType->id, $onlyBType->id]))->ids());
    $check($ids === [$bothTicket, $onlyBTicket], 'An event query works the same: ' . json_encode($ids));
    $twig = $app->view->renderString('{{ craft.events.tickets().hasEvent({ type: types, status: "live" }).count() }}', ['types' => $types]);
    $check((int)$twig === 2, "Twig on the second site finds them: $twig");
    $ids = $sorted(Ticket::find()->hasEvent(['type' => $types, 'site' => $siteA->handle])->ids());
    $check($ids === [$bothTicket, $hiddenTicket], 'The event criteria’s own site is used: ' . json_encode($ids));
    $app->sites->setCurrentSite($siteA);
    $ids = $sorted(Ticket::find()->hasEvent(['type' => $types, 'site' => $siteB->handle])->ids());
    $check($ids === [$bothTicket, $onlyBTicket], 'The same from the primary site: ' . json_encode($ids));
    $ticket = Ticket::find()->id($onlyBTicket)->hasEvent(['type' => $types, 'site' => $siteB->handle])->one();
    $check($ticket?->title === 'Second only Adult' && $ticket->enabled && $ticket->getEvent()?->siteId === $siteB->id && $ticket->getSession()?->siteId === $siteB->id, 'A ticket whose event is only on the second site loads its event from there: ' . json_encode($ticket?->title));
    $check(Ticket::find()->id($onlyBTicket)->status(null)->one()?->getIsAvailable() === false, 'Without the param, it’s still not on sale from the primary site.');
    $check(Ticket::find()->hasEvent(['type' => $types, 'id' => 0])->ids() === [], 'Criteria that match no event find no tickets.');

    // GraphQL adds the param to every ticket query.
    $schema = new GqlSchema(['name' => 'Ticket sites', 'uid' => StringHelper::UUID(), 'isPublic' => true, 'scope' => ["eventsEventTypes.$bothType->uid:read", "eventsEventTypes.$onlyBType->uid:read", "sites.$siteA->uid:read", "sites.$siteB->uid:read"]]);
    $execute = static function(string $query) use ($app, $check, $schema): array {
        $app->gql->flushCaches();
        $app->gql->setActiveSchema($schema);
        $result = $app->gql->executeQuery($schema, $query);
        $check(empty($result['errors']), 'GraphQL execution failed: ' . json_encode($result['errors'] ?? []));

        return $result['data'];
    };
    $app->sites->setCurrentSite($siteB);
    $eventIds = "eventId: [$bothId, $hiddenId, $onlyBId]";
    $data = $execute("{ eventsTickets($eventIds) { id title } eventsTicketCount($eventIds) eventsTicket(eventId: $bothId) { id } }");
    $check($sorted(array_column($data['eventsTickets'], 'id')) === [$bothTicket, $onlyBTicket], 'GraphQL on the second site lists its tickets: ' . json_encode($data));
    $check((int)$data['eventsTicketCount'] === 2 && (int)$data['eventsTicket']['id'] === $bothTicket, 'GraphQL on the second site counts and finds them.');
    $app->sites->setCurrentSite($siteA);
    $data = $execute("{ a: eventsTickets($eventIds) { id } b: eventsTickets($eventIds, site: \"$siteB->handle\") { id } }");
    $check($sorted(array_column($data['a'], 'id')) === [$bothTicket, $hiddenTicket] && $sorted(array_column($data['b'], 'id')) === [$bothTicket, $onlyBTicket], 'GraphQL uses the `site` argument: ' . json_encode($data));
    $data = $execute("{ eventsTickets(eventId: $onlyBId, site: \"*\") { id title event { id title } session { id } type { title } } }")['eventsTickets'];
    $check(count($data) === 1 && $data[0]['title'] === 'Second only Adult' && $data[0]['event']['title'] === 'Second only' && $data[0]['session'] && $data[0]['type']['title'] === 'Adult', 'GraphQL returns the event of a ticket that’s only on the second site: ' . json_encode($data));
    $app->sites->setCurrentSite($siteB);
    $data = $execute("{ eventsTickets(eventId: [$bothId, $onlyBId], site: \"$siteA->handle\") { id title } }")['eventsTickets'];
    $check(array_column($data, 'title') === ['Both Adult'], 'GraphQL on the second site can ask for the primary site: ' . json_encode($data));
    $app->sites->setCurrentSite($siteA);

    // An event that's hidden on the current site, and live on the one that's asked for. The ticket was found through the
    // second site, so its event, session and ticket type come from there too.
    [$hiddenFirstId, $hiddenFirstTicket] = $newEvent('Hidden on first', $bothType, $siteA);
    $event = Event::find()->id($hiddenFirstId)->siteId($siteB->id)->one();
    $event->title = 'Shown on second';
    $save($event);
    $disableOn($hiddenFirstId, $siteA);
    $allIds = [$bothId, $hiddenId, $hiddenFirstId, $onlyBId];
    $check($sorted(Ticket::find()->eventId($allIds)->hasEvent(['status' => 'live'])->ids()) === [$bothTicket, $hiddenTicket], 'A listing for the current site leaves out the ticket of an event that’s hidden there.');

    foreach (['the second site' => $siteB->handle, 'every site' => '*'] as $label => $criteriaSite) {
        $tickets = Ticket::find()->eventId($allIds)->hasEvent(['status' => 'live', 'site' => $criteriaSite])->indexBy('id')->all();
        $expected = $criteriaSite === '*' ? [$bothTicket, $hiddenTicket, $onlyBTicket, $hiddenFirstTicket] : [$bothTicket, $onlyBTicket, $hiddenFirstTicket];
        $check($sorted(array_keys($tickets)) === $expected, "Asking for $label lists every live event’s ticket: " . json_encode(array_keys($tickets)));
        $ticket = $tickets[$hiddenFirstTicket];
        $check($ticket->title === 'Shown on second Adult' && $ticket->getStatus() === Ticket::STATUS_ENABLED, "Asking for $label gives the hidden event’s ticket its live title and status: " . json_encode([$ticket->title, $ticket->getStatus()]));
        $check([$ticket->getEvent()?->siteId, $ticket->getSession()?->siteId, $ticket->getType()?->siteId] === [$siteB->id, $siteB->id, $siteB->id], "Asking for $label loads the hidden event, its session and ticket type from the site it’s live on.");
        $bothSite = $criteriaSite === '*' ? $siteA : $siteB;
        $check($tickets[$bothTicket]->getEvent()?->siteId === $bothSite->id && $tickets[$onlyBTicket]->getEvent()?->siteId === $siteB->id, "Asking for $label loads events that are live on both sites from the right one.");
        $data = $execute("{ eventsTickets(eventId: $hiddenFirstId, site: \"$criteriaSite\") { id title event { title } session { id } type { title } } }")['eventsTickets'];
        $check(count($data) === 1 && $data[0]['title'] === 'Shown on second Adult' && ($data[0]['event']['title'] ?? null) === 'Shown on second' && $data[0]['session'] && ($data[0]['type']['title'] ?? null) === 'Adult', "GraphQL returns what the hidden event’s ticket belongs to when asked for $label: " . json_encode($data));
    }

    // One named site decides the language, whichever site it's asked from. Otherwise it's the current site's.
    foreach ([[$siteA, $siteB], [$siteB, $siteA]] as [$current, $other]) {
        $app->sites->setCurrentSite($current);
        $own = [$current->id === $siteA->id ? 'Both Adult' : 'Beide Adult', $current->id, $current->id, $current->id];
        $others = [$other->id === $siteA->id ? 'Both Adult' : 'Beide Adult', $other->id, $other->id, $other->id];

        foreach (['no site' => [], 'the current site' => ['site' => $current->handle], 'every site' => ['site' => '*'], 'both sites' => ['siteId' => [$siteA->id, $siteB->id]]] as $label => $criteria) {
            $check($titles($criteria) === $own, "Naming $label on $current->handle uses the current site: " . json_encode($titles($criteria)));
        }

        foreach (['a handle' => ['site' => $other->handle], 'an ID' => ['siteId' => $other->id], 'a list of one' => ['siteId' => [$other->id]], 'any status' => ['site' => $other->handle, 'status' => null]] as $label => $criteria) {
            $check($titles($criteria) === $others, "Naming the other site by $label on $current->handle uses that site: " . json_encode($titles($criteria)));
        }

        $data = $execute("{ own: eventsTickets(eventId: $bothId) { title } other: eventsTicket(eventId: $bothId, site: \"$other->handle\") { title event { title siteId } } }");
        $check($data['own'][0]['title'] === $own[0] && $data['other']['title'] === $others[0] && $data['other']['event'] === ['title' => $other->id === $siteA->id ? 'Both' : 'Beide', 'siteId' => $other->id], "GraphQL does the same on $current->handle: " . json_encode($data));
        $check(Ticket::find()->eventId($bothId)->hasEvent(['site' => $other->handle])->one()->getIsAvailable() === true, "A ticket shown for the other site can still be bought on $current->handle.");
    }

    // It's sold on the current site, so an event that's hidden there still can't be bought
    $app->sites->setCurrentSite($siteA);
    $check(Ticket::find()->eventId($hiddenFirstId)->hasEvent(['site' => $siteB->handle])->one()->getIsAvailable() === false, 'A ticket of an event that’s hidden on the current site isn’t on sale there.');
    $ticket = Ticket::find()->eventId($bothId)->hasEvent(['site' => $siteA->handle, 'status' => null])->one();
    $check($ticket->getEvent()->siteId === $siteA->id, 'Naming the current site keeps it.');

    // The criteria can be anything an event query takes.
    foreach (['order and limit' => ['orderBy' => 'startDate asc', 'limit' => 1], 'slug' => ['slug' => $event->slug]] as $label => $criteria) {
        $ticket = Ticket::find()->eventId($hiddenFirstId)->hasEvent(['site' => '*'] + $criteria)->one();
        $check($ticket?->title === 'Shown on second Adult' && $ticket->getEvent()?->siteId === $siteB->id, "Event criteria with a $label use the live site too: " . json_encode($ticket?->title));
    }

    // A schema that only allows the second site, asked from the primary one.
    $schemaB = new GqlSchema(['name' => 'Second site only', 'uid' => StringHelper::UUID(), 'isPublic' => true, 'scope' => ["eventsEventTypes.$bothType->uid:read", "sites.$siteB->uid:read"]]);
    $app->gql->flushCaches();
    $app->gql->setActiveSchema($schemaB);
    $data = $app->gql->executeQuery($schemaB, "{ eventsTickets(eventId: [$bothId, $hiddenFirstId], site: \"$siteB->handle\") { id event { siteId } } }");
    $check(empty($data['errors']) && array_map(static fn(array $ticket) => $ticket['event']['siteId'] ?? null, $data['data']['eventsTickets']) === [$siteB->id, $siteB->id], 'A schema for the second site only gets each ticket’s event from there: ' . json_encode($data));

    // An event type that isn't on the current site, with an event that's hidden on one of its two sites.
    $siteC = new Site(['groupId' => $siteB->groupId, 'name' => 'Third site', 'handle' => 'hasEventThird', 'language' => 'fr-FR', 'hasUrls' => false]);
    $check($app->sites->saveSite($siteC), 'A third site can be saved: ' . json_encode($siteC->getErrors()));
    $laterSitesType = $newType('LaterSites', [$siteB, $siteC]);
    [$laterId, $laterTicket] = $newEvent('Hidden on second of three', $laterSitesType, $siteB);
    $event = Event::find()->id($laterId)->siteId($siteC->id)->status(null)->one();
    $event->title = 'Shown on third';
    $save($event);
    $disableOn($laterId, $siteB);
    $ticket = Ticket::find()->eventId($laterId)->hasEvent(['status' => 'live', 'site' => '*'])->one();
    $check($ticket?->id === $laterTicket && $ticket->title === 'Shown on third Adult' && $ticket->getEvent()?->siteId === $siteC->id && $ticket->getStatus() === Ticket::STATUS_ENABLED, 'The event is loaded from the site it’s live on, out of the two it’s on: ' . json_encode([$ticket?->title, $ticket?->getEvent()?->siteId]));

    // GraphQL's `siteId: "*"` includes sites that are disabled for visitors, if the schema allows them. Craft
    // leaves those out of its site lists for site requests only, and this script counts as a console request otherwise.
    $laterOnlyType = $newType('ThirdOnly', [$siteC]);
    [$laterOnlyId, $laterOnlyTicket] = $newEvent('Third only', $laterOnlyType, $siteC);
    $siteC->enabled = false;
    $check($app->sites->saveSite($siteC), 'The third site can be disabled.');
    $app->request->setIsConsoleRequest(false);
    $check(!in_array($siteC->id, $app->sites->getAllSiteIds()), 'A site request leaves it out.');
    $schemaC = new GqlSchema(['name' => 'Every site', 'uid' => StringHelper::UUID(), 'isPublic' => true, 'scope' => [...array_map(static fn(EventType $eventType) => "eventsEventTypes.$eventType->uid:read", [$bothType, $laterSitesType, $laterOnlyType]), ...array_map(static fn($site) => "sites.$site->uid:read", [$siteA, $siteB, $siteC])]]);

    foreach (['"*"', $siteC->id] as $siteId) {
        $app->gql->flushCaches();
        $app->gql->setActiveSchema($schemaC);
        $data = $app->gql->executeQuery($schemaC, "{ eventsTickets(eventId: [$laterId, $laterOnlyId], siteId: $siteId) { title event { title siteId } session { id } type { title } } }");
        $check(empty($data['errors']), "GraphQL has no errors for a disabled site (siteId: $siteId): " . json_encode($data['errors'] ?? []));
        $tickets = array_column($data['data']['eventsTickets'], null, 'title');
        $check(count($tickets) === 2 && isset($tickets['Shown on third Adult'], $tickets['Third only Adult']), "The tickets have their titles (siteId: $siteId): " . json_encode($data));
        $check(!array_filter($tickets, static fn(array $ticket) => ($ticket['event']['siteId'] ?? null) !== $siteC->id || !$ticket['session'] || !$ticket['type']), "The tickets have their events (siteId: $siteId): " . json_encode($data));
    }

    $app->request->setIsConsoleRequest(true);
    $siteC->enabled = true;
    $siteB->enabled = false;
    $check($app->sites->saveSite($siteC) && $app->sites->saveSite($siteB), 'The second site can be disabled instead.');
    [$bothLaterId, $bothLaterTicket] = $newEvent('Second and third', $laterSitesType, $siteB);
    $app->request->setIsConsoleRequest(false);
    $ticket = Ticket::find()->eventId($bothLaterId)->hasEvent(['status' => 'live', 'siteId' => [$siteB->id, $siteC->id]])->one();
    $check($ticket?->id === $bothLaterTicket && $ticket->getEvent()?->siteId === $siteC->id, 'An enabled site is used before a disabled one: ' . json_encode($ticket?->getEvent()?->siteId));
    $app->request->setIsConsoleRequest(true);
    $siteB->enabled = true;
    $check($app->sites->saveSite($siteB), 'The second site can be enabled again.');

    // Finding those sites takes one more query for a result of any size, and none when only the current site is used.
    $current = $countQueries(static fn() => Ticket::find()->eventId($bothId)->hasEvent(['status' => 'live']));
    $named = $countQueries(static fn() => Ticket::find()->eventId($bothId)->hasEvent(['status' => 'live', 'site' => $siteA->handle]));
    $plain = $countQueries(static fn() => Ticket::find()->eventId($bothId));
    $check($current === $plain && $named === $plain, "Tickets for the current site take no extra queries: $plain, $current, $named");
    $other = $countQueries(static fn() => Ticket::find()->eventId($allIds)->hasEvent(['status' => 'live', 'site' => $siteB->handle]));
    $check($other === $plain, "Neither do tickets for another site: $plain, $other");
    $one = $countQueries(static fn() => Ticket::find()->eventId($hiddenFirstId)->hasEvent(['status' => 'live', 'site' => '*']));
    $many = $countQueries(static fn() => Ticket::find()->eventId([...$allIds, $laterId])->hasEvent(['status' => 'live', 'site' => '*']));
    $check($one === $plain + 1 && $many === $one, "Tickets for other sites take one more, however many there are: $plain, $one, $many");

    // What `craft resave/events-tickets` does, from the primary site.
    $before = $stored($onlyBTicket);
    $sites = (new Query())->select(['siteId'])->from(Table::ELEMENTS_SITES)->where(['elementId' => $onlyBTicket])->orderBy(['siteId' => SORT_ASC])->column();

    foreach ([$bothType, $onlyBType] as $eventType) {
        $service->getEventTypeById($eventType->id)->ticketSkuFormat = 'EV{event.id}-{type.title}';
    }

    $resave = static fn() => Ticket::find()->eventId([$bothId, $hiddenId, $onlyBId])->hasEvent(['status' => null, 'site' => '*'])->siteId('*')->unique()->status(null)->drafts(null)->provisionalDrafts(null);
    $check($sorted($resave()->ids()) === [$bothTicket, $hiddenTicket, $onlyBTicket], 'The resave finds every ticket: ' . json_encode($sorted($resave()->ids())));
    $app->elements->resaveElements($resave(), false, true);
    $check($stored($bothTicket)['sku'] === "EV$bothId-Adult", 'A ticket for both sites gets the new SKU: ' . json_encode($stored($bothTicket)));
    $after = $stored($onlyBTicket);
    $check($after['sku'] === "EV$onlyBId-Adult", 'A ticket for the second site only gets the new SKU: ' . json_encode($after));
    $check($stored($bothTicket)['description'] === 'Both Adult', 'A ticket for both sites keeps the primary site’s description.');
    $check($after['description'] === 'Second only Adult' && $after['description'] === $before['description'] && (bool)$after['enabled'] && (bool)$before['enabled'], 'It keeps its description and stays enabled: ' . json_encode([$before, $after]));
    $check((new Query())->select(['siteId'])->from(Table::ELEMENTS_SITES)->where(['elementId' => $onlyBTicket])->orderBy(['siteId' => SORT_ASC])->column() === $sites, 'It keeps its site rows.');
    $check((int)(new Query())->select(['minQty'])->from('{{%commerce_purchasables_stores}}')->where(['purchasableId' => $onlyBTicket])->min('[[minQty]]') === 2, 'It keeps its ticket type’s minimum quantity.');
    $app->sites->setCurrentSite($siteB);
    $ticket = Ticket::find()->id($onlyBTicket)->one();
    $check($ticket !== null && $ticket->title === 'Second only Adult' && $ticket->getIsAvailable(), 'It’s still on sale on its own site.');
    $app->sites->setCurrentSite($siteA);

    // Tickets of an event in the trash stay out of the resave.
    $check($app->elements->deleteElement(Event::find()->id($onlyBId)->siteId($siteB->id)->one()), 'Trash the second site’s event.');
    $check($sorted($resave()->ids()) === [$bothTicket, $hiddenTicket], 'A trashed event’s ticket isn’t resaved.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks ticket hasEvent site checks on PHP " . PHP_VERSION . ".\n";
