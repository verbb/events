<?php

use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fields\PlainText;
use craft\helpers\Db;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// A deleted ticket type is purged after 30 days, and its purchased tickets lose their link to it. Their attendee details
// must still show, and a resave must not wipe them.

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
$handle = 'purgedTicketTypeContent' . random_int(1000, 999999);
$field = $type = $event = null;
$eventId = 0;

// PostgreSQL can't purge rows that purchased tickets written in the same transaction point at, so the fixtures are
// committed and deleted afterwards.
try {
    $field = new PlainText(['name' => $handle, 'handle' => $handle]);
    $check($app->fields->saveField($field), 'The attendee field can be saved.');
    $type = new EventType(['name' => $handle, 'handle' => $handle, 'purchasedTicketTitleFormat' => "{event.title} - {{$handle}}"]);
    $type->setSiteSettings([$siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false])]);
    $tab = $type->getTicketTypeFieldLayout()->getTabs()[0];
    $tab->setElements([...$tab->getElements(), new CustomField($field)]);
    $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The event type can be saved: ' . json_encode($type->getErrors()));

    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Purged', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $eventId = $event->id;
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+1 month'), 'endDate' => new DateTime('+1 month +2 hours')]));

    foreach (['Keep', 'Drop'] as $title) {
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => $title, 'price' => 10, 'capacity' => 50]));
    }

    $event->updateTickets();
    $ticketTypes = TicketType::find()->eventId($eventId)->indexBy('title')->all();
    $purchases = [];

    foreach (['Keep' => 1, 'Drop' => 6] as $title => $quantity) {
        $ticket = Ticket::find()->eventId($eventId)->typeId($ticketTypes[$title]->id)->one();

        foreach (range(1, $quantity) as $i) {
            $purchase = new PurchasedTicket(['eventId' => $eventId, 'sessionId' => $ticket->sessionId, 'ticketTypeId' => $ticket->typeId, 'ticketId' => $ticket->id, 'checkedIn' => false]);
            $purchase->setFieldValue($handle, "$title attendee $i");
            $save($purchase);
            $purchases[$title][$purchase->id] = "$title attendee $i";
        }
    }

    $find = static fn(array $ids) => PurchasedTicket::find()->id($ids)->status(null)->orderBy(['elements.id' => SORT_ASC]);
    $values = static fn(string $title): array => array_map(static fn(PurchasedTicket $purchase) => $purchase->getFieldValue($handle), $find(array_keys($purchases[$title]))->indexBy('id')->all());
    $links = static fn(string $title): array => array_unique((new Query())->select(['ticketTypeId'])->from('{{%events_purchased_tickets}}')->where(['id' => array_keys($purchases[$title])])->column());
    $resave = static function() use ($app, $find, $purchases): void {
        // What `resave/events-purchased-tickets` runs
        $app->elements->resaveElements($find(array_keys($purchases['Keep'] + $purchases['Drop'])), true);
    };
    $handles = static fn(PurchasedTicket $purchase): array => array_map(static fn($layoutField) => $layoutField->handle, $purchase->getFieldLayout()?->getCustomFields() ?? []);
    $sameValues = static function(string $when) use ($check, $values, &$purchases): void {
        foreach ($purchases as $title => $expected) {
            $check($values($title) === $expected, "The $title attendee details can be read $when: " . json_encode($values($title)));
        }
    };

    $sameValues('to begin with');

    // Craft's garbage collection deletes what has been in the trash for longer than `softDeleteDuration`.
    $check($app->elements->deleteElement($ticketTypes['Drop']), 'A ticket type with purchased tickets can be deleted.');
    Event::find()->id($eventId)->one()->updateTickets();
    $sameValues('while the ticket type is in the trash');
    Db::update(Table::ELEMENTS, ['dateDeleted' => Db::prepareDateForDb(new DateTime('-1 year'))], ['id' => $ticketTypes['Drop']->id]);
    $app->gc->hardDeleteElements();
    $check($links('Drop') === [null] && $links('Keep') !== [null], 'The purge only unlinks the deleted ticket type.');

    $sameValues('after the ticket type is purged');
    $dropId = array_key_first($purchases['Drop']);
    $purchase = $find([$dropId])->one();
    $check($handles($purchase) === [$handle], 'The edit page has the event type’s ticket type fields.');
    $check($purchase->getTicketType() === null, 'The purged ticket type is gone.');
    $check($purchase->title === 'Purged - Drop attendee 1', "The title can still use the attendee details: $purchase->title");

    $resave();
    $sameValues('after a resave');
    $check($find(array_keys($purchases['Drop']))->$handle('Drop attendee 3')->ids() == [array_keys($purchases['Drop'])[2]], 'Purchased tickets can still be found by the attendee details.');

    // Staff can correct the details, and a save that doesn't touch them keeps them.
    $purchase = $find([$dropId])->one();
    $purchase->setFieldValue($handle, 'Corrected');
    $save($purchase);
    $purchases['Drop'][$dropId] = 'Corrected';
    $purchase = $find([$dropId])->one();
    $purchase->checkedIn = true;
    $save($purchase);
    $sameValues('after editing one and checking it in');

    // A list takes the same number of queries however many purchased tickets it has.
    $read = static fn(int $limit) => array_map($handles, $find(array_keys($purchases['Drop']))->limit($limit)->all());
    $read(6);
    [$one, $all] = [$queryCount(static fn() => $read(1)), $queryCount(static fn() => $read(6))];
    $check($all === $one, "Six purchased tickets must take as many queries as one, got $all and $one.");

    // The event can go to the trash later, and its purchased tickets are still there.
    $gqlType = $find([$dropId])->one()->getGqlTypeName();
    $check($app->elements->deleteElement(Event::find()->id($eventId)->one()), 'The event can be deleted.');
    $check($find([$dropId])->one()->getEvent() === null, 'The event is in the trash.');
    $sameValues('while the event is in the trash');
    $check($find([$dropId])->one()->getGqlTypeName() === $gqlType, 'The GraphQL type stays the same.');
    $resave();
    $sameValues('after a resave while the event is in the trash');
    $read(6);
    [$one, $all] = [$queryCount(static fn() => $read(1)), $queryCount(static fn() => $read(6))];
    $check($all === $one, "With the event in the trash, six purchased tickets must take as many queries as one, got $all and $one.");
    $check($app->elements->restoreElement(Event::find()->id($eventId)->status(null)->trashed()->one()), 'The event can be restored.');
    $sameValues('after restoring the event');

    // One without an event has no event type to take the fields from.
    $check((new PurchasedTicket())->getFieldLayout() === null, 'A purchased ticket without an event has no field layout.');
} finally {
    $app->db->enableProfiling = false;

    if ($eventId) {
        foreach ([PurchasedTicket::class, Ticket::class] as $class) {
            foreach ($class::find()->eventId($eventId)->status(null)->trashed(null)->all() as $element) {
                $app->elements->deleteElement($element, true);
            }
        }

        // The purged ticket type's ticket
        $app->gc->deletePartialElements(Ticket::class, '{{%events_tickets}}', 'id');

        if ($leftover = Event::find()->id($eventId)->status(null)->trashed(null)->one()) {
            $app->elements->deleteElement($leftover, true);
        }
    }

    if ($type?->id) {
        Events::$plugin->getEventTypes()->deleteEventTypeById($type->id);
    }

    if ($field?->id) {
        $app->fields->deleteField($field);
    }
}

echo "Passed $checks purged ticket type content checks on PHP " . PHP_VERSION . ".\n";
