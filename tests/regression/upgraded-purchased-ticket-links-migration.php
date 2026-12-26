<?php

use craft\commerce\elements\Order;
use craft\commerce\Plugin as Commerce;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use verbb\events\elements\Event;
use verbb\events\elements\LegacyTicket;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\Events;
use verbb\events\migrations\m261225_000200_link_purchased_tickets_by_line_item;

// Before 3.0.21, the Events 2 upgrade on MySQL left each purchased ticket with the word `ticketId` in place of its Events 2
// ticket's ID, and no ticket or ticket type. The migration links them by their line item, and leaves the rest alone.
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
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'The connected database must match the explicitly named disposable database.');
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException($element::class . ': ' . json_encode($element->getErrors()));
    }
};
$siteId = $app->sites->getPrimarySite()->id;
$type = null;

foreach (Events::$plugin->getEventTypes()->getAllEventTypes() as $eventType) {
    if (in_array($siteId, array_map('intval', $eventType->getSiteIds()), true)) {
        $type = $eventType;
        break;
    }
}

$check($type !== null, 'An event type enabled on the primary site is required.');
$transaction = $app->db->beginTransaction();

try {
    // An expired event with two ticket types, as the old upgrade left it: no tickets, as it wasn't live.
    $event = static function(string $title, array $ticketTypes) use ($type, $siteId, $save): array {
        $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-60 days'), 'expiryDate' => new DateTime('-1 day')]);
        $save($event);
        $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('-30 days 10:00'), 'endDate' => new DateTime('-30 days 12:00')]);
        $save($session);
        $ids = [];

        foreach ($ticketTypes as $name => [$legacyTicketId, $capacity]) {
            $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => $name, 'price' => 10, 'capacity' => $capacity]);
            $save($ticketType);
            Db::update('{{%events_ticket_types}}', ['legacyTicketId' => (string)$legacyTicketId, 'legacyTicketTypeId' => '1'], ['id' => $ticketType->id]);
            $ids[$name] = $ticketType->id;
        }

        return [$event->id, $session->id, $ids];
    };
    // An Events 2 ticket, which is only an element by now.
    $legacyTicket = static function(): int {
        Db::insert(Table::ELEMENTS, ['type' => LegacyTicket::class, 'enabled' => true, 'archived' => false]);

        return (int)Craft::$app->db->getLastInsertID(Craft::$app->db->getIsPgsql() ? Table::ELEMENTS : '');
    };
    $order = new Order(['number' => StringHelper::randomString(32), 'orderSiteId' => $siteId, 'storeId' => Commerce::getInstance()->getStores()->getCurrentStore()->id, 'email' => 'upgraded@example.test']);
    $save($order);
    $lineItem = static function(int $legacyTicketId, int $qty) use ($order): int {
        $db = Craft::$app->db;
        $commerce = Commerce::getInstance();
        Db::insert('{{%commerce_lineitems}}', [
            'orderId' => $order->id, 'purchasableId' => $legacyTicketId, 'type' => 'purchasable',
            'taxCategoryId' => $commerce->getTaxCategories()->getDefaultTaxCategory()->id,
            'shippingCategoryId' => $commerce->getShippingCategories()->getDefaultShippingCategory($order->storeId)->id,
            'options' => '[]', 'optionsSignature' => StringHelper::randomString(16), 'price' => 10, 'promotionalPrice' => null, 'salePrice' => 10, 'qty' => $qty,
            'snapshot' => '{}', 'subtotal' => 10 * $qty, 'total' => 10 * $qty, 'sku' => "EVENTS2-$legacyTicketId", 'description' => 'Events 2 ticket',
        ]);

        return (int)$db->getLastInsertID($db->getIsPgsql() ? '{{%commerce_lineitems}}' : '');
    };
    $purchase = static function(int $eventId, int $sessionId, ?int $lineItemId, array $over = []) use ($order, $save): int {
        $purchased = new PurchasedTicket(['eventId' => $eventId, 'sessionId' => $sessionId, 'orderId' => $lineItemId ? $order->id : null, 'checkedIn' => false]);
        $save($purchased);
        Db::update('{{%events_purchased_tickets}}', $over + ['ticketId' => null, 'ticketTypeId' => null, 'lineItemId' => $lineItemId, 'legacyTicketId' => 'ticketId'], ['id' => $purchased->id]);

        return $purchased->id;
    };
    $row = static fn(int $id): array => (new Query())->select(['eventId', 'sessionId', 'ticketId', 'ticketTypeId', 'legacyTicketId', 'lineItemId'])->from('{{%events_purchased_tickets}}')->where(['id' => $id])->one();
    $purchasable = static fn(int $lineItemId): int => (int)(new Query())->select(['purchasableId'])->from('{{%commerce_lineitems}}')->where(['id' => $lineItemId])->scalar();
    $capacity = static fn(int $id): int => (int)(new Query())->select(['capacity'])->from('{{%events_ticket_types}}')->where(['id' => $id])->scalar();
    $warnings = static fn(): string => implode("\n", array_filter(array_map(static fn($message) => is_string($message[0]) ? $message[0] : '', Craft::getLogger()->messages), static fn($text) => str_starts_with($text, 'Skipped linking') || str_starts_with($text, 'Linked purchased tickets')));

    $adult = $legacyTicket();
    $child = $legacyTicket();
    [$pastId, $pastSessionId, $pastTypes] = $event('Past show', ['Adult' => [$adult, 5], 'Child' => [$child, 3]]);
    $adultItem = $lineItem($adult, 3);
    $childItem = $lineItem($child, 1);
    $adults = [$purchase($pastId, $pastSessionId, $adultItem), $purchase($pastId, $pastSessionId, $adultItem), $purchase($pastId, $pastSessionId, $adultItem, ['reservationStatus' => PurchasedTicket::RESERVATION_STATUS_CANCELLED])];
    $childPurchase = $purchase($pastId, $pastSessionId, $childItem);

    // Nothing says which ticket these were for: an order that's been deleted, a ticket type that's for another event, and an
    // Events 2 ticket that two ticket types claim.
    $noOrder = $purchase($pastId, $pastSessionId, null);
    $elsewhere = $legacyTicket();
    [$otherId, $otherSessionId, $otherTypes] = $event('Other show', ['Elsewhere' => [$elsewhere, 5]]);
    $wrongEvent = $purchase($pastId, $pastSessionId, $lineItem($elsewhere, 1));
    $twice = $legacyTicket();
    [$twiceId, $twiceSessionId] = $event('Twice show', ['First' => [$twice, 5], 'Second' => [$twice, 5]]);
    $ambiguous = $purchase($twiceId, $twiceSessionId, $lineItem($twice, 1));
    // Something has already given this one a ticket type.
    $byHand = $purchase($pastId, $pastSessionId, $lineItem($adult, 1), ['ticketTypeId' => $otherTypes['Elsewhere']]);
    // An event in the trash can't have new tickets.
    $trashedLegacy = $legacyTicket();
    [$trashedId, $trashedSessionId] = $event('Trashed show', ['Adult' => [$trashedLegacy, 5]]);
    $trashed = $purchase($trashedId, $trashedSessionId, $lineItem($trashedLegacy, 1));
    $check($app->elements->deleteElement(Event::find()->id($trashedId)->status(null)->one()), 'The fixture event is trashed.');
    $unlinked = [$noOrder, $wrongEvent, $ambiguous, $byHand, $trashed];

    // Staff have since given this event another session, which isn't enabled yet. A ticket type's capacity applies to each session.
    $class = $legacyTicket();
    [$classId, $classSessionId, $classTypes] = $event('Class', ['Place' => [$class, 10]]);
    $save(new Session(['primaryOwner' => Event::find()->id($classId)->status(null)->one(), 'owner' => Event::find()->id($classId)->status(null)->one(), 'siteId' => $siteId, 'startDate' => new DateTime('+30 days 10:00'), 'endDate' => new DateTime('+30 days 12:00'), 'enabled' => false]));
    $classPurchase = $purchase($classId, $classSessionId, $lineItem($class, 1));

    // This event has since been taken off the primary site. One of its ticket types already has a ticket, and the other can't get one.
    $site = (new Query())->from(Table::SITES)->where(['id' => $siteId])->one();
    unset($site['id']);
    Db::insert(Table::SITES, ['handle' => 'other' . strtolower(StringHelper::randomString(8)), 'primary' => false, 'uid' => StringHelper::UUID()] + $site);
    $otherSiteId = (int)$app->db->getLastInsertID($app->db->getIsPgsql() ? Table::SITES : '');
    $app->sites->refreshSites();
    $app->getIsMultiSite(true);
    $app->getIsMultiSite(true, true);
    $moved = $legacyTicket();
    $movedNew = $legacyTicket();
    [$movedId, $movedSessionId, $movedTypes] = $event('Moved show', ['Existing' => [$moved, 5], 'New' => [$movedNew, 5]]);
    $movedTicket = new Ticket(['eventId' => $movedId, 'sessionId' => $movedSessionId, 'typeId' => $movedTypes['Existing']]);
    $save($movedTicket);
    $movedPurchase = $purchase($movedId, $movedSessionId, $lineItem($moved, 1));
    $unlinked[] = $offPrimary = $purchase($movedId, $movedSessionId, $lineItem($movedNew, 1));
    Db::delete(Table::ELEMENTS_SITES, ['elementId' => $movedId, 'siteId' => $otherSiteId]);
    Db::update(Table::ELEMENTS_SITES, ['siteId' => $otherSiteId], ['elementId' => $movedId]);
    $before = array_map($row, $unlinked);

    Craft::getLogger()->messages = [];
    $check((new m261225_000200_link_purchased_tickets_by_line_item())->safeUp(), 'The migration runs.');

    $tickets = Ticket::find()->eventId($pastId)->status(null)->indexBy('typeId')->all();
    $adultTicketId = $tickets[$pastTypes['Adult']]->id ?? null;
    $childTicketId = $tickets[$pastTypes['Child']]->id ?? null;
    $check(count($tickets) === 2 && $adultTicketId && $childTicketId, 'A ticket is generated for each ticket type with purchases: ' . json_encode(array_keys($tickets)));

    foreach ($adults as $id) {
        $link = $row($id);
        $check((int)$link['ticketId'] === $adultTicketId && (int)$link['ticketTypeId'] === $pastTypes['Adult'] && $link['legacyTicketId'] === (string)$adult, 'An adult purchase is linked to the adult ticket: ' . json_encode($link));
        $check((int)$link['eventId'] === $pastId && (int)$link['sessionId'] === $pastSessionId, 'Its event and session stay as they were.');
    }

    $link = $row($childPurchase);
    $check((int)$link['ticketId'] === $childTicketId && (int)$link['ticketTypeId'] === $pastTypes['Child'], 'A child purchase is linked to the child ticket: ' . json_encode($link));
    $check($purchasable($adultItem) === $adultTicketId && $purchasable($childItem) === $childTicketId, 'The line items have the new tickets.');
    $check($capacity($pastTypes['Adult']) === 7 && $capacity($pastTypes['Child']) === 4, 'Capacities go up by the active purchases that now count against them: ' . json_encode([$capacity($pastTypes['Adult']), $capacity($pastTypes['Child'])]));
    $link = $row($classPurchase);
    $check((int)$link['ticketTypeId'] === $classTypes['Place'] && (int)$link['sessionId'] === $classSessionId && (int)Ticket::find()->id($link['ticketId'])->status(null)->one()?->sessionId === $classSessionId, 'A purchase for an event with a second session is linked to its own session’s ticket: ' . json_encode($link));
    $check($capacity($classTypes['Place']) === 10, 'The capacity isn’t raised for an event with a second session, as that would oversell it: ' . $capacity($classTypes['Place']));
    $check(Ticket::find()->eventId($classId)->status(null)->count() == 1, 'Only the ticket that was bought is created.');
    $check(preg_match("/without raising the capacity.*: {$classTypes['Place']}\\.$/m", $warnings()) === 1, 'The ticket type whose capacity was left alone is logged: ' . $warnings());
    $link = $row($movedPurchase);
    $check((int)$link['ticketId'] === $movedTicket->id && (int)$link['ticketTypeId'] === $movedTypes['Existing'], 'A purchase is linked to a ticket that already exists, even if its event is no longer on the primary site: ' . json_encode($link));
    $check(PurchasedTicket::find()->id($adults[0])->status(null)->one()->getTicketType()?->title === 'Adult', 'The purchased ticket has its ticket type.');

    $check(array_map($row, $unlinked) == $before, 'Purchased tickets it can’t be sure of, that already have a ticket type, or whose event is in the trash or needs a new ticket off the primary site, are left alone: ' . json_encode([$before, array_map($row, $unlinked)]));
    $check(!array_diff([$noOrder, $wrongEvent, $ambiguous, $trashed, $offPrimary], array_map('intval', preg_split('/\D+/', $warnings()))), 'The ones left without a ticket type are logged: ' . $warnings());

    // A second run changes nothing.
    $state = static fn(): array => [(new Query())->from('{{%events_purchased_tickets}}')->orderBy('id')->all(), (new Query())->from('{{%events_ticket_types}}')->orderBy('id')->all(), (new Query())->from('{{%events_tickets}}')->orderBy('id')->all(), (new Query())->from('{{%commerce_lineitems}}')->orderBy('id')->all()];
    $after = $state();
    $check((new m261225_000200_link_purchased_tickets_by_line_item())->safeUp() && $state() == $after, 'Running it again changes nothing.');

    echo "Passed $checks upgraded purchased ticket link checks on PHP " . PHP_VERSION . ".\n";
} finally {
    $transaction->rollBack();
}
