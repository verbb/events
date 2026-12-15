<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\db\Query;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// New event types name the event in their default Ticket Title Format, so a cart with tickets for two events can tell
// them apart. Their purchased tickets then use the ticket's title, so the event isn't named twice. Existing event
// types keep the formats they have.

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
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$siteId = $app->sites->getPrimarySite()->id;
$app->sites->setCurrentSite($siteId);
$app->projectConfig->writeYamlAutomatically = false;
$service = Events::$plugin->getEventTypes();
$storedFormats = static fn(int $typeId): array => (new Query())->select(['ticketTitleFormat', 'purchasedTicketTitleFormat'])->from('{{%events_event_types}}')->where(['id' => $typeId])->one();
$transaction = $app->db->beginTransaction();

try {
    // Existing event types, saved with the earlier defaults, keep them when loaded and saved again
    $existing = [];

    foreach ($service->getAllEventTypes() as $type) {
        $existing[$type->id] = $storedFormats($type->id);
    }

    $check($existing !== [], 'The installation has event types.');

    foreach ($service->getAllEventTypes() as $type) {
        $check($type->ticketTitleFormat === $existing[$type->id]['ticketTitleFormat'] && $type->purchasedTicketTitleFormat === $existing[$type->id]['purchasedTicketTitleFormat'], "Event type {$type->handle} loads its stored formats.");
        $check($service->saveEventType($type), "Event type {$type->handle} saves.");
        $check($storedFormats($type->id) === $existing[$type->id], "Event type {$type->handle} keeps its formats when saved again: " . json_encode($storedFormats($type->id)));
    }

    // A new event type, as the control panel's New event type page starts it
    $fresh = new EventType();
    $check($fresh->ticketTitleFormat === '{event.title} - {type.title} - {session.title}', 'A new event type’s Ticket Title Format names the event, got ' . $fresh->ticketTitleFormat);
    $check($fresh->purchasedTicketTitleFormat === '{ticket.title}', 'A new event type’s Purchased Ticket Title Format is the ticket’s title, got ' . $fresh->purchasedTicketTitleFormat);

    $type = new EventType(['name' => 'Title defaults', 'handle' => 'titleDefaults']);
    $type->setSiteSettings([$siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false])]);
    $check($service->saveEventType($type), 'The new event type saves.');

    // Two events on the same date with the same ticket type name
    $tickets = [];

    foreach (['Pottery Basics', 'Watercolour Basics'] as $title) {
        $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-1 day')]);
        $save($event);
        $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('2031-02-13 10:00'), 'endDate' => new DateTime('2031-02-13 12:00')]);
        $save($session);
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'General Admission', 'price' => 25, 'capacity' => 20]));
        $event->updateTickets();
        $tickets[$title] = Ticket::find()->eventId($event->id)->one();
    }

    foreach ($tickets as $title => $ticket) {
        $expected = "$title - General Admission - " . $ticket->getSession()->title;
        $check($ticket->title === $expected, "The ticket is titled “{$expected}”, got “{$ticket->title}”.");
        $check($ticket->getDescription() === $expected, 'The line item description names the event too.');
    }

    $check($tickets['Pottery Basics']->getDescription() !== $tickets['Watercolour Basics']->getDescription(), 'Tickets for two events on the same date can be told apart in a cart.');

    // A purchased ticket names the event once
    $ticket = $tickets['Pottery Basics'];
    $order = new Order(['number' => Commerce::getInstance()->getCarts()->generateCartNumber(), 'email' => 'attendee@example.com']);
    $save($order);
    $purchased = new PurchasedTicket(['eventId' => $ticket->eventId, 'sessionId' => $ticket->sessionId, 'ticketId' => $ticket->id, 'ticketTypeId' => $ticket->typeId, 'orderId' => $order->id, 'checkedIn' => false]);
    $save($purchased);
    $loaded = PurchasedTicket::find()->id($purchased->id)->status(null)->one();
    $check($loaded->title === $ticket->title, "The purchased ticket is titled like its ticket, got “{$loaded->title}”.");
} finally {
    $transaction->rollBack();
}

echo "Passed $checks event type title default checks on PHP " . PHP_VERSION . ".\n";
