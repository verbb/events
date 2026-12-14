<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\fieldlayoutelements\CustomField;
use craft\fields\PlainText;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;
use yii\log\Logger;

// The Purchased Ticket Title Format can use the purchased ticket's own documented properties. A format that can't
// render, or renders to nothing, is logged and leaves the default title in place, rather than blanking every
// purchased ticket of the type.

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

// The checks count logged messages, so keep them in memory.
Craft::getLogger()->flushInterval = PHP_INT_MAX;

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
$transaction = $app->db->beginTransaction();

try {
    $field = new PlainText(['name' => 'Purchased title format', 'handle' => 'purchasedTitleFormat']);
    $check($app->fields->saveField($field), 'A Plain Text field can be saved.');
    $type = new EventType(['name' => 'Purchased title format', 'handle' => 'purchasedTitleFormatType']);
    $type->setSiteSettings([$siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false])]);
    $tab = $type->getTicketTypeFieldLayout()->getTabs()[0];
    $tab->setElements([...$tab->getElements(), new CustomField($field)]);
    $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The event type can be saved.');

    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Spring Concert', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+1 month'), 'endDate' => new DateTime('+1 month +2 hours')]);
    $save($session);
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Balcony', 'price' => 10]);
    $save($ticketType);
    $event->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->one();
    $order = new Order(['number' => Commerce::getInstance()->getCarts()->generateCartNumber(), 'email' => 'attendee@example.com', 'reference' => 'REF-1']);
    $save($order);
    $purchased = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $session->id, 'ticketId' => $ticket->id, 'ticketTypeId' => $ticketType->id, 'orderId' => $order->id, 'checkedIn' => false]);
    $purchased->setFieldValue($field->handle, 'Ada');
    $save($purchased);

    $type = $event->getType();
    $load = static function(string $format, int $id) use ($type): ?string {
        $type->purchasedTicketTitleFormat = $format;

        return PurchasedTicket::find()->id($id)->status(null)->one()->title;
    };
    $warnings = static fn(string $text): int => count(array_filter(Craft::getLogger()->messages, static fn($message) => $message[1] === Logger::LEVEL_WARNING && is_string($message[0]) && str_contains($message[0], $text)));
    $default = "Spring Concert - {$ticket->title}";

    $check($load('{event.title} - {ticket.title}', $purchased->id) === $default, 'The default format renders.');
    $check($warnings('purchased ticket title format') === 0, 'A format that renders logs nothing.');

    // Documented purchased ticket properties
    $formats = [
        '{event.title} - {session.title}' => "Spring Concert - {$session->title}",
        '{ticketType.title} - {event.title}' => 'Balcony - Spring Concert',
        '{eventId}-{sessionId}-{ticketId}-{orderId}' => implode('-', [$event->id, $session->id, $ticket->id, $order->id]),
        '{event.title}{% if isCancelled %} (cancelled){% endif %} {reservationStatus}' => 'Spring Concert active',
        '{{ object.checkedIn ? "In" : "Out" }} {{ object.isActive ? "Active" : "" }}' => 'Out Active',
    ];

    foreach ($formats as $format => $expected) {
        $title = $load($format, $purchased->id);
        $check($title === $expected, "The format “{$format}” renders “{$expected}”, got " . var_export($title, true) . '.');
    }

    $check($warnings('purchased ticket title format') === 0, 'The documented properties log nothing.');

    // The order's and customer's details stay out of reach, and a typo can't render either. Each of them keeps the
    // default title and says why in the log, once per format.
    foreach (['{order.email}', '{event.title} {order.reference}', '{customer.email}', '{lineItem.sku}', '{ticketType.price}', '{event.titel}'] as $format) {
        $title = $load($format, $purchased->id);
        $check($title === $default, "The format “{$format}” keeps the default title, got " . var_export($title, true) . '.');
        $load($format, $purchased->id);
        $check($warnings("“{$format}”") === 1, "The format “{$format}” is logged once, got " . $warnings("“{$format}”") . '.');
    }

    // A format can also render to nothing without an error, as a custom field does here.
    foreach (["{{$field->handle}}", '{% if isCancelled %}Cancelled{% endif %}', '{{ " " }}'] as $format) {
        $title = $load($format, $purchased->id);
        $check($title === $default, "The empty format “{$format}” keeps the default title, got " . var_export($title, true) . '.');
        $load($format, $purchased->id);
        $check($warnings("“{$format}”") === 1, "The empty format “{$format}” is logged once, got " . $warnings("“{$format}”") . '.');
    }

    // A purchased ticket can outlive its ticket, which the default format then can't render.
    $orphan = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $session->id, 'ticketTypeId' => $ticketType->id, 'checkedIn' => false]);
    $save($orphan);
    $check($load('{event.title} - {ticket.title}', $orphan->id) === 'Spring Concert', 'A purchased ticket without its ticket is still titled with its event.');
} finally {
    $transaction->rollBack();
}

echo "Passed $checks purchased ticket title format checks on PHP " . PHP_VERSION . ".\n";
