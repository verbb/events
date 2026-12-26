<?php

use craft\elements\User;
use craft\events\ModelEvent;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\jobs\UpdateEventTickets;
use verbb\events\models\EventTicketUpdate;
use yii\base\Event as YiiEvent;

// A ticket that can't be created must fail the ticket update, with the reason, and leave the event with pending updates.
// Otherwise the event looks up to date, but the ticket type can't be bought.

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
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)$app->sites->getPrimarySite()->id;
$app->sites->setCurrentSite($siteId);
$admin = User::find()->admin()->status(null)->one();
$check($admin !== null, 'An admin user is required.');
$app->user->setIdentity($admin);
$service = Events::$plugin->getEventTicketUpdates();
$load = static fn(int $id): Event => Event::find()->id($id)->status(null)->one();
$status = static fn(int $id): array => $service->getEventStatusPayload($load($id));
$tickets = static fn(int $id): array => Ticket::find()->eventId($id)->status(null)->collect()->map(fn(Ticket $ticket) => $ticket->getType()->title)->sort()->values()->all();

// Queues an update and runs its job, as the queue does. Returns the exception when it fails.
$apply = static function(int $id) use ($app, $service, $load): ?Throwable {
    $update = $service->queueUpdate($load($id));

    try {
        (new UpdateEventTickets(['eventId' => $id, 'updateId' => $update->id]))->execute($app->queue);
    } catch (Throwable $e) {
        return $e;
    }

    return null;
};

$app->projectConfig->writeYamlAutomatically = false;
$transaction = $app->db->beginTransaction();

try {
    $type->ticketSkuFormat = '{event.title}-{type.title}-{session.id}';
    $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The event type can be saved.');

    $addEvent = static function(string $title, array $ticketTypes) use ($type, $siteId, $save): Event {
        $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-1 day')]);
        $save($event);
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+60 days 10:00'), 'endDate' => new DateTime('+60 days 12:00')]));

        foreach ($ticketTypes as $ticketType) {
            $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => $ticketType, 'price' => 10]));
        }

        return $event;
    };

    // Only one ticket type's SKU is over 255 characters
    $longType = str_repeat('b', 200);
    $event = $addEvent(str_repeat('a', 100), [$longType, 'Standard']);
    $exception = $apply($event->id);
    $sessionTitle = Session::find()->eventId($event->id)->one()->title;
    $message = '1 ticket couldn’t be created, for “' . str_repeat('b', 49) . "…” in “{$sessionTitle}”. SKU should contain at most 255 characters.";
    $check($exception?->getMessage() === $message, 'The update fails with the reason: ' . json_encode($exception?->getMessage()));
    $check($tickets($event->id) === ['Standard'], 'The other ticket is still created: ' . json_encode($tickets($event->id)));
    $payload = $status($event->id);
    $check($payload['state'] === EventTicketUpdate::STATUS_FAILED && $payload['error'] === $message && $payload['hasPendingChanges'], 'The event has a failed update and pending changes: ' . json_encode($payload));
    $html = $load($event->id)->getSidebarHtml(false);
    $check(str_contains($html, $message) && str_contains($html, 'Retry ticket updates'), 'The panel shows the reason and offers to retry.');

    // Applying again without a change fails the same way, and doesn't add the other ticket twice
    $check($apply($event->id)?->getMessage() === $message && $tickets($event->id) === ['Standard'], 'Retrying without a change gives the same result.');

    // Tickets are created for a disabled ticket type too, so it still fails
    $long = TicketType::find()->eventId($event->id)->title($longType)->status(null)->one();
    $long->enabled = false;
    $save($long);
    $check($apply($event->id)?->getMessage() === $message, 'A disabled ticket type’s ticket is reported as well.');

    // Other changes still go through while a ticket can't be created
    $save(new TicketType(['primaryOwner' => $load($event->id), 'owner' => $load($event->id), 'siteId' => $siteId, 'title' => 'Child', 'price' => 5]));
    $standard = TicketType::find()->eventId($event->id)->title('Standard')->status(null)->one();
    $check($app->elements->deleteElement($standard), 'A ticket type can be deleted.');
    $check($apply($event->id) !== null && $tickets($event->id) === ['Child'], 'Other tickets are still added and removed: ' . json_encode($tickets($event->id)));

    // A shorter title fixes it
    $renamed = $load($event->id);
    $renamed->title = 'Short';
    $save($renamed);
    $check($status($event->id)['hasPendingChanges'], 'The event still has pending changes once its title is shorter.');
    $check($apply($event->id) === null, 'Retrying succeeds.');
    $check(count($tickets($event->id)) === 2, 'The missing ticket is created.');
    $payload = $status($event->id);
    $check($payload['state'] === EventTicketUpdate::STATUS_COMPLETE && !$payload['hasPendingChanges'], 'The event is up to date: ' . json_encode($payload));

    // Several tickets with the same problem
    $event = $addEvent(str_repeat('c', 250), ['Adult', 'Senior']);
    $message = $apply($event->id)?->getMessage();
    $check((bool)preg_match('/^2 tickets couldn’t be created, starting with “(Adult|Senior)” in “[^”]+”\. SKU should contain at most 255 characters\.$/u', (string)$message), 'The first ticket is named, and the same reason is only given once: ' . json_encode($message));
    $check($tickets($event->id) === [], 'Neither ticket is created.');

    // A module can stop a ticket from being created without an error, which isn't a failure
    $skip = static function(ModelEvent $e): void {
        if ($e->sender->getType()?->title === 'Skipped') {
            $e->isValid = false;
        }
    };
    YiiEvent::on(Ticket::class, Ticket::EVENT_BEFORE_SAVE, $skip);
    $event = $addEvent('Skipped ticket', ['Skipped', 'Standard']);
    $check($apply($event->id) === null && $tickets($event->id) === ['Standard'], 'A ticket that a module skips doesn’t fail the update.');
    $check($status($event->id)['state'] === EventTicketUpdate::STATUS_COMPLETE, 'Its event is up to date.');
    YiiEvent::off(Ticket::class, Ticket::EVENT_BEFORE_SAVE, $skip);
} finally {
    $transaction->rollBack();
}

echo "Passed $checks ticket update error checks on PHP " . PHP_VERSION . ".\n";
