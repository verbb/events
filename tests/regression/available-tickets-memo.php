<?php

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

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
$app->user->setIdentity(null);
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$transaction = $app->db->beginTransaction();

try {
    // Two sessions, the second with no capacity, and two ticket types, the second with no capacity: four tickets, of
    // which only the first session's first ticket type is available. The first session and first ticket type each
    // have one available and one unavailable ticket.
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Available tickets memo', 'postDate' => new DateTime('-2 days')]);
    $save($event);
    $sessions = [];

    foreach ([null, 0] as $index => $capacity) {
        $sessions[$index] = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+6 months +' . $index . ' days'), 'endDate' => new DateTime('+6 months +' . $index . ' days +2 hours'), 'capacity' => $capacity]);
        $save($sessions[$index]);
    }

    foreach (['Available' => 20, 'Sold out' => 0] as $title => $capacity) {
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => $title, 'price' => 25, 'capacity' => $capacity]));
    }

    $event->updateTickets();
    $ids = Ticket::find()->eventId($event->id)->siteId($siteId)->ids();
    $check(count($ids) === 4, 'The fixture must generate four tickets.');
    $available = array_values(array_filter($ids, static fn($id) => Ticket::find()->id($id)->siteId($siteId)->one()->getIsAvailable()));
    $check(count($available) === 1, 'Exactly one fixture ticket must be available.');
    $ticketIds = static fn($tickets): array => array_values(array_map(static fn(Ticket $ticket) => (int)$ticket->id, $tickets->all()));

    // Each owner's ticket list must survive an availability check made through it, in either order.
    $owners = [
        'session' => static fn() => Session::find()->id($sessions[0]->id)->siteId($siteId)->one(),
        'ticket type' => static fn() => TicketType::find()->eventId($event->id)->title('Available')->siteId($siteId)->one(),
        'unavailable session' => static fn() => Session::find()->id($sessions[1]->id)->siteId($siteId)->one(),
        'unavailable ticket type' => static fn() => TicketType::find()->eventId($event->id)->title('Sold out')->siteId($siteId)->one(),
        'event' => static fn() => Event::find()->id($event->id)->siteId($siteId)->one(),
    ];

    foreach ($owners as $label => $find) {
        $owner = $find();
        $all = $ticketIds($owner->getTickets());
        $check($all !== [], "The $label must have tickets.");
        $isAvailable = $owner->getIsAvailable();
        $availableIds = $ticketIds($owner->getAvailableTickets());
        $check($ticketIds($owner->getTickets()) === $all, "getTickets() on the $label must return all its tickets after an availability check: " . json_encode([$all, $ticketIds($owner->getTickets())]));
        $check($availableIds === array_values(array_intersect($all, $available)), "getAvailableTickets() on the $label must return only its available tickets.");
        $check($isAvailable === ($availableIds !== []), "getIsAvailable() on the $label must follow its available tickets.");
        $check($ticketIds($owner->getAvailableTickets()) === $availableIds, "Repeated getAvailableTickets() on the $label must return the same tickets.");

        // Fresh instance, availability first, without reading tickets beforehand.
        $owner = $find();
        $availableIds = $ticketIds($owner->getAvailableTickets());
        $check($ticketIds($owner->getTickets()) === $all, "getTickets() on a fresh $label must return all its tickets after getAvailableTickets().");
    }
} finally {
    $transaction->rollBack();
}

echo "Available tickets memo regression checks passed: $checks\n";
