<?php

use craft\elements\User;
use craft\mcp\elements\ElementAdapterRegistry;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\integrations\mcp\TicketMcpTools;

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

$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$admin = User::find()->admin()->status(null)->one();
$check($admin !== null, 'An admin user is required.');
$app->user->setIdentity($admin);
$tools = static fn(): TicketMcpTools => $app->get('mcp')->getCapabilityContainer()->get(TicketMcpTools::class);

// An event with the given capacity, one session per session capacity and one ticket type per type capacity. Every
// session sells every ticket type, each with the type's capacity.
$build = static function(?int $eventCapacity, array $sessionCapacities, array $typeCapacities) use ($type, $siteId, $save): Event {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'MCP remaining ' . uniqid(), 'capacity' => $eventCapacity]);
    $save($event);

    foreach ($sessionCapacities as $i => $sessionCapacity) {
        $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'capacity' => $sessionCapacity, 'startDate' => new DateTime('+4 months +' . $i . ' days'), 'endDate' => new DateTime('+4 months +' . $i . ' days +2 hours')]);
        $save($session);
    }

    foreach ($typeCapacities as $j => $capacity) {
        $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Type ' . $j, 'price' => 10, 'capacity' => $capacity]);
        $save($ticketType);
    }

    $event->updateTickets();
    Events::$plugin->getPurchasedTickets()->clearCountCaches();

    return Event::find()->id($event->id)->siteId($siteId)->status(null)->one();
};
// The most seats checkout could still sell in a session, ticket by ticket, without overselling any shared pool.
$sellable = static function(Session $session, ?int $eventRemaining): ?int {
    $tickets = Ticket::find()->sessionId($session->id)->status(null)->all();
    $total = 0;

    foreach ($tickets as $ticket) {
        if ($ticket->getCapacity() >= PHP_INT_MAX / 2) {
            return null;
        }

        $total += $ticket->getRemainingSeats();
    }

    $limits = array_filter([$total, $session->getRemainingSeatsCount(), $eventRemaining], static fn($value) => $value !== null);

    return min($limits);
};
$summaryFor = static function(Event $event) use ($tools): array {
    $summary = $tools()->salesSummary($event->id);

    return [$summary['event']['remainingSeats'], array_column($summary['sessions'], 'remainingSeats'), array_map(static fn($session) => array_column($session['tickets'], 'remainingSeats'), $summary['sessions'])];
};
$transaction = $app->db->beginTransaction();

try {
    // A: no event capacity, session capacity 50, ticket type capacity 10.
    [$eventRemaining, $sessionRemaining, $ticketRemaining] = $summaryFor($build(null, [50], [10]));
    $check($ticketRemaining === [[10]], 'A: the ticket row reports 10: ' . json_encode($ticketRemaining));
    $check($sessionRemaining === [10], 'A: a session pool above its ticket type limits reports the ticket type limit: ' . json_encode($sessionRemaining));
    $check($eventRemaining === 10, 'A: the event reports the ticket type limit: ' . json_encode($eventRemaining));

    // B: event capacity 5, session capacity 100, ticket type capacity 100.
    [$eventRemaining, $sessionRemaining, $ticketRemaining] = $summaryFor($build(5, [100], [100]));
    $check($ticketRemaining === [[5]], 'B: the ticket row reports 5: ' . json_encode($ticketRemaining));
    $check($sessionRemaining === [5], 'B: the event capacity caps the session: ' . json_encode($sessionRemaining));
    $check($eventRemaining === 5, 'B: the event reports its capacity: ' . json_encode($eventRemaining));

    // C: control, only a ticket type capacity.
    [$eventRemaining, $sessionRemaining] = $summaryFor($build(null, [null], [10]));
    $check($eventRemaining === 10 && $sessionRemaining === [10], 'C: a ticket type limit alone reports 10: ' . json_encode([$eventRemaining, $sessionRemaining]));

    // D: event capacity 100 above two sessions limited by their ticket types (10 + 4 each).
    $event = $build(100, [50, null], [10, 4]);
    [$eventRemaining, $sessionRemaining] = $summaryFor($event);
    $check($sessionRemaining === [14, 14] && $eventRemaining === 28, 'D: an event capacity above its sessions reports what the sessions can sell: ' . json_encode([$eventRemaining, $sessionRemaining]));

    // After sales, each figure still matches what checkout can sell.
    $sessions = Session::find()->eventId($event->id)->siteId($event->siteId)->status(null)->orderBy(['events_sessions.startDate' => SORT_ASC])->all();
    $typeIds = TicketType::find()->eventId($event->id)->status(null)->orderBy(['elements.id' => SORT_ASC])->ids();

    // Session 1 sells 3 of the 10 and all 4 of the 4; session 2 sells 1 of the 10.
    foreach ([[$sessions[0], 0, 3], [$sessions[0], 1, 4], [$sessions[1], 0, 1]] as [$session, $index, $count]) {
        $ticket = Ticket::find()->sessionId($session->id)->typeId($typeIds[$index])->status(null)->one();

        for ($i = 0; $i < $count; $i++) {
            $save(new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $session->id, 'ticketTypeId' => $ticket->typeId, 'ticketId' => $ticket->id, 'checkedIn' => false]));
        }
    }

    Events::$plugin->getPurchasedTickets()->clearCountCaches();
    [$eventRemaining, $sessionRemaining] = $summaryFor($event);
    $expected = [$sellable($sessions[0], 92), $sellable($sessions[1], 92)];
    $check($expected === [7, 13] && $sessionRemaining === $expected && $eventRemaining === 20, 'D after sales: sessions report what checkout can still sell: ' . json_encode([$eventRemaining, $sessionRemaining, $expected]));

    // E: event capacity 12 below two sessions of 10 each: the event figure is the event pool.
    [$eventRemaining, $sessionRemaining] = $summaryFor($build(12, [null, null], [10]));
    $check($sessionRemaining === [10, 10] && $eventRemaining === 12, 'E: the event pool caps the sum of its sessions: ' . json_encode([$eventRemaining, $sessionRemaining]));

    // F: unlimited at every level stays unlimited; one unlimited session under an event capacity reports the event pool.
    [$eventRemaining, $sessionRemaining, $ticketRemaining] = $summaryFor($build(null, [null], [null]));
    $check($eventRemaining === null && $sessionRemaining === [null] && $ticketRemaining === [[null]], 'F: nothing limited reports null: ' . json_encode([$eventRemaining, $sessionRemaining, $ticketRemaining]));
    [$eventRemaining, $sessionRemaining] = $summaryFor($build(30, [null, 5], [null]));
    $check($sessionRemaining === [30, 5] && $eventRemaining === 30, 'F: an event capacity caps an otherwise unlimited session: ' . json_encode([$eventRemaining, $sessionRemaining]));
} finally {
    $transaction->rollBack();
}

echo "Passed $checks MCP sales summary remaining-seat checks on PHP " . PHP_VERSION . ".\n";
