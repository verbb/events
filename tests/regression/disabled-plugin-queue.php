<?php

use craft\commerce\Plugin as Commerce;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\queue\jobs\PropagateElements;
use craft\queue\jobs\ReplaceRelations;
use craft\queue\jobs\ResaveElements;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\Events;
use verbb\events\jobs\QueueTicketCatalogPricing;
use verbb\events\jobs\UpdateEventTickets;
use verbb\events\jobs\UpdateSessionTitles;
use verbb\events\jobs\UpdateTicketDescriptions;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// Craft names a job just before running it, outside the part that catches errors, so an error there stops the whole queue. A job
// left waiting when Events is disabled has to be named, fail, and be kept so it can be retried.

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
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_ACCEPT'] = 'application/json';
$_SERVER['REQUEST_URI'] = '/';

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
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
// Craft doesn't load a disabled plugin, so it has no instance or translations.
$whileDisabled = static function(callable $callback) use ($app): mixed {
    $plugin = Events::$plugin;
    $translations = $app->i18n->translations['events'];
    Events::$plugin = null;
    unset($app->i18n->translations['events']);

    try {
        return $callback();
    } catch (Throwable $e) {
        return $e->getMessage();
    } finally {
        Events::$plugin = $plugin;
        $app->i18n->translations['events'] = $translations;
    }
};
$siteId = $app->sites->getPrimarySite()->id;
$app->projectConfig->writeYamlAutomatically = false;
$queue = $app->queue;
$transaction = $app->db->beginTransaction();

try {
    $type = new EventType(['name' => 'Disabled queue', 'handle' => 'disabledQueue' . bin2hex(random_bytes(4))]);
    $type->setSiteSettings([$siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false])]);
    $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The event type can be saved: ' . json_encode($type->getErrors()));
    $save($event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Disabled queue', 'postDate' => new DateTime('-1 day')]));
    $save($bareEvent = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'No sessions or tickets', 'postDate' => new DateTime('-1 day')]));
    $save($session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('2040-01-01 10:00'), 'endDate' => new DateTime('2040-01-01 12:00')]));
    $save($ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'General', 'price' => 10, 'capacity' => 5]));
    Event::find()->id($event->id)->status(null)->one()->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->status(null)->one();
    $save($purchase = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $session->id, 'ticketTypeId' => $ticketType->id, 'ticketId' => $ticket->id, 'checkedIn' => false]));
    // One whose event has since been deleted for good loses all of these
    $save($orphan = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $session->id, 'ticketTypeId' => $ticketType->id, 'ticketId' => $ticket->id, 'checkedIn' => false]));
    $app->db->createCommand()->update('{{%events_purchased_tickets}}', ['eventId' => null, 'sessionId' => null, 'ticketTypeId' => null, 'ticketId' => null], ['id' => $orphan->id])->execute();

    $names = [
        Event::class => ['Event', 'event', 'Events', 'events'],
        Session::class => ['Session', 'session', 'Sessions', 'sessions'],
        TicketType::class => ['Ticket Type', 'ticket type', 'Ticket Types', 'ticket types'],
        Ticket::class => ['Ticket', 'ticket', 'Tickets', 'tickets'],
        PurchasedTicket::class => ['Purchased Ticket', 'purchased ticket', 'Purchased Tickets', 'purchased tickets'],
    ];
    $ids = [Event::class => $event->id, Session::class => $session->id, TicketType::class => $ticketType->id, Ticket::class => $ticket->id, PurchasedTicket::class => $purchase->id];
    $jobs = [
        'ticket update' => new UpdateEventTickets(['eventId' => $event->id, 'updateId' => 0]),
        'session title' => new UpdateSessionTitles(['sessionIds' => [$session->id]]),
        'ticket name' => new UpdateTicketDescriptions(['eventTypeId' => $type->id]),
        'catalog price' => new QueueTicketCatalogPricing(['ticketIdsByStore' => [Commerce::getInstance()->getStores()->getPrimaryStore()->id => [$ticket->id]]]),
    ];

    foreach ($names as $elementType => $expected) {
        $get = static fn(): array => [$elementType::displayName(), $elementType::lowerDisplayName(), $elementType::pluralDisplayName(), $elementType::pluralLowerDisplayName()];
        $check($get() === $expected, "$elementType keeps its names while Events is enabled.");
        $disabled = $whileDisabled($get);
        $check($disabled === $expected, "$elementType has the same names while Events is disabled: " . json_encode($disabled));

        // What a saved event type or a new primary site queues
        $criteria = ['id' => $ids[$elementType], 'siteId' => [$siteId], 'unique' => true, 'status' => null];
        $jobs["$expected[1] resave"] = new ResaveElements(['elementType' => $elementType, 'criteria' => $criteria]);
        $jobs["$expected[1] propagation"] = new PropagateElements(['elementType' => $elementType, 'criteria' => $criteria]);
    }

    $jobs['event resave for its type'] = new ResaveElements(['elementType' => Event::class, 'criteria' => ['typeId' => $type->id, 'siteId' => [$siteId], 'unique' => true, 'status' => null]]);
    $jobs['session resave for its event'] = new ResaveElements(['elementType' => Session::class, 'criteria' => ['eventId' => [$event->id], 'siteId' => [$siteId], 'unique' => true, 'status' => null]]);

    $jobs['resave of an event without sessions'] = new ResaveElements(['elementType' => Event::class, 'criteria' => ['id' => $bareEvent->id, 'siteId' => [$siteId], 'unique' => true, 'status' => null]]);
    $jobs['resave of a purchased ticket for a deleted event'] = new ResaveElements(['elementType' => PurchasedTicket::class, 'criteria' => ['id' => $orphan->id, 'siteId' => [$siteId], 'unique' => true, 'status' => null]]);

    // Queued when an event is deleted and another one takes its place in relations. Newer Craft versions only.
    if (class_exists(ReplaceRelations::class)) {
        $jobs['event relation'] = new ReplaceRelations(['sourceElementType' => User::class, 'targetElementType' => Event::class, 'sourceIds' => [User::find()->status(null)->one()->id], 'oldTargetIds' => [$event->id], 'newTargetId' => $event->id]);
    }

    foreach ($jobs as $label => $job) {
        $id = $queue->push($job);
        $lastId = (int)(new Query())->from(Table::QUEUE)->max('id');
        $name = $job->getDescription();
        $disabledName = $whileDisabled(static fn() => $queue->getJobDetails($id)['job']->getDescription());
        $check($disabledName === $name, "A $label job has the same name while Events is disabled: " . json_encode([$name, $disabledName]));
        // An error while Craft names the job is thrown from here, and ends the whole run
        $result = $whileDisabled(static fn() => $queue->executeJob($id));
        $check($result === true, "A $label job doesn’t stop the queue while Events is disabled: " . json_encode($result));
        $check($queue->isFailed($id), "A $label job is kept as failed, so it can be retried.");
        $check((int)(new Query())->from(Table::QUEUE)->max('id') === $lastId, "A $label job doesn’t queue any other jobs while Events is disabled.");
    }
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks disabled plugin queue checks on PHP " . PHP_VERSION . ".\n";
