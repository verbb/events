<?php

use craft\elements\User;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// Moving an enabled, active purchased ticket to another ticket needs a free seat there, as restoring a cancelled one
// does. The seats it holds where it is now don't count, and it takes the seats of the ticket type it moves to.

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
$_SERVER['REQUEST_URI'] = '/' . (getenv('VERBB_TEST_CP_TRIGGER') ?: 'admin') . '/actions/events/purchased-tickets/save';

require $appPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';

$checks = 0;
$check = static function(bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'The connected database must match the explicitly named disposable database.');

$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0];
$siteId = $app->getSites()->getPrimarySite()->id;
$service = Events::$plugin->getPurchasedTickets();
$load = static fn(int $id): PurchasedTicket => PurchasedTicket::find()->id($id)->status(null)->one();

// An event with the given sessions (capacities) and ticket types (attributes), and its tickets by session and type.
$build = static function(array $sessions, array $ticketTypes, ?int $capacity = null) use ($type, $siteId, $save): array {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Purchased ticket move', 'capacity' => $capacity]);
    $save($event);

    foreach (array_values($sessions) as $i => $sessionCapacity) {
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'capacity' => $sessionCapacity, 'startDate' => new DateTime('+' . (90 + $i) . ' days 10:00'), 'endDate' => new DateTime('+' . (90 + $i) . ' days 12:00')]));
    }

    foreach ($ticketTypes as $attributes) {
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'price' => 0] + $attributes));
    }

    $event->updateTickets();
    $sessionIds = Session::find()->eventId($event->id)->status(null)->orderBy(['elements.id' => SORT_ASC])->ids();
    $typeIds = TicketType::find()->eventId($event->id)->status(null)->orderBy(['elements.id' => SORT_ASC])->ids();
    $tickets = [];

    foreach (Ticket::find()->eventId($event->id)->status(null)->all() as $ticket) {
        $tickets[array_search($ticket->sessionId, $sessionIds)][array_search($ticket->typeId, $typeIds)] = $ticket;
    }

    return $tickets;
};
$buy = static function(Ticket $ticket) use ($save): PurchasedTicket {
    $purchasedTicket = new PurchasedTicket(['eventId' => $ticket->eventId, 'sessionId' => $ticket->sessionId, 'ticketId' => $ticket->id, 'ticketTypeId' => $ticket->typeId]);
    $save($purchasedTicket);

    return $purchasedTicket;
};
// As the controller does, the event, session and ticket type follow the ticket.
$move = static function(int $id, Ticket $ticket) use ($app, $load): PurchasedTicket {
    $purchasedTicket = $load($id);
    $purchasedTicket->ticketId = $ticket->id;
    $purchasedTicket->setTicket($ticket);
    $purchasedTicket->eventId = $ticket->eventId;
    $purchasedTicket->sessionId = $ticket->sessionId;
    $purchasedTicket->ticketTypeId = $ticket->typeId;
    $app->getElements()->saveElement($purchasedTicket);

    return $purchasedTicket;
};
// The CP edit page's Save, through the controller. The plugin picks its console controllers when PHP runs from the
// command line, so point it at the web ones.
Events::$plugin->controllerNamespace = 'verbb\\events\\controllers';
$cpSave = static function(int $id, Ticket $ticket) use ($app) {
    $app->controller = null;
    $app->response->setStatusCode(200);
    $app->request->setQueryParams([]);
    $app->request->setBodyParams([
        $app->request->csrfParam => $app->request->getCsrfToken(),
        'id' => $id,
        'enabled' => '1',
        'ticketId' => [$ticket->id],
    ]);

    return $app->runAction('events/purchased-tickets/save');
};

$transaction = $app->db->beginTransaction();

try {
    $app->getUser()->setIdentity(User::find()->admin()->one());

    // Two sessions with one seat each, both sold.
    $tickets = $build([1, 1], [['title' => 'Adult']]);
    $first = $buy($tickets[0][0]);
    $second = $buy($tickets[1][0]);

    $moved = $move($first->id, $tickets[1][0]);
    $check($moved->hasErrors('ticketId'), 'Moving a purchased ticket into a full session fails: ' . json_encode($moved->getErrors()));
    $check($load($first->id)->ticketId === $tickets[0][0]->id && $service->getPurchasedSeatsCountForSession($tickets[1][0]->sessionId) === 1, 'It stays where it was, and the full session isn’t oversold.');

    $response = $cpSave($first->id, $tickets[1][0]);
    $check($load($first->id)->ticketId === $tickets[0][0]->id, 'The control panel refuses the move too: ' . json_encode($response?->data ?? null));

    // A disabled or cancelled purchased ticket holds no seat, so it can move anywhere.
    $disabled = $load($second->id);
    $disabled->enabled = false;
    $save($disabled);
    $check(!$move($second->id, $tickets[0][0])->hasErrors() && $load($second->id)->ticketId === $tickets[0][0]->id, 'A disabled purchased ticket moves into a full session.');
    $check($service->cancelPurchasedTicket($load($first->id)) && !$move($first->id, $tickets[1][0])->hasErrors(), 'A cancelled purchased ticket moves too.');

    // With a free seat, the move works.
    $third = $buy($tickets[0][0]);
    $check($move($second->id, $tickets[1][0])->ticketId === $tickets[1][0]->id, 'Setup: the disabled one moves back.');
    $check(!$move($third->id, $tickets[1][0])->hasErrors() && $load($third->id)->sessionId === $tickets[1][0]->sessionId, 'An active purchased ticket moves into a session with a free seat.');
    $cpMoved = $buy($tickets[0][0]);
    $cpSave($cpMoved->id, $tickets[0][0]);
    $check($load($cpMoved->id)->ticketId === $tickets[0][0]->id, 'Saving in the control panel without moving needs no seat.');

    // A full event: the purchased ticket's own seats don't count against the ticket it moves to in the same event.
    $tickets = $build([null], [['title' => 'Stalls'], ['title' => 'Circle']], 2);
    $a = $buy($tickets[0][0]);
    $buy($tickets[0][0]);
    $check(!$move($a->id, $tickets[0][1])->hasErrors() && $load($a->id)->ticketTypeId === $tickets[0][1]->typeId, 'A purchased ticket moves within a full event.');

    // Seat weights: a session of 3 with two single tickets sold. Moving one to a two-seat ticket type fits (1 + 2), and
    // then the other doesn't (2 + 2).
    $tickets = $build([3], [['title' => 'Single'], ['title' => 'Pair', 'seatsPerTicket' => 2]]);
    $single = $buy($tickets[0][0]);
    $other = $buy($tickets[0][0]);
    $check(!$move($single->id, $tickets[0][1])->hasErrors() && $load($single->id)->seats === 2, 'A move takes the new ticket type’s seats when they fit.');
    $check($move($other->id, $tickets[0][1])->hasErrors('ticketId') && $load($other->id)->seats === 1, 'A move that needs more seats than are free fails.');
    $check($service->getPurchasedSeatsCountForSession($tickets[0][0]->sessionId) === 3, 'The session holds 3 seats.');

    // Another event's ticket with no room.
    $full = $build([1], [['title' => 'Solo']]);
    $buy($full[0][0]);
    $check($move($single->id, $full[0][0])->hasErrors('ticketId'), 'Moving to a full ticket of another event fails.');

    // A script that sets only the IDs, after the old ticket was loaded, is checked against the new ticket.
    $script = $load($single->id);
    $script->getTicket();
    $script->setAttributes(['ticketId' => $full[0][0]->id, 'eventId' => $full[0][0]->eventId, 'sessionId' => $full[0][0]->sessionId, 'ticketTypeId' => $full[0][0]->typeId], false);
    $check(!$app->getElements()->saveElement($script) && $script->hasErrors('ticketId'), 'A move by ID alone is checked against the ticket it moves to.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks purchased ticket move checks on PHP " . PHP_VERSION . ".\n";
