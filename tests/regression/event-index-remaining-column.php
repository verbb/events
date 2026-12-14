<?php

use craft\base\Element;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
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
$create = static function(string $title, array $sessions, array $ticketTypes, array $config = []) use ($type, $siteId, $save): Event {
    $event = new Event($config + ['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-1 day')]);
    $save($event);

    foreach ($sessions as $i => $session) {
        $save(new Session($session + ['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+' . ($i + 1) . ' months'), 'endDate' => new DateTime('+' . ($i + 1) . ' months +1 hour')]));
    }

    foreach ($ticketTypes as $i => $ticketType) {
        $save(new TicketType($ticketType + ['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => "Type $i", 'price' => 10]));
    }

    $event->updateTickets();

    return $event;
};
$purchase = static function(Ticket $ticket, int $qty, array $attributes = []) use ($save): void {
    for ($i = 0; $i < $qty; $i++) {
        $save(new PurchasedTicket($attributes + ['eventId' => $ticket->eventId, 'sessionId' => $ticket->sessionId, 'ticketTypeId' => $ticket->typeId, 'ticketId' => $ticket->id, 'checkedIn' => false]));
    }
};
$tickets = static fn(Event $event): array => Ticket::find()->eventId($event->id)->siteId($siteId)->status(null)->all();

// The column's meaning, worked out from the tickets themselves.
$expected = static function(Event $event) use ($siteId, $tickets): string {
    if ($event->capacity !== null) {
        return (string)max(0, $event->capacity - $event->getPurchasedSeatsCount());
    }

    $sum = 0;

    foreach (Session::find()->eventId($event->id)->siteId($siteId)->status(null)->all() as $session) {
        if ($session->capacity !== null) {
            $sum += $session->getRemainingSeatsCount();

            continue;
        }

        foreach ($tickets($event) as $ticket) {
            if ($ticket->sessionId === $session->id) {
                if ($ticket->getCapacity() === PHP_INT_MAX) {
                    return "\u{2014}";
                }

                $sum += $ticket->getRemainingSeats();
            }
        }
    }

    return (string)$sum;
};

$ticketInits = 0;
YiiEvent::on(Ticket::class, Element::EVENT_INIT, static function() use (&$ticketInits): void {
    $ticketInits++;
});

$transaction = $app->db->beginTransaction();

try {
    $mixed = $create('Mixed', [[], ['enabled' => false], ['capacity' => 7]], [['capacity' => 10], ['capacity' => 8, 'seatsPerTicket' => 2, 'enabled' => false]]);

    foreach ($tickets($mixed) as $ticket) {
        $purchase($ticket, 1);
        $purchase($ticket, 1, ['reservationStatus' => PurchasedTicket::RESERVATION_STATUS_CANCELLED, 'cancelledAt' => new DateTime()]);
    }

    $oversold = $create('Oversold', [[], []], [['capacity' => 1], ['capacity' => 5]]);
    $purchase($tickets($oversold)[0], 3);

    $trashedType = $create('Trashed ticket type', [[]], [['capacity' => 4], ['capacity' => 6]]);
    $app->elements->deleteElement(TicketType::find()->eventId($trashedType->id)->siteId($siteId)->one());

    $trashedTicket = $create('Trashed ticket', [[]], [['capacity' => 4], ['capacity' => 6]]);
    $app->elements->deleteElement($tickets($trashedTicket)[0]);

    // The values are what the index showed before it stopped creating tickets.
    $values = [
        'mixed sessions and ticket types' => [$mixed, '34'],
        'an oversold ticket' => [$oversold, '11'],
        'a deleted ticket type that still has tickets' => [$trashedType, "\u{2014}"],
        'a deleted ticket' => [$trashedTicket, '6'],
        'an unlimited ticket type' => [$create('Unlimited', [[]], [['capacity' => 10], ['capacity' => null]]), "\u{2014}"],
        'an event capacity' => [$create('Event capacity', [[]], [['capacity' => 10]], ['capacity' => 25]), '25'],
        'session capacities only' => [$create('Session capacity', [['capacity' => 3], ['capacity' => 4]], [['capacity' => null]]), '7'],
        'no sessions' => [$create('Empty', [], [['capacity' => 10]]), '0'],
    ];
    $ids = array_map(static fn(array $value): int => $value[0]->id, array_values($values));
    $load = static function(array $ids) use ($siteId): array {
        $query = Event::find()->id($ids)->siteId($siteId)->status(null)->indexBy('id');

        foreach (['eventCapacitySummary', 'purchasedSeats', 'remainingSeats'] as $attribute) {
            Event::prepElementQueryForTableAttribute($query, $attribute);
        }

        return $query->all();
    };
    $cell = static fn(Event $event): string => $event->getAttributeHtml('remainingSeats');
    $cells = static fn(array $events): array => array_map($cell, $events);

    $ticketInits = 0;
    $page = $cells($load($ids));
    $created = $ticketInits;

    foreach ($values as $label => [$event, $value]) {
        $check($expected(Event::find()->id($event->id)->siteId($siteId)->status(null)->one()) === $value, "The fixture for $label must have $value remaining.");
        $check($page[$event->id] === $value, "The index must show $value remaining for $label; got {$page[$event->id]}.");
        $check($cells($load([$event->id])) === [$event->id => $value], "An index page with only $label must show the same value.");
        $check($cell(Event::find()->id($event->id)->siteId($siteId)->status(null)->one()) === $value, "The value for $label must be the same without the index's eager loading.");
    }

    $purchase($tickets($oversold)[1], 1);
    $check($cells($load($ids))[$oversold->id] === '10', 'A new purchase must show the next time the index loads.');
    $check($created === 0, "The index must not create ticket elements for its default columns; created $created.");
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks event index remaining column checks on PHP " . PHP_VERSION . ".\n";
