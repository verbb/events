<?php

use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fields\PlainText;
use craft\helpers\Db;
use verbb\events\Events;
use verbb\events\controllers\PurchasedTicketsController;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// A deleted event is purged after 30 days, along with its sessions, ticket types and tickets, and its purchased tickets lose
// their links to all of them. Their attendee details must still show, and a resave must not wipe them.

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
$_SERVER['REQUEST_URI'] = '/' . (getenv('VERBB_TEST_CP_TRIGGER') ?: 'admin') . '/actions/events/purchased-tickets/save';
$_SERVER['REQUEST_METHOD'] = 'POST';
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
$app->getRequest()->enableCsrfValidation = false;
$siteId = $app->sites->getPrimarySite()->id;
$app->sites->setCurrentSite($siteId);
$app->user->setIdentity(User::find()->admin()->status(null)->one());
$app->projectConfig->writeYamlAutomatically = false;
$app->db->enableProfiling = true;
$logger = Yii::getLogger();
$logger->flushInterval = PHP_INT_MAX;
$queryCount = static function(callable $callback) use ($logger): int {
    $logger->messages = [];
    $callback();

    return $logger->getDbProfiling()[0];
};
$handle = 'purgedEventContent' . random_int(1000, 999999);
$eventTypes = Events::$plugin->getEventTypes();
$field = null;
$types = $eventIds = $purchaseIds = [];

// PostgreSQL can't purge rows that purchased tickets written in the same transaction point at, so the fixtures are
// committed and deleted afterwards.
try {
    $field = new PlainText(['name' => $handle, 'handle' => $handle]);
    $check($app->fields->saveField($field), 'The attendee field can be saved.');

    foreach (['Talks', 'Workshops'] as $name) {
        $type = new EventType(['name' => "$handle$name", 'handle' => "$handle$name"]);
        $type->setSiteSettings([$siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false])]);
        $tab = $type->getTicketTypeFieldLayout()->getTabs()[0];
        $tab->setElements([...$tab->getElements(), new CustomField($field)]);
        $check($eventTypes->saveEventType($type), 'The event type can be saved: ' . json_encode($type->getErrors()));
        $types[$name] = $type;
    }

    $tickets = [];

    // An event for garbage collection to purge, one that's deleted permanently straight away, and two that stay
    foreach (['Collected' => 'Talks', 'Deleted' => 'Talks', 'Kept' => 'Talks', 'Other' => 'Workshops'] as $title => $name) {
        $event = new Event(['typeId' => $types[$name]->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-1 day')]);
        $save($event);
        $eventIds[$title] = $event->id;
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+1 month'), 'endDate' => new DateTime('+1 month +2 hours')]));
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 10, 'capacity' => 50]));
        $event->updateTickets();
        $tickets[$title] = Ticket::find()->eventId($event->id)->one();
    }

    $buy = static function(string $title, string $attendee) use ($handle, $save, $tickets, &$purchaseIds): int {
        $ticket = $tickets[$title];
        $purchase = new PurchasedTicket(['eventId' => $ticket->eventId, 'sessionId' => $ticket->sessionId, 'ticketTypeId' => $ticket->typeId, 'ticketId' => $ticket->id, 'checkedIn' => false]);
        $purchase->setFieldValue($handle, $attendee);
        $save($purchase);

        return $purchaseIds[] = $purchase->id;
    };
    $purchases = [];

    foreach (['Collected' => 6, 'Deleted' => 1, 'Kept' => 1] as $title => $quantity) {
        foreach (range(1, $quantity) as $i) {
            $purchases[$title][$buy($title, "$title attendee $i")] = "$title attendee $i";
        }
    }

    $find = static fn(array $ids) => PurchasedTicket::find()->id($ids)->status(null)->orderBy(['elements.id' => SORT_ASC]);
    $load = static fn(int $id): PurchasedTicket => $find([$id])->one();
    $row = static fn(int $id): array => (new Query())->select(['eventId', 'eventTypeId', 'sessionId', 'ticketId', 'ticketTypeId'])->from('{{%events_purchased_tickets}}')->where(['id' => $id])->one();
    $values = static fn(string $title): array => array_map(static fn(PurchasedTicket $purchase) => $purchase->getFieldValue($handle), $find(array_keys($purchases[$title]))->indexBy('id')->all());
    $handles = static fn(PurchasedTicket $purchase): array => array_map(static fn($layoutField) => $layoutField->handle, $purchase->getFieldLayout()?->getCustomFields() ?? []);
    $resave = static function() use ($app, $find, &$purchases): void {
        // What `resave/events-purchased-tickets` runs
        $app->elements->resaveElements($find(array_keys(array_replace(...array_values($purchases)))), true);
    };
    $sameValues = static function(string $when) use ($check, $values, &$purchases): void {
        foreach ($purchases as $title => $expected) {
            $check($values($title) === $expected, "The details for the $title event can be read $when: " . json_encode($values($title)));
        }
    };

    $sameValues('to begin with');
    $collectedId = array_key_first($purchases['Collected']);
    $deletedId = array_key_first($purchases['Deleted']);
    $gqlType = $load($collectedId)->getGqlTypeName();
    $check($gqlType === "{$handle}Talks_PurchasedTicket", "The GraphQL type is the event type’s: $gqlType");

    // Craft's garbage collection deletes what has been in the trash for longer than `softDeleteDuration`.
    $check($app->elements->deleteElement(Event::find()->id($eventIds['Collected'])->one()), 'An event with purchased tickets can be deleted.');
    $sameValues('while the event is in the trash');
    $trashedIds = (new Query())->select(['id'])->from('{{%events_ticket_types}}')->where(['primaryOwnerId' => $eventIds['Collected']])->column();
    $trashedIds = [...$trashedIds, ...(new Query())->select(['id'])->from('{{%events_sessions}}')->where(['primaryOwnerId' => $eventIds['Collected']])->column(), $eventIds['Collected']];
    Db::update(Table::ELEMENTS, ['dateDeleted' => Db::prepareDateForDb(new DateTime('-1 year'))], ['id' => $trashedIds]);
    $app->gc->hardDeleteElements();
    $check($app->elements->deleteElement(Event::find()->id($eventIds['Deleted'])->one(), true), 'An event with purchased tickets can be deleted permanently.');

    $sameValues('after the events are purged');

    foreach (['Collected' => $collectedId, 'Deleted' => $deletedId] as $name => $id) {
        $check(!Event::find()->id($eventIds[$name])->status(null)->trashed(null)->exists(), "The $name event is gone.");
        $check(array_filter(array_diff_key($row($id), ['eventTypeId' => true])) === [], "The $name event’s purchased ticket has lost its links: " . json_encode($row($id)));
        $check((int)$row($id)['eventTypeId'] === $types['Talks']->id, "The $name event’s purchased ticket still has its event type.");
    }

    $purchase = $load($collectedId);
    $check($handles($purchase) === [$handle], 'The edit page has the event type’s ticket type fields.');
    $check($purchase->getEvent() === null && $purchase->getTicketType() === null, 'The purged event and ticket type are gone.');
    $check($purchase->getGqlTypeName() === $gqlType, 'The GraphQL type stays the same.');

    $resave();
    $sameValues('after a resave');
    $resave();
    $sameValues('after a second resave');
    $check((int)$row($collectedId)['eventTypeId'] === $types['Talks']->id, 'A resave keeps the event type.');
    $check($find(array_keys($purchases['Collected']))->$handle('Collected attendee 3')->ids() == [array_keys($purchases['Collected'])[2]], 'Purchased tickets can still be found by the attendee details.');

    // Staff can correct the details, and a save that doesn't touch them keeps them.
    $purchase = $load($collectedId);
    $purchase->setFieldValue($handle, 'Corrected');
    $save($purchase);
    $purchases['Collected'][$collectedId] = 'Corrected';
    $check(Events::$plugin->getPurchasedTickets()->checkInPurchasedTicket($load($collectedId)) && $load($collectedId)->checkedIn, 'The purchased ticket can be checked in.');
    $check(Events::$plugin->getPurchasedTickets()->cancelPurchasedTicket($load($collectedId)) && $load($collectedId)->getIsCancelled(), 'The purchased ticket can be cancelled.');
    $sameValues('after editing one, checking it in and cancelling it');

    // A copy has the details too.
    $copy = $app->elements->duplicateElement($load($deletedId));
    $purchaseIds[] = $copy->id;
    $check($load($copy->id)->getFieldValue($handle) === 'Deleted attendee 1' && (int)$row($copy->id)['eventTypeId'] === $types['Talks']->id, 'A duplicate keeps the details and the event type.');

    // A list takes the same number of queries however many purchased tickets it has.
    $read = static fn(int $limit) => array_map($handles, $find(array_keys($purchases['Collected']))->limit($limit)->all());
    $read(6);
    [$one, $all] = [$queryCount(static fn() => $read(1)), $queryCount(static fn() => $read(6))];
    $check($all === $one, "Six purchased tickets must take as many queries as one, got $all and $one.");

    // One can be moved to another event on its edit page, whichever event type that has.
    $post = static function(int $id, Ticket $ticket, array $fields) use ($app): ?PurchasedTicket {
        $app->getRequest()->setIsCpRequest(true);
        $app->getUrlManager()->setRouteParams(['purchasedTicket' => null]);
        $app->getRequest()->setBodyParams(['id' => $id, 'fields' => $fields, 'ticketId' => [$ticket->id]]);
        (new PurchasedTicketsController('purchased-tickets', Events::$plugin))->runAction('save');

        return $app->getUrlManager()->getRouteParams()['purchasedTicket'] ?? null;
    };

    foreach (['Other' => 'Workshops', 'Kept' => 'Talks'] as $title => $name) {
        // From the purged event the first time, and from the other event type the second
        $check($post($deletedId, $tickets[$title], []) === null, "The purchased ticket can be moved to the $title event.");
        $check($load($deletedId)->eventId === $eventIds[$title] && (int)$row($deletedId)['eventTypeId'] === $types[$name]->id, "Moving it to the $title event sets the event type: " . json_encode($row($deletedId)));
        $check($load($deletedId)->getFieldValue($handle) === 'Deleted attendee 1', "Moving it to the $title event keeps the details.");
    }

    // Custom code might only set the IDs.
    $purchase = $load($deletedId);
    $other = $tickets['Other'];
    [$purchase->eventId, $purchase->sessionId, $purchase->ticketId, $purchase->ticketTypeId] = [$other->eventId, $other->sessionId, $other->id, $other->typeId];
    $save($purchase);
    $check((int)$row($deletedId)['eventTypeId'] === $types['Workshops']->id && $purchase->eventTypeId === $types['Workshops']->id, 'Changing only the IDs sets the event type.');

    // The event type can't be deleted while it has purchased tickets, or their fields would go with it.
    $keptIds = array_keys($purchases['Kept']);
    array_map(static fn(int $id) => $app->elements->deleteElement($load($id)), $keptIds);
    $check($eventTypes->hasPurchasedTickets($types['Talks']->id), 'Purchased tickets for permanently deleted events count towards their event type.');
    $trashIds = [...array_keys($purchases['Collected']), $copy->id];
    array_map(static fn(int $id) => $app->elements->deleteElement($load($id)), $trashIds);
    $check(!$eventTypes->hasPurchasedTickets($types['Talks']->id), 'Purchased tickets in the trash don’t count.');
    $check($eventTypes->hasPurchasedTickets($types['Workshops']->id), 'A purchased ticket counts towards the event type it was moved to.');

    // Project config can still remove it.
    $eventTypes->deleteEventTypeById($types['Talks']->id);
    unset($types['Talks']);
    $check($row($collectedId)['eventTypeId'] === null, 'Removing the event type unlinks its purchased tickets.');
    $check(PurchasedTicket::find()->id($collectedId)->status(null)->trashed()->one()->getFieldLayout() === null, 'One without an event type has no field layout.');

    // That also works while a purchased ticket still has its event and session.
    $eventTypes->deleteEventTypeById($types['Workshops']->id);
    unset($types['Workshops']);
    $check(array_filter($row($deletedId)) === [], 'Removing the event type of an event that still exists unlinks its purchased tickets too: ' . json_encode($row($deletedId)));
} finally {
    $app->db->enableProfiling = false;

    foreach (PurchasedTicket::find()->id($purchaseIds ?: 0)->status(null)->trashed(null)->all() as $element) {
        $app->elements->deleteElement($element, true);
    }

    foreach ($eventIds as $eventId) {
        foreach (Ticket::find()->eventId($eventId)->status(null)->trashed(null)->all() as $element) {
            $app->elements->deleteElement($element, true);
        }

        if ($leftover = Event::find()->id($eventId)->status(null)->trashed(null)->one()) {
            $app->elements->deleteElement($leftover, true);
        }
    }

    // What the purged events, and the removed event types' events, leave behind
    foreach ([Event::class => 'events', Session::class => 'sessions', TicketType::class => 'ticket_types', Ticket::class => 'tickets'] as $class => $name) {
        $app->gc->deletePartialElements($class, "{{%events_$name}}", 'id');
    }

    foreach ($types as $type) {
        if ($type->id) {
            $eventTypes->deleteEventTypeById($type->id);
        }
    }

    if ($field?->id) {
        $app->fields->deleteField($field);
    }
}

echo "Passed $checks purged event content checks on PHP " . PHP_VERSION . ".\n";
