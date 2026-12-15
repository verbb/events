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
$create = static function(array $config, array $sessions, array $ticketTypes) use ($type, $siteId, $save): Event {
    $event = new Event($config + ['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Availability', 'postDate' => new DateTime('-1 day')]);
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
$purchase = static function(Event $event, int $session, int $ticketType, int $qty, array $attributes = []) use ($siteId, $save): void {
    $sessions = Session::find()->eventId($event->id)->siteId($siteId)->status(null)->all();
    $ticketTypes = TicketType::find()->eventId($event->id)->siteId($siteId)->status(null)->all();
    $ticket = Ticket::find()->eventId($event->id)->sessionId($sessions[$session]->id)->typeId($ticketTypes[$ticketType]->id)->status(null)->one();

    for ($i = 0; $i < $qty; $i++) {
        $save(new PurchasedTicket($attributes + ['eventId' => $event->id, 'sessionId' => $ticket->sessionId, 'ticketTypeId' => $ticket->typeId, 'ticketId' => $ticket->id, 'checkedIn' => false]));
    }
};
$cancelled = ['reservationStatus' => PurchasedTicket::RESERVATION_STATUS_CANCELLED, 'cancelledAt' => new DateTime()];

$ticketInits = 0;
YiiEvent::on(Ticket::class, Element::EVENT_INIT, static function() use (&$ticketInits): void {
    $ticketInits++;
});

// Past sessions stay on sale with Stop Sales When Sessions End off. `ticket-session-ended.php` covers it on.
$settings = Events::$plugin->getSettings();
$stopSalesWhenSessionsEnd = $settings->stopSalesWhenSessionsEnd;
$settings->stopSalesWhenSessionsEnd = false;
$transaction = $app->db->beginTransaction();

try {
    $open = ['capacity' => 2];
    $past = ['startDate' => new DateTime('-2 months'), 'endDate' => new DateTime('-2 months +1 hour')];

    // Each case lists whether its sessions, then its ticket types, are available.
    $cases = [];
    $cases['an open event'] = [$create([], [[], []], [$open, ['capacity' => null]]), [true, true], [true, true]];
    $cases['a past session'] = [$create([], [$past, []], [$open]), [true, true], [true]];
    $cases['a sold out session'] = [$event = $create([], [['capacity' => 1], []], [$open, $open]), [false, true], [true, true]];
    $purchase($event, 0, 0, 1);
    $cases['a sold out ticket type'] = [$event = $create([], [[]], [$open, $open]), [true], [false, true]];
    $purchase($event, 0, 0, 2);
    $cases['a sold out event'] = [$event = $create(['capacity' => 2], [[], []], [$open]), [false, false], [false]];
    $purchase($event, 0, 0, 1);
    $purchase($event, 1, 0, 1);
    $cases['cancelled purchases'] = [$event = $create([], [[]], [$open]), [true], [true]];
    $purchase($event, 0, 0, 2, $cancelled);
    $cases['a disabled session'] = [$create([], [['enabled' => false], []], [$open]), [false, true], [true]];
    $cases['a disabled ticket type'] = [$create([], [[]], [['enabled' => false] + $open, $open]), [true], [false, true]];
    $cases['only a disabled ticket type'] = [$create([], [[]], [['enabled' => false] + $open]), [false], [false]];
    $cases['sales that have not started'] = [$create([], [[]], [['availableFrom' => new DateTime('+1 day')] + $open, $open]), [true], [false, true]];
    $cases['sales that have ended'] = [$create([], [[]], [['availableTo' => new DateTime('-1 day')] + $open]), [false], [false]];
    $cases['a pending event'] = [$create(['postDate' => new DateTime('+1 day')], [[]], [$open]), [false], [false]];
    $cases['an expired event'] = [$create(['postDate' => new DateTime('-2 days'), 'expiryDate' => new DateTime('-1 day')], [[]], [$open]), [false], [false]];
    $cases['a disabled event'] = [$create(['enabled' => false], [[]], [$open]), [false], [false]];
    $cases['an event without ticket types'] = [$create([], [[]], []), [false], []];

    // How the old check worked: the event had to have an available ticket too.
    $old = static function(Session|TicketType $element) use ($siteId): bool {
        $event = $element->getPrimaryOwner();
        $tickets = Ticket::find()->eventId($event->id)->status('enabled');
        $available = static fn($query): bool => array_filter($query->all(), static fn(Ticket $ticket): bool => $ticket->getIsAvailable()) !== [];

        return $event->getIsAvailable() && !$event->getIsDraft() && $event->getStatus() === Event::STATUS_LIVE
            && $available($element instanceof Session ? $tickets->sessionId($element->id) : $tickets->typeId($element->id));
    };

    foreach ($cases as $label => [$event, $sessions, $ticketTypes]) {
        foreach ([[Session::class, 'sessions', $sessions], [TicketType::class, 'ticketTypes', $ticketTypes]] as [$class, $handle, $expected]) {
            $find = static fn() => $class::find()->eventId($event->id)->siteId($siteId)->status(null)->all();
            $available = array_map(static fn($element): bool => $element->getIsAvailable(), $find());
            $check($available === $expected, "Availability of the $handle of $label must be " . json_encode($expected) . '; got ' . json_encode($available) . '.');
            $check(array_map($old, $find()) === $expected, "The old check must agree for the $handle of $label.");

            // Loaded through the event, as templates usually do.
            foreach ([[], [$handle]] as $with) {
                $loaded = Event::find()->id($event->id)->siteId($siteId)->status(null)->with($with)->one()->{$handle}->all();
                $loaded = array_column(array_map(static fn($element): array => [$element->id, $element->getIsAvailable()], $loaded), 1, 0);
                $byId = array_combine(array_column($find(), 'id'), $expected);
                $check($loaded === array_intersect_key($byId, $loaded), "The $handle of $label must be the same when loaded through the event.");
            }
        }
    }

    $draft = $app->drafts->createDraft($cases['an open event'][0], null, null, null, [], true);
    $save($draftSession = new Session(['primaryOwner' => $draft, 'owner' => $draft, 'siteId' => $siteId, 'startDate' => new DateTime('+9 months'), 'endDate' => new DateTime('+9 months +1 hour')]));
    $check(Session::find()->id($draftSession->id)->siteId($siteId)->status(null)->one()->getIsAvailable() === false, 'A session that only exists in a draft must not be available.');

    // The sessions of a sold out event can still be listed with their tickets after checking them.
    $session = Session::find()->eventId($cases['a sold out event'][0]->id)->siteId($siteId)->one();
    $session->getIsAvailable();
    $check($session->getTickets()->count() === 1, 'Checking a session of a sold out event must not drop its tickets.');

    $event = $create([], array_fill(0, 6, []), [$open, $open, $open]);

    foreach ([Session::class => 'sessions', TicketType::class => 'ticket types'] as $class => $label) {
        $elements = $class::find()->eventId($event->id)->siteId($siteId)->all();
        $ticketInits = 0;
        $check(array_filter($elements, static fn($element): bool => !$element->getIsAvailable()) === [], "Every one of the $label must be available.");
        $check($ticketInits === 18, "Checking all $label must create each of the event's 18 tickets once; created $ticketInits.");
    }
} finally {
    $settings->stopSalesWhenSessionsEnd = $stopSalesWhenSessionsEnd;

    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks session and ticket type availability checks on PHP " . PHP_VERSION . ".\n";
