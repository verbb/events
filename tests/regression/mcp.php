<?php

use craft\commerce\elements\Order;
use craft\commerce\Plugin as Commerce;
use craft\controllers\McpController;
use craft\elements\User;
use craft\events\RegisterComponentTypesEvent;
use craft\mcp\capabilities\Elements as ElementTools;
use craft\mcp\capabilities\Search as SearchTools;
use craft\mcp\CapabilityDiscovery;
use craft\mcp\elements\ElementAdapterRegistry;
use craft\services\Mcp;
use Mcp\Capability\Discovery\DiscovererInterface;
use Mcp\Capability\Discovery\DiscoveryState;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Server\RequestContext;
use Mcp\Server\Session\InMemorySessionStore;
use Mcp\Server\Session\Session as McpSession;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\integrations\mcp\EventMcpAdapter;
use verbb\events\integrations\mcp\EventMcpTools;
use verbb\events\integrations\mcp\SessionMcpAdapter;
use verbb\events\integrations\mcp\TicketMcpTools;
use verbb\events\integrations\mcp\TicketTypeMcpAdapter;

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

if (!class_exists(ElementAdapterRegistry::class)) {
    echo json_encode(['skipped' => 'Craft’s MCP server needs Craft 5.12 or later.']), "\n";
    return;
}

$throws = static function(callable $run, string $contains, string $message) use ($check): void {
    try {
        $run();
    } catch (ToolCallException $e) {
        $check(str_contains($e->getMessage(), $contains), "$message (got “{$e->getMessage()}”)");
        return;
    }

    $check(false, "$message (nothing was thrown)");
};
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};

$mcp = $app->get('mcp');
$container = $mcp->getCapabilityContainer();
$registry = $mcp->getElementAdapterRegistry();
$elementTools = $container->get(ElementTools::class);
// Craft 5.12.1 added a request context argument to the list and search tools.
$call = static function(object $tools, string $method, string $tool, array $arguments): array {
    $first = (new ReflectionMethod($tools, $method))->getParameters()[0]->getType();

    if ($first instanceof ReflectionNamedType && $first->getName() === RequestContext::class) {
        $arguments = ['context' => new RequestContext(new McpSession(new InMemorySessionStore()), new CallToolRequest($tool, $arguments)), ...$arguments];
    }

    return $tools->$method(...$arguments)->structuredContent;
};
$list = static fn(string $type, array $criteria) => $call($elementTools, 'list', 'elements_list', ['type' => $type, 'criteria' => $criteria]);
$eventTools = static fn(): EventMcpTools => $container->get(EventMcpTools::class);
$ticketTools = static fn(): TicketMcpTools => $container->get(TicketMcpTools::class);

// Fixture users are created inside the rolled-back transaction, with only the permissions each case grants.
$user = static function(array $permissions) use ($app, $save): User {
    $user = new User(['username' => uniqid('mcp-'), 'email' => uniqid('mcp-') . '@example.test']);
    $save($user);
    $app->userPermissions->saveUserPermissions($user->id, $permissions);

    return User::find()->id($user->id)->one();
};
$actAs = static fn(?User $user) => $app->user->setIdentity($user);
$inMcpRequest = static function(bool $active) use ($app): void {
    $app->controller = $active ? new McpController('mcp', $app) : null;
};

$types = array_slice(Events::$plugin->getEventTypes()->getAllEventTypes(), 0, 2);
$check(count($types) === 2, 'Two event types are required.');
$siteId = $app->sites->getPrimarySite()->id;
$site = $app->sites->getSiteById($siteId);
$check(isset($types[0]->getSiteSettings()[$siteId], $types[1]->getSiteSettings()[$siteId]), 'Both event types must support the primary site.');
$app->sites->setCurrentSite($siteId);
$admin = User::find()->admin()->status(null)->one();
$check($admin !== null, 'An admin user is required.');
$app->projectConfig->writeYamlAutomatically = false;
$transaction = $app->db->beginTransaction();

try {
    $actAs($admin);

    // Registration
    $check(array_intersect(['events', 'events-sessions', 'events-ticket-types'], $registry->handles()) === ['events', 'events-sessions', 'events-ticket-types'], 'Events registers its three element adapters.');
    $check($registry->find('event') instanceof EventMcpAdapter && $registry->find('session') instanceof SessionMcpAdapter && $registry->find('ticketType') instanceof TicketTypeMcpAdapter, 'Event, session and ticket type reference handles resolve to the Events adapters.');
    $check(in_array(EventMcpTools::class, $mcp->getCapabilityRegistry()->types(), true) && in_array(TicketMcpTools::class, $mcp->getCapabilityRegistry()->types(), true), 'Events registers both capability classes while Commerce is enabled.');

    $tools = $mcp->getCapabilityRegistry()->definitions()->getTools();
    $readOnly = static fn(string $name) => $tools[$name]->tool->annotations?->readOnlyHint === true;
    $check($readOnly('events_event_types_list') && $readOnly('events_sales_summary') && $readOnly('events_purchased_tickets_list'), 'Lookup tools are read-only.');
    $check(!$readOnly('events_purchased_tickets_check_in') && !$readOnly('events_purchased_tickets_check_out'), 'Check-in and check-out are writes.');

    // A read-only connection sees the lookups but not check-in or check-out.
    $discovery = new CapabilityDiscovery($app->config->general, $mcp->getCapabilityRegistry(), new class implements DiscovererInterface {
        public function discover(string $basePath, array $directories, array $excludeDirs = [], array $namePatterns = self::DEFAULT_NAME_PATERNS): DiscoveryState
        {
            return new DiscoveryState();
        }
    });
    $scopes = $mcp->tokenScopes;
    $mcp->tokenScopes = [Mcp::SCOPE_READ];
    $readTools = array_keys($discovery->discover('', [])->getTools());
    $mcp->tokenScopes = [Mcp::SCOPE_READ, Mcp::SCOPE_WRITE];
    $writeTools = array_keys($discovery->discover('', [])->getTools());
    $mcp->tokenScopes = $scopes;
    $check(in_array('events_sales_summary', $readTools, true) && in_array('events_purchased_tickets_list', $readTools, true) && !in_array('events_purchased_tickets_check_in', $readTools, true) && !in_array('events_purchased_tickets_check_out', $readTools, true), 'A read-only token gets the lookups only.');
    $check(in_array('events_purchased_tickets_check_in', $writeTools, true), 'A write token gets check-in.');

    // Without Commerce, events and sessions keep working and ticketing is simply absent.
    $plugins = new ReflectionProperty($app->plugins, '_storedPluginInfo');
    $pluginInfo = $plugins->getValue($app->plugins);
    $plugins->setValue($app->plugins, ['commerce' => ['enabled' => false] + $pluginInfo['commerce']] + $pluginInfo);

    try {
        $check(!$app->plugins->isPluginEnabled('commerce'), 'Commerce is disabled for the next checks.');
        $withoutCommerce = new ElementAdapterRegistry();
        $check(in_array('events', $withoutCommerce->handles(), true) && in_array('events-sessions', $withoutCommerce->handles(), true) && !in_array('events-ticket-types', $withoutCommerce->handles(), true), 'Without Commerce, only the event and session adapters register.');
        $capabilities = new RegisterComponentTypesEvent();
        $mcp->trigger(Mcp::EVENT_REGISTER_CAPABILITY_TYPES, $capabilities);
        $check(in_array(EventMcpTools::class, $capabilities->types, true) && !in_array(TicketMcpTools::class, $capabilities->types, true), 'Without Commerce, the ticketing tools are not registered.');
        $check(!isset($registry->find('events')->schema()['updateAttributes']['properties']['updateTickets']), 'Without Commerce, events do not offer ticket updates.');
        $check($eventTools()->listEventTypes()['ticketing'] === false, 'The event type list reports ticketing as unavailable.');

        $created = $registry->find('events')->create(['typeId' => $types[0]->id, 'title' => 'No Commerce event'], [], $admin);
        $sessionCreated = $registry->find('events-sessions')->create(['eventId' => $created['element']['id'], 'startDate' => '2030-01-01T10:00:00+00:00', 'endDate' => '2030-01-01T12:00:00+00:00'], [], $admin);
        $check(Session::find()->id($sessionCreated['element']['id'])->one()?->getPrimaryOwnerId() === $created['element']['id'], 'Events and sessions can be created without Commerce.');
    } finally {
        $plugins->setValue($app->plugins, $pluginInfo);
    }

    // Events and sessions, as an admin
    $events = $registry->find('events');
    $sessions = $registry->find('events-sessions');
    $created = $events->create(['typeHandle' => $types[0]->handle, 'title' => 'MCP event', 'capacity' => 50], [], $admin);
    $event = Event::find()->id($created['element']['id'])->status(null)->one();
    $check($event?->typeId === $types[0]->id && (int)$event->siteId === $siteId && $created['element']['eventType'] === $types[0]->handle, 'Events are created from an event type handle on the primary site.');
    $throws(fn() => $events->create(['title' => 'No type'], [], $admin), 'exactly one of: typeId, typeHandle', 'A new event needs an event type.');
    $throws(fn() => $events->create(['typeHandle' => 'missing-type', 'title' => 'Bad type'], [], $admin), 'No event type exists', 'Unknown event types are refused.');
    $check($events->fieldSchemaElement(null, ['typeId' => $types[0]->id], $admin)->fieldLayoutId === $types[0]->fieldLayoutId, 'The field schema for a new event uses its event type’s layout.');

    $events->update($event, ['title' => 'MCP event renamed', 'capacity' => null, 'postDate' => '2026-01-01T00:00:00+00:00'], [], $admin);
    $event = Event::find()->id($event->id)->status(null)->one();
    $check($event->title === 'MCP event renamed' && $event->capacity === null && $event->postDate->format('Y-m-d') === '2026-01-01', 'Event attributes update.');
    $throws(fn() => $elementTools->update('events', $event->id, null, null, ['typeId' => $types[1]->id]), 'typeId', 'An event’s type can’t be changed through MCP.');

    $first = $sessions->create(['eventId' => $event->id, 'startDate' => '2030-03-01T09:00:00+00:00', 'endDate' => '2030-03-01T17:00:00+00:00', 'capacity' => 10], [], $admin)['element'];
    $second = $sessions->create(['eventId' => $event->id, 'startDate' => '2030-03-02T09:00:00+00:00', 'endDate' => '2030-03-02T17:00:00+00:00'], [], $admin)['element'];
    $check($first['eventId'] === $event->id && $first['capacity'] === 10 && $first['title'] !== null && $first['title'] !== '', 'Sessions are created on their event with a generated title.');
    $throws(fn() => $sessions->create(['startDate' => '2030-03-01T09:00:00+00:00', 'endDate' => '2030-03-01T17:00:00+00:00'], [], $admin), 'Provide eventId', 'A new session needs an event.');
    $throws(fn() => $sessions->create(['eventId' => $event->id, 'startDate' => 'not a date', 'endDate' => '2030-03-01T17:00:00+00:00'], [], $admin), 'Invalid startDate', 'Invalid session dates are refused.');
    $sessions->update(Session::find()->id($second['id'])->one(), ['capacity' => 40, 'allDay' => true], [], $admin);
    $check(Session::find()->id($second['id'])->one()->capacity === 40, 'Session attributes update.');
    $check(array_column($list('events-sessions', ['eventId' => $event->id])['elements'], 'id') === [$first['id'], $second['id']], 'Sessions list by event.');

    $check($elementTools->delete('events-sessions', $second['id'])['deleted'] === true && !Session::find()->id($second['id'])->exists(), 'Sessions can be deleted.');
    $check($elementTools->restore('events-sessions', $second['id'])['restored'] === true && Session::find()->id($second['id'])->exists(), 'Sessions can be restored.');
    $sessions->update(Session::find()->id($second['id'])->one(), ['capacity' => null], [], $admin);
    $check(Session::find()->id($second['id'])->one()->capacity === null, 'A session limit can be cleared.');

    // Ticket types are read-only
    $standard = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Standard', 'price' => 25, 'capacity' => 20]);
    $save($standard);
    $pair = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Pair', 'price' => 40, 'capacity' => 6, 'seatsPerTicket' => 2]);
    $save($pair);
    $ticketTypes = $registry->find('events-ticket-types');
    $listedTypes = $list('events-ticket-types', ['eventId' => $event->id])['elements'];
    $check(array_column($listedTypes, 'title') === ['Standard', 'Pair'] && $listedTypes[1]['seatsPerTicket'] === 2 && (float)$listedTypes[0]['price'] === 25.0, 'Ticket types list with their price and seats.');
    $throws(fn() => $ticketTypes->update($standard, [], [], $admin), 'read-only', 'Ticket types can’t be updated.');
    $throws(fn() => $elementTools->validate('events-ticket-types', $standard->id, null, null, [], ['plainText' => 'x']), 'read-only', 'Ticket type changes can’t be validated for saving.');
    $throws(fn() => $ticketTypes->fieldSchemaElement($standard, [], $admin), 'read-only', 'Ticket types have no writable field schema.');
    $throws(fn() => $elementTools->delete('events-ticket-types', $standard->id), 'not found', 'Ticket types can’t be deleted.');
    $throws(fn() => $elementTools->create('events-ticket-types', ['title' => 'New']), 'not supported', 'Ticket types can’t be created.');

    $spare = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Spare', 'price' => 5]);
    $save($spare);
    $app->elements->deleteElement($spare);
    $inMcpRequest(true);
    $throws(fn() => $elementTools->restore('events-ticket-types', $spare->id), 'not found', 'Deleted ticket types can’t be restored through MCP.');
    $inMcpRequest(false);
    $check($app->elements->canSave($standard, $admin), 'Ticket types stay editable outside MCP.');

    // Ticket sales against capacity
    $event->updateTickets();
    $tickets = Ticket::find()->eventId($event->id)->status(null)->all();
    $check(count($tickets) === 4, 'Two sessions and two ticket types generate four tickets.');
    $ticketFor = static fn(int $sessionId, TicketType $type) => current(array_filter($tickets, fn(Ticket $ticket) => $ticket->sessionId === $sessionId && $ticket->typeId === $type->id));
    $order = new Order(['storeId' => Commerce::getInstance()->getStores()->getPrimaryStore()->id]);
    $order->number = Commerce::getInstance()->getCarts()->generateCartNumber();
    $order->reference = 'MCP-' . strtoupper(substr(uniqid(), -6));
    $order->setEmail('mcp-attendee@example.test');
    $save($order);
    $purchase = static function(Ticket $ticket, ?int $orderId = null) use ($event, $save): PurchasedTicket {
        $purchase = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $ticket->sessionId, 'ticketTypeId' => $ticket->typeId, 'ticketId' => $ticket->id, 'orderId' => $orderId, 'checkedIn' => false]);
        $save($purchase);

        return $purchase;
    };
    $purchases = [];

    foreach ([[$first['id'], $standard, 3], [$first['id'], $pair, 1], [$second['id'], $standard, 2]] as [$sessionId, $type, $count]) {
        for ($i = 0; $i < $count; $i++) {
            $purchases[] = $purchase($ticketFor($sessionId, $type), $i === 0 ? $order->id : null);
        }
    }

    Events::$plugin->getPurchasedTickets()->clearCountCaches();
    $summary = $ticketTools()->salesSummary($event->id);
    $byId = array_column($summary['sessions'], null, 'id');
    $firstPair = current(array_filter($byId[$first['id']]['tickets'], fn($row) => $row['ticketTypeId'] === $pair->id));
    $check($summary['event']['purchasedSeats'] === 7 && $summary['event']['capacity'] === null, 'The event counts purchased seats, including multi-seat tickets.');
    $check($byId[$first['id']]['purchasedSeats'] === 5 && $byId[$first['id']]['remainingSeats'] === 5, 'A session limit caps its remaining seats.');
    $check($firstPair['soldTickets'] === 1 && $firstPair['soldSeats'] === 2 && $firstPair['remainingTickets'] === 2 && $firstPair['remainingSeats'] === 4, 'Multi-seat tickets report tickets and seats separately.');
    $check($byId[$second['id']]['remainingSeats'] === 24 && $summary['event']['remainingSeats'] === 29, 'Sessions without a limit add up their tickets’ remaining seats.');
    $check(count($ticketTools()->salesSummary($event->id, $first['id'])['sessions']) === 1, 'The summary can be limited to one session.');
    $throws(fn() => $ticketTools()->salesSummary($event->id, 999999999), 'not found', 'Sessions of other events are refused.');

    $event->capacity = 12;
    $save($event);
    Events::$plugin->getPurchasedTickets()->clearCountCaches();
    $check($ticketTools()->salesSummary($event->id)['event']['remainingSeats'] === 5, 'An event capacity caps the event’s remaining seats.');

    $pair->capacity = null;
    $save($pair);
    $event->capacity = null;
    $save($event);
    Events::$plugin->getPurchasedTickets()->clearCountCaches();
    $unlimited = $ticketTools()->salesSummary($event->id);
    $check($unlimited['event']['remainingSeats'] === null && array_column($unlimited['sessions'], 'remainingSeats', 'id')[$second['id']] === null, 'Unlimited tickets make remaining seats unlimited.');

    // Purchased ticket lookup
    $found = $ticketTools()->listPurchasedTickets(eventId: $event->id, limit: 4);
    $check($found['count'] === 4 && $found['nextOffset'] === 4, 'Purchased tickets page by event.');
    $check(count($ticketTools()->listPurchasedTickets(eventId: $event->id, offset: 4)['purchasedTickets']) === 2, 'The next page holds the rest.');
    $check($ticketTools()->listPurchasedTickets(sessionId: $second['id'])['count'] === 2, 'Purchased tickets filter by session.');
    $check($ticketTools()->listPurchasedTickets(eventId: $event->id, ticketTypeId: $pair->id)['count'] === 1, 'Purchased tickets filter by ticket type.');
    $byUid = $ticketTools()->listPurchasedTickets(uid: $purchases[0]->uid)['purchasedTickets'];
    $check(count($byUid) === 1 && $byUid[0]['id'] === $purchases[0]->id && $byUid[0]['session']['id'] === $first['id'] && $byUid[0]['ticketType']['title'] === 'Standard', 'A QR code UID finds its ticket with its session and ticket type.');
    $byEmail = $ticketTools()->listPurchasedTickets(email: 'mcp-attendee@example.test')['purchasedTickets'];
    $check(count($byEmail) === 3 && $byEmail[0]['customer']['email'] === 'mcp-attendee@example.test' && $byEmail[0]['order']['reference'] === $order->reference, 'Customer email finds every ticket on their orders.');
    $check($ticketTools()->listPurchasedTickets(orderReference: $order->reference)['count'] === 3, 'Order reference finds the order’s tickets.');
    $check($ticketTools()->listPurchasedTickets(email: 'nobody@example.test')['count'] === 0, 'An unknown email finds nothing.');
    $check($ticketTools()->listPurchasedTickets(eventId: $event->id, checkedIn: true)['count'] === 0, 'No fixture ticket starts checked in.');

    // Check-in and check-out
    $ticket = $purchases[1];
    $result = $ticketTools()->checkIn(uid: $ticket->uid);
    $checked = PurchasedTicket::find()->id($ticket->id)->one();
    $check($result['checkedIn'] === true && $checked->checkedIn && $checked->checkedInDate !== null && $result['purchasedTicket']['checkedInDate'] !== null, 'A purchased ticket checks in by its UID.');
    $throws(fn() => $ticketTools()->checkIn(id: $ticket->id), 'already checked in', 'A ticket can’t be checked in twice.');
    $check($ticketTools()->listPurchasedTickets(eventId: $event->id, checkedIn: true)['count'] === 1, 'Lookups filter by check-in state.');
    $ticketTools()->checkOut(id: $ticket->id);
    $checked = PurchasedTicket::find()->id($ticket->id)->one();
    $check(!$checked->checkedIn && $checked->checkedInDate === null, 'Check-out clears the check-in.');
    $throws(fn() => $ticketTools()->checkIn(id: $ticket->id, uid: $ticket->uid), 'exactly one of: id, uid', 'Check-in takes one identifier.');
    $throws(fn() => $ticketTools()->checkIn(id: 999999999), 'not found', 'Unknown tickets are reported as missing.');

    $cancelled = $purchases[2];
    $cancelled->reservationStatus = PurchasedTicket::RESERVATION_STATUS_CANCELLED;
    $save($cancelled);
    $throws(fn() => $ticketTools()->checkIn(id: $cancelled->id), 'Cancelled tickets', 'Cancelled tickets can’t be checked in.');
    $check($ticketTools()->listPurchasedTickets(eventId: $event->id, reservationStatus: 'cancelled')['count'] === 1, 'Lookups filter by reservation status.');

    // Deleting an event through MCP deletes its sessions and ticket types, though ticket types can't be deleted on their own.
    $removable = Event::find()->id($events->create(['typeId' => $types[0]->id, 'title' => 'Removable event'], [], $admin)['element']['id'])->one();
    $removableSession = $sessions->create(['eventId' => $removable->id, 'startDate' => '2030-06-01T09:00:00+00:00', 'endDate' => '2030-06-01T10:00:00+00:00'], [], $admin)['element'];
    $removableType = new TicketType(['primaryOwner' => $removable, 'owner' => $removable, 'siteId' => $siteId, 'title' => 'Removable', 'price' => 10]);
    $save($removableType);
    $inMcpRequest(true);
    $check($elementTools->delete('events', $removable->id)['deleted'] === true, 'Events can be deleted through MCP.');
    $check(!Session::find()->id($removableSession['id'])->exists() && !TicketType::find()->id($removableType->id)->exists(), 'Deleting an event deletes its sessions and ticket types.');
    $check($elementTools->restore('events', $removable->id)['restored'] === true && Event::find()->id($removable->id)->exists(), 'Events can be restored through MCP.');
    $check(Session::find()->id($removableSession['id'])->status(null)->exists() && TicketType::find()->id($removableType->id)->status(null)->exists(), 'Restoring an event through MCP restores its sessions and ticket types.');
    $inMcpRequest(false);

    // Permissions follow Events’ own, by event type and site
    $siteGrant = 'editSite:' . $site->uid;
    $other = [];

    foreach ([0, 1, 1] as $i => $typeIndex) {
        $other[] = Event::find()->id($events->create(['typeId' => $types[$typeIndex]->id, 'title' => 'Zebracorn ' . $i], [], $admin)['element']['id'])->one();
    }

    $viewer = $user(['accessCp', $siteGrant, 'events-viewEvents:' . $types[0]->uid, 'events-viewSessions:' . $types[0]->uid]);
    $actAs($viewer);
    $visible = $list('events', ['id' => array_map(fn(Event $item) => $item->id, $other), 'limit' => 1]);
    $check(array_column($visible['elements'], 'id') === [$other[0]->id] && $visible['nextOffset'] === null, 'Listing events counts only the event types the user can view.');
    $throws(fn() => $elementTools->get('events', $other[1]->id), 'not found', 'Events of other event types are hidden.');
    $throws(fn() => $events->create(['typeId' => $types[0]->id, 'title' => 'Not allowed'], [], $viewer), 'not authorized', 'Creating events needs the create permission.');
    $throws(fn() => $events->update($other[0], ['title' => 'Not allowed'], [], $viewer), 'not authorized', 'Editing events needs the edit permission.');
    $throws(fn() => $sessions->create(['eventId' => $event->id, 'startDate' => '2030-04-01T09:00:00+00:00', 'endDate' => '2030-04-01T10:00:00+00:00'], [], $viewer), 'not authorized', 'Creating sessions needs the create permission.');
    $throws(fn() => $sessions->create(['eventId' => $other[1]->id, 'startDate' => '2030-04-01T09:00:00+00:00', 'endDate' => '2030-04-01T10:00:00+00:00'], [], $viewer), 'not found', 'Sessions can’t be added to events the user can’t view.');
    $check(count($ticketTools()->salesSummary($event->id)['sessions'][0]['tickets']) === 0, 'Sales rows need permission to view ticket types.');
    $throws(fn() => $ticketTools()->salesSummary($other[1]->id), 'not found', 'Sales of hidden events are refused.');
    $throws(fn() => $ticketTools()->listPurchasedTickets(eventId: $event->id), 'not authorized', 'Attendee lookups need permission to view purchased tickets.');
    $types0 = array_column($eventTools()->listEventTypes()['eventTypes'], null, 'handle');
    $check(array_keys($types0) === [$types[0]->handle] && $types0[$types[0]->handle]['siteIds'] === [$siteId] && $types0[$types[0]->handle]['permissions']['createEvents'] === false, 'Event types list only viewable types, permitted sites and the user’s abilities.');

    $editor = $user(['accessCp', $siteGrant, ...array_map(fn($permission) => "events-$permission:" . $types[0]->uid, ['viewEvents', 'createEvents', 'editEvents', 'viewSessions', 'createSessions', 'editSessions'])]);
    $actAs($editor);
    $edited = $events->create(['typeId' => $types[0]->id, 'title' => 'Editor event'], [], $editor)['element'];
    $events->update(Event::find()->id($edited['id'])->one(), ['title' => 'Editor event renamed'], [], $editor);
    $check(Event::find()->id($edited['id'])->one()->title === 'Editor event renamed', 'Editors create and edit events of their event types.');
    $throws(fn() => $events->create(['typeId' => $types[1]->id, 'title' => 'Other type'], [], $editor), 'not authorized', 'Editors can’t create events of other event types.');
    $throws(fn() => $elementTools->delete('events', $edited['id']), 'not found', 'Deleting events needs the delete permission.');
    $check($sessions->create(['eventId' => $edited['id'], 'startDate' => '2030-05-01T09:00:00+00:00', 'endDate' => '2030-05-01T10:00:00+00:00'], [], $editor)['element']['eventId'] === $edited['id'], 'Editors add sessions to their events.');

    $otherSite = current(array_filter($app->sites->getAllSites(), fn($item) => $item->id !== $siteId && isset($types[0]->getSiteSettings()[$item->id])));
    $throws(fn() => $events->create(['typeId' => $types[0]->id, 'siteId' => $otherSite->id, 'title' => 'Other site'], [], $editor), 'not authorized', 'Creating events needs permission for the site.');

    $staff = $user(['accessCp', 'events-viewPurchasedTickets']);
    $actAs($staff);
    $check($ticketTools()->listPurchasedTickets(eventId: $event->id)['count'] === 6, 'Viewing purchased tickets is one permission across event types.');
    $throws(fn() => $ticketTools()->checkIn(id: $purchases[0]->id), 'not authorized', 'Check-in needs permission to edit purchased tickets, as in the control panel.');
    $app->userPermissions->saveUserPermissions($staff->id, ['accessCp', 'events-viewPurchasedTickets', 'events-editPurchasedTickets']);
    $actAs(User::find()->id($staff->id)->one());
    $check($ticketTools()->checkIn(id: $purchases[0]->id)['checkedIn'] === true, 'Staff who can edit purchased tickets check them in.');

    // Craft's search tool reaches every element type, so its paging must not count what the user can't view.
    foreach ([...$other, ...$purchases] as $element) {
        $app->search->indexElementAttributes($element);
    }

    $searchTools = $container->get(SearchTools::class);
    $search = static fn(string $query, array $types) => $call($searchTools, 'query', 'search_query', ['query' => $query, 'types' => $types, 'criteria' => ['limit' => 1]]);
    $actAs($viewer);
    $inMcpRequest(true);
    $found = $search('title::zebracorn*', ['event']);
    $check($found['counts']['event'] === 1 && $found['pagination']['event']['nextOffset'] === null, 'Event search counts only viewable event types.');
    $found = $search('event::"mcp event renamed"', ['purchasedTicket']);
    $check($found['counts']['purchasedTicket'] === 0 && $found['pagination']['purchasedTicket']['nextOffset'] === null, 'Purchased ticket search finds nothing without permission to view purchased tickets.');
    $inMcpRequest(false);
    $check((int)Event::find()->id(array_map(fn(Event $item) => $item->id, $other))->search('title::zebracorn*')->count() === 3, 'Trusted queries outside MCP are unchanged.');
    $actAs($admin);
    $inMcpRequest(true);
    $found = $search('event::"mcp event renamed"', ['purchasedTicket']);
    $check($found['counts']['purchasedTicket'] === 1 && $found['pagination']['purchasedTicket']['nextOffset'] === 1, 'Admins search purchased tickets as before.');
    $inMcpRequest(false);

    echo json_encode(['php' => PHP_VERSION, 'craft' => Craft::$app->getVersion(), 'checks' => $checks], JSON_PRETTY_PRINT), "\n";
} finally {
    $app->controller = null;

    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}
