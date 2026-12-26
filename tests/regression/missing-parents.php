<?php

use craft\db\Table;
use craft\helpers\Db;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use yii\queue\ExecEvent;
use yii\queue\Queue;

// Tickets and purchased tickets outlive a deleted event, session or ticket type. Each missing parent is looked up once
// for a list, rather than each time a ticket is read, and is found again as soon as it's restored.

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
$app->db->enableProfiling = true;
$logger = Yii::getLogger();
$logger->flushInterval = PHP_INT_MAX;
$queryCount = static function(callable $callback) use ($logger): int {
    $logger->messages = [];
    $callback();

    return $logger->getDbProfiling()[0];
};
$event = null;

// Nothing is remembered inside a transaction, so the fixtures are committed and deleted afterwards.
try {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Missing parents', 'postDate' => new DateTime('-1 day')]);
    $save($event);

    foreach (range(1, 7) as $i) {
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime("+1 month +$i days"), 'endDate' => new DateTime("+1 month +$i days +2 hours")]));
    }

    foreach (['Kept', 'Deleted'] as $title) {
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => $title, 'price' => 10, 'capacity' => 50]));
    }

    $event->updateTickets();
    $ticketType = TicketType::find()->eventId($event->id)->title('Deleted')->one();
    $purchasedType = $ticketType->id;

    // The last session has none, as a session with purchased tickets can't be deleted.
    foreach (array_slice(Ticket::find()->eventId($event->id)->typeId($ticketType->id)->all(), 0, 6) as $ticket) {
        $save(new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $ticket->sessionId, 'ticketId' => $ticket->id, 'ticketTypeId' => $ticket->typeId]));
    }

    $layoutFields = static fn(PurchasedTicket $purchasedTicket): ?array => ($layout = $purchasedTicket->getFieldLayout()) ? array_map(static fn($field) => $field->handle, $layout->getCustomFields()) : null;
    $layoutBefore = $layoutFields(PurchasedTicket::find()->ticketTypeId($purchasedType)->one());
    $check($layoutBefore !== null, 'Purchased tickets use their ticket type’s field layout.');
    $check($app->elements->deleteElement($ticketType), 'The ticket type can be deleted.');

    $tickets = static fn(int $limit = 100): array => Ticket::find()->eventId($event->id)->typeId($purchasedType)->status(null)->limit($limit)->all();
    $purchasedTickets = static fn(int $limit = 100): array => PurchasedTicket::find()->eventId($event->id)->limit($limit)->all();
    $read = static function(array $elements) use ($layoutFields): array {
        return array_map(static fn($element) => $element instanceof Ticket
            ? [$element->id, $element->title, $element->getType()?->id, $element->getStatus(), $element->getIsAvailable(), $element->getSession()?->id]
            : [$element->id, $element->title, $element->getTicketType()?->id, $element->getStatus(), $layoutFields($element), $element->getTicket()?->id], $elements);
    };

    // Run everything once first, so table lookups aren't counted.
    $read($tickets());
    $read($purchasedTickets());

    foreach (['ticket' => [$tickets, 7], 'purchased ticket' => [$purchasedTickets, 6]] as $label => [$load, $total]) {
        $elements = $load();
        $check(count($elements) === $total, "Each $label of the deleted ticket type still loads.");
        $rows = [];
        $queries = $queryCount(function() use ($read, $elements, &$rows) {
            foreach (range(1, 3) as $i) {
                $rows[] = $read($elements);
            }
        });
        $check($rows[0] === $rows[1] && $rows[1] === $rows[2], "Reading a $label again gives the same values.");
        $check(array_unique(array_column($rows[0], 2)) === [null], "Each $label has no ticket type.");
        // The tickets' availability costs a few queries for the whole list, whatever its size
        $check($queries <= 4, "Reading each $label must not look the deleted ticket type up again, got $queries queries.");

        $one = $queryCount(static fn() => $load(1));
        $all = $queryCount(static fn() => $load());
        $check($all === $one, "Loading every $label of the deleted ticket type must take as many queries as loading one, got $all and $one.");
    }

    foreach ($purchasedTickets() as $purchasedTicket) {
        $check($layoutFields($purchasedTicket) === $layoutBefore, 'Purchased tickets keep the deleted ticket type’s field layout.');
    }

    // The event's own list, as event pages read it.
    $page = static fn(): Event => Event::find()->id($event->id)->one();
    $ids = array_map(static fn($ticket) => $ticket->id, $page()->getTickets()->all());
    $owner = $page();
    $owner->getTickets();
    $check($queryCount(static fn() => $owner->getTickets()) <= 2, 'Reading an event’s tickets again must not look up the deleted ticket type for each one.');
    $check(array_map(static fn($ticket) => $ticket->id, $owner->getTickets()->all()) === $ids, 'An event’s tickets stay the same.');

    // Elements loaded while the ticket type was in the trash find it as soon as it's restored, in the same request.
    $loadedTicket = $tickets()[0];
    $loadedPurchasedTicket = $purchasedTickets()[0];
    $check($loadedTicket->getType() === null && $loadedPurchasedTicket->getTicketType() === null, 'The ticket type is missing.');
    $check($app->elements->restoreElement($ticketType), 'The ticket type can be restored.');
    $check($loadedTicket->getType()?->id === $purchasedType, 'A ticket finds its restored ticket type.');
    $check($loadedPurchasedTicket->getTicketType()?->id === $purchasedType, 'A purchased ticket finds its restored ticket type.');
    $check($tickets()[0]->getType()?->id === $purchasedType, 'A ticket loaded later has its restored ticket type.');

    // So do ones in the next queue job, when another process restored it.
    $check($app->elements->deleteElement($ticketType), 'The ticket type can be deleted again.');
    $loadedTicket = $tickets()[0];
    $check($loadedTicket->getType() === null, 'The ticket type is missing again.');
    Db::update(Table::ELEMENTS, ['dateDeleted' => null], ['id' => $purchasedType]);
    $app->getQueue()->trigger(Queue::EVENT_BEFORE_EXEC, new ExecEvent());
    $check($loadedTicket->getType()?->id === $purchasedType, 'The next queue job finds a ticket type restored elsewhere.');

    // A delete that's rolled back triggers no event, so nothing found missing inside a transaction is kept.
    $transaction = $app->db->beginTransaction();
    $app->elements->deleteElement(TicketType::find()->id($purchasedType)->one());
    $loadedTicket = $tickets()[0];
    $check($loadedTicket->getType() === null, 'The ticket type is missing inside the transaction.');
    $transaction->rollBack();
    $check($loadedTicket->getType()?->id === $purchasedType, 'A rolled back delete leaves the ticket type there.');

    // Sessions and events are remembered the same way.
    $session = Session::find()->eventId($event->id)->orderBy(['startDate' => SORT_DESC])->one();
    $check($app->elements->deleteElement($session), 'The session can be deleted.');
    $ticket = Ticket::find()->sessionId($session->id)->status(null)->one();
    $check($queryCount(static fn() => $ticket->getSession()) === 0 && $ticket->getSession() === null, 'A deleted session isn’t looked up again.');
    $check($app->elements->restoreElement($session), 'The session can be restored.');
    $check($ticket->getSession()?->id === $session->id, 'A ticket finds its restored session.');

    $check($app->elements->deleteElement($event), 'The event can be deleted.');
    $purchasedTicket = $purchasedTickets()[0];
    $check($queryCount(static fn() => [$purchasedTicket->getEvent(), $purchasedTicket->getTicket()]) === 0, 'A deleted event and ticket aren’t looked up again.');
    $check($purchasedTicket->getEvent() === null, 'The event is missing.');
    $check($app->elements->restoreElement(Event::find()->id($event->id)->trashed()->status(null)->one()), 'The event can be restored.');
    $check($purchasedTicket->getEvent()?->id === $event->id, 'A purchased ticket finds its restored event.');
} finally {
    $app->db->enableProfiling = false;

    if ($event?->id) {
        foreach (PurchasedTicket::find()->eventId($event->id)->status(null)->trashed(null)->all() as $purchasedTicket) {
            $app->elements->deleteElement($purchasedTicket, true);
        }

        foreach (Ticket::find()->eventId($event->id)->status(null)->trashed(null)->all() as $ticket) {
            $app->elements->deleteElement($ticket, true);
        }

        if ($leftover = Event::find()->id($event->id)->status(null)->trashed(null)->one()) {
            $app->elements->deleteElement($leftover, true);
        }
    }
}

echo "Passed $checks missing parent checks on PHP " . PHP_VERSION . ".\n";
