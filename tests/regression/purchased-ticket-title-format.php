<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\elements\db\ElementQuery;
use craft\events\PopulateElementEvent;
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
use yii\base\Event as YiiEvent;
use yii\log\Logger;

// The Purchased Ticket Title Format can use the purchased ticket's own documented properties, plus the order's
// reference and nothing else of the order. A format that can't render, or renders to nothing, is logged and leaves
// the default title in place, rather than blanking every purchased ticket of the type.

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
    // The earlier default ticket format, which leaves the event out, as existing event types have it
    $type = new EventType(['name' => 'Purchased title format', 'handle' => 'purchasedTitleFormatType', 'ticketTitleFormat' => '{type.title} - {session.title}']);
    $type->setSiteSettings([$siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false])]);
    $tab = $type->getTicketTypeFieldLayout()->getTabs()[0];
    $tab->setElements([...$tab->getElements(), new CustomField($field)]);
    $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The event type can be saved.');
    $otherType = new EventType(['name' => 'Purchased title without order', 'handle' => 'purchasedTitleWithoutOrder', 'purchasedTicketTitleFormat' => '{event.title} {orderId}']);
    $otherType->setSiteSettings([$siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false])]);
    $check(Events::$plugin->getEventTypes()->saveEventType($otherType), 'Another event type can be saved.');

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
        // The order's reference is the one order detail a title can use
        '{event.title} {order.reference}' => 'Spring Concert REF-1',
        '{{ order.reference|lower }} {orderId}' => "ref-1 {$order->id}",
        // Nothing else is reachable through it
        '{{ order|keys|join(",") }}' => 'reference',
        '{% for k, v in order %}{{ k }}={{ v }};{% endfor %}' => 'reference=REF-1;',
        // `order` as plain text only costs the lookup
        '{event.title} in order' => 'Spring Concert in order',
    ];

    foreach ($formats as $format => $expected) {
        $title = $load($format, $purchased->id);
        $check($title === $expected, "The format “{$format}” renders “{$expected}”, got " . var_export($title, true) . '.');
    }

    $check($warnings('purchased ticket title format') === 0, 'The documented properties log nothing.');

    // A format that doesn't name `order` doesn't look the order up, and one that does reads only its reference, once
    // for the request however many of its tickets load.
    $app->db->enableLogging = true;
    $app->db->enableProfiling = true;
    $references = new ReflectionProperty(PurchasedTicket::class, '_orderReferences');
    $orderQueries = static fn(): int => count(array_filter(Craft::getLogger()->messages, static fn($message) => $message[1] === Logger::LEVEL_PROFILE_BEGIN && is_string($message[0]) && str_contains($message[0], 'commerce_orders')));
    $references->setValue(null, []);
    $queries = $orderQueries();

    foreach (['{event.title} - {ticket.title}', '{ticketType.title} {orderId}', '{{ object.isActive ? "Active" : "" }}'] as $format) {
        $load($format, $purchased->id);
    }

    $check($orderQueries() === $queries, 'Formats that don’t name the order don’t look it up, got ' . ($orderQueries() - $queries) . ' order queries.');
    $check($references->getValue() === [], 'Formats that don’t name the order don’t keep a reference.');

    foreach (range(1, 3) as $i) {
        $check($load('{order.reference}', $purchased->id) === 'REF-1', 'The reference renders on each load.');
    }

    $check($orderQueries() === $queries + 1, 'The reference is looked up once for the request, got ' . ($orderQueries() - $queries) . ' order queries.');

    // A list looks up all its orders' references together, and only for the event types whose format names `order`.
    $otherEvent = new Event(['typeId' => $otherType->id, 'siteId' => $siteId, 'title' => 'Winter Concert', 'postDate' => new DateTime('-1 day')]);
    $save($otherEvent);
    $listed = [];
    $listedOrders = [];

    foreach (range(1, 4) as $i) {
        $listedOrder = new Order(['number' => Commerce::getInstance()->getCarts()->generateCartNumber(), 'email' => 'attendee@example.com', 'reference' => "LIST-$i"]);
        $save($listedOrder);
        // Two tickets on each order, and one for an event that doesn't use it
        foreach ([$event, $event, $otherEvent] as $listedEvent) {
            $listedTicket = new PurchasedTicket(['eventId' => $listedEvent->id, 'orderId' => $listedOrder->id, 'checkedIn' => false]);
            $save($listedTicket);
            $listed[$listedTicket->id] = $listedEvent === $event ? "LIST-$i" : "Winter Concert $listedOrder->id";
        }

        $listedOrders[] = $listedOrder;
    }

    foreach (['', null] as $reference) {
        // An order without a reference, and no order
        $listedOrder = $reference === '' ? new Order(['number' => Commerce::getInstance()->getCarts()->generateCartNumber(), 'email' => 'attendee@example.com']) : null;
        $listedOrder && $save($listedOrder);
        $listedTicket = new PurchasedTicket(['eventId' => $event->id, 'orderId' => $listedOrder?->id, 'checkedIn' => false]);
        $save($listedTicket);
        $listed[$listedTicket->id] = 'Spring Concert';
    }

    $type->purchasedTicketTitleFormat = '{order.reference}';
    $references->setValue(null, []);
    $list = static fn(array $ids): array => array_map(static fn(PurchasedTicket $listedTicket) => $listedTicket->title, PurchasedTicket::find()->id($ids)->status(null)->indexBy('id')->orderBy(['elements.id' => SORT_ASC])->all());
    $complete = array_keys(array_filter($listed, static fn(string $title) => $title !== 'Spring Concert'));
    $queries = $orderQueries();
    $titles = $list($complete);
    $check($orderQueries() === $queries + 1, 'A list of ' . count($complete) . ' purchased tickets from 4 orders looks their references up in one query, got ' . ($orderQueries() - $queries) . '.');
    $check($titles === array_intersect_key($listed, $titles) && count($titles) === count($complete), 'Each one shows its own order’s reference, got ' . json_encode($titles) . '.');
    $references->setValue(null, []);
    $check($list(array_keys($listed)) === $listed, 'Orders without a reference, and purchased tickets without an order, keep the default title.');
    $references->setValue(null, []);
    $queries = $orderQueries();
    $list(array_keys(array_filter($listed, static fn(string $title) => str_starts_with($title, 'Winter'))));
    $check($orderQueries() === $queries && $references->getValue() === [], 'A list whose formats don’t name the order doesn’t look any up.');
    $check($app->elements->deleteElement($listedOrders[3]), 'A listed order can be trashed.');
    $references->setValue(null, []);
    $check(array_values(array_unique($list($complete))) === ['LIST-1', "Winter Concert {$listedOrders[0]->id}", 'LIST-2', "Winter Concert {$listedOrders[1]->id}", 'LIST-3', "Winter Concert {$listedOrders[2]->id}", 'Spring Concert', "Winter Concert {$listedOrders[3]->id}"], 'A list leaves out a trashed order’s reference.');

    // The rest of the order, its line items and the customer stay out of reach, and a typo can't render either. Each
    // of them keeps the default title and says why in the log, once per format.
    $refused = [
        '{order.email}',
        '{order.number}',
        '{order.id}',
        '{order.customer.email}',
        '{order.billingAddress}',
        '{order}',
        '{{ order.getLineItems()|length }}',
        '{{ order.lineItems|length }}',
        '{{ order.reference ~ order.email }}',
        '{{ order.reference|merge([order.email])|join }}',
        '{{ attribute(order, "email") }}',
        '{{ _variables.order.email }}',
        '{{ object.order.reference }}',
        '{{ object.getOrder().email }}',
        '{{ object.lineItem.order.email }}',
        '{customer.email}',
        '{lineItem.sku}',
        '{lineItem.description}',
        '{ticketType.price}',
        '{event.titel}',
    ];

    foreach ($refused as $format) {
        $title = $load($format, $purchased->id);
        $check($title === $default, "The format “{$format}” keeps the default title, got " . var_export($title, true) . '.');
        $load($format, $purchased->id);
        $check($warnings("“{$format}”") === 1, "The format “{$format}” is logged once, got " . $warnings("“{$format}”") . '.');
    }

    // The ticket's own custom fields, which are set after it's created and after it's loaded
    $check($load("{event.title} - {{$field->handle}}", $purchased->id) === 'Spring Concert - Ada', 'A custom field’s value renders on a loaded purchased ticket.');
    $check($load("{{$field->handle}}", $purchased->id) === 'Ada', 'A format can be a custom field only.');
    $grace = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $session->id, 'ticketId' => $ticket->id, 'ticketTypeId' => $ticketType->id, 'orderId' => $order->id, 'checkedIn' => false]);
    $check($grace->title === $default, 'A new purchased ticket has the default title while the field has no value.');
    $grace->setFieldValue($field->handle, 'Grace');
    $save($grace);
    $check($grace->title === 'Grace', 'Its title has the field’s value once it’s saved, got ' . var_export($grace->title, true) . '.');
    $check($warnings("“{{$field->handle}}”") === 0, 'Creating it logs nothing.');
    $loaded = PurchasedTicket::find()->id($grace->id)->status(null)->one();
    $loaded->setFieldValue($field->handle, 'Joan');
    $save($loaded);
    $check($loaded->title === 'Joan', 'Changing the field changes its title, got ' . var_export($loaded->title, true) . '.');
    $handler = static function(PopulateElementEvent $e): void {
        if ($e->element instanceof PurchasedTicket) {
            $e->element->title = "VIP {$e->element->title}";
        }
    };
    YiiEvent::on(ElementQuery::class, ElementQuery::EVENT_AFTER_POPULATE_ELEMENT, $handler);
    $check($load("{{$field->handle}}", $grace->id) === 'VIP Joan', 'A populate event gets the title and can change it.');
    $vip = PurchasedTicket::find()->id($grace->id)->status(null)->one();
    YiiEvent::off(ElementQuery::class, ElementQuery::EVENT_AFTER_POPULATE_ELEMENT, $handler);
    $save($vip);
    $check($vip->title === 'VIP Joan', 'Saving keeps a title that was changed after it was rendered, got ' . var_export($vip->title, true) . '.');
    $long = PurchasedTicket::find()->id($grace->id)->status(null)->one();
    $long->setFieldValue($field->handle, str_repeat('a', 254) . ' b');
    $save($long);
    $long->setFieldValue($field->handle, 'Joan');
    $save($long);
    $check($long->title === 'Joan', 'A shortened title is still replaced on saving, got ' . var_export($long->title, true) . '.');

    // A format can also render to nothing without an error, as an empty custom field does here.
    $empty = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $session->id, 'ticketId' => $ticket->id, 'ticketTypeId' => $ticketType->id, 'orderId' => $order->id, 'checkedIn' => false]);
    $save($empty);
    $check($load("{{$field->handle}}", $empty->id) === $default, 'A format with only an empty custom field keeps the default title.');
    $load("{{$field->handle}}", $empty->id);
    $check($warnings("“{{$field->handle}}”") === 1, 'It’s logged once.');

    foreach (['{% if isCancelled %}Cancelled{% endif %}', '{{ " " }}'] as $format) {
        $title = $load($format, $purchased->id);
        $check($title === $default, "The empty format “{$format}” keeps the default title, got " . var_export($title, true) . '.');
        $load($format, $purchased->id);
        $check($warnings("“{$format}”") === 1, "The empty format “{$format}” is logged once, got " . $warnings("“{$format}”") . '.');
    }

    // A purchased ticket can outlive its ticket, which the default format then can't render.
    $orphan = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $session->id, 'ticketTypeId' => $ticketType->id, 'checkedIn' => false]);
    $save($orphan);
    $check($load('{event.title} - {ticket.title}', $orphan->id) === 'Spring Concert', 'A purchased ticket without its ticket is still titled with its event.');

    // Without an order there's no reference to show
    $check($load('{order.reference}', $orphan->id) === 'Spring Concert', 'A purchased ticket without an order keeps the default title.');

    // Nor once the order is trashed, which `getOrder()` doesn't return either. The reference kept for the request is
    // cleared first, as a later request wouldn't have it.
    $check($app->elements->deleteElement($order), 'The order can be trashed.');
    $references->setValue(null, []);
    $check($load('{order.reference}', $purchased->id) === $default, 'A purchased ticket whose order is trashed keeps the default title.');
} finally {
    $transaction->rollBack();
}

echo "Passed $checks purchased ticket title format checks on PHP " . PHP_VERSION . ".\n";
