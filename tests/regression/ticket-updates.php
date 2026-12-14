<?php

use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\helpers\Db;
use verbb\events\Events;
use verbb\events\console\controllers\TicketsController;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\jobs\UpdateEventTickets;
use verbb\events\models\EventTicketUpdate;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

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
$check($app->getQueue() instanceof craft\queue\Queue, 'Craft’s database queue is required, so pushed jobs can be counted and rolled back.');
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$admin = User::find()->admin()->status(null)->one();
$check($admin !== null, 'An admin user is required.');
$app->user->setIdentity($admin);
$app->projectConfig->writeYamlAutomatically = false;
$service = Events::$plugin->getEventTicketUpdates();

// An event with one session and one ticket type whose ticket is generated, then a second ticket type added, so the
// event has a pending ticket change.
$fixture = static function(string $title) use ($type, $siteId, $save): Event {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+1 month'), 'endDate' => new DateTime('+1 month +2 hours')]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Early', 'price' => 10]));
    $event = Event::find()->id($event->id)->status(null)->one();
    $event->updateTickets();
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Late', 'price' => 20]));

    return Event::find()->id($event->id)->status(null)->one();
};
$jobs = static fn() => (int)(new Query())->from(Table::QUEUE)->count();
$row = static fn(int $id) => (new Query())->from('{{%events_ticket_updates}}')->where(['id' => $id])->one();
$ticketCount = static fn(Event $event) => (int)Ticket::find()->eventId($event->id)->status(null)->count();
$runJob = static function(EventTicketUpdate $update) use ($app): void {
    (new UpdateEventTickets(['eventId' => $update->eventId, 'updateId' => $update->id]))->execute($app->getQueue());
};

$transaction = $app->db->beginTransaction();

try {
    // A fresh active update is still reused, so repeated saves don't queue duplicate jobs.
    $event = $fixture('Ticket updates regression (reuse)');
    $jobsBefore = $jobs();
    $first = $service->queueUpdate($event);
    $second = $service->queueUpdate($event);
    $check($first->status === EventTicketUpdate::STATUS_QUEUED && $second->id === $first->id, 'A queued update is reused while it is active.');
    $check($jobs() === $jobsBefore + 1, 'Reusing an active update pushes no second job.');
    $runJob($first);
    $check($row($first->id)['status'] === EventTicketUpdate::STATUS_COMPLETE && $ticketCount($event) === 2, 'The job applies the pending ticket change and completes the update.');

    // The event is trashed before the job runs. The update must end failed, not stay queued, and a later apply after
    // restoring the event must queue a new job.
    $event = $fixture('Ticket updates regression (trashed)');
    $update = $service->queueUpdate($event);
    $check($app->elements->deleteElement($event), 'The event can be trashed.');
    $runJob($update);
    $check($row($update->id)['status'] === EventTicketUpdate::STATUS_FAILED, 'A job whose event can’t be found marks its update as failed (status: ' . $row($update->id)['status'] . ').');
    $check((string)$row($update->id)['error'] !== '', 'The failed update explains why.');
    $check($app->elements->restoreElement(Event::find()->id($event->id)->status(null)->trashed()->one()), 'The event can be restored.');
    $event = Event::find()->id($event->id)->status(null)->one();
    $payload = $service->getEventStatusPayload($event);
    $check($payload['state'] === EventTicketUpdate::STATUS_FAILED && $payload['hasPendingChanges'] === true, 'After restoring, the widget offers to retry instead of showing a queued update (state: ' . $payload['state'] . ').');
    $jobsBefore = $jobs();
    $retry = $service->queueUpdate($event);
    $check($retry->id !== $update->id && $jobs() === $jobsBefore + 1, 'Applying again queues a new update and job.');
    $runJob($retry);
    $check($row($retry->id)['status'] === EventTicketUpdate::STATUS_COMPLETE && $ticketCount($event) === 2, 'The retried update generates the pending ticket.');

    // An update left queued with no job (from an older release, or a job removed from the queue) must not block the
    // event for good.
    $event = $fixture('Ticket updates regression (stale)');
    $stale = $service->queueUpdate($event);
    Db::delete(Table::QUEUE, ['like', 'job', 'UpdateEventTickets']);
    Db::update('{{%events_ticket_updates}}', ['dateUpdated' => Db::prepareDateForDb(new DateTime('-1 day'))], ['id' => $stale->id]);
    $payload = $service->getEventStatusPayload($event);
    $check($payload['state'] !== EventTicketUpdate::STATUS_QUEUED, 'A stale queued update isn’t shown as queued (state: ' . $payload['state'] . ').');
    $jobsBefore = $jobs();
    $fresh = $service->queueUpdate($event);
    $check($fresh->id !== $stale->id && $jobs() === $jobsBefore + 1, 'Applying again replaces a stale update with a new update and job.');
    $check($row($stale->id)['status'] === EventTicketUpdate::STATUS_FAILED, 'The stale update is marked as failed.');

    // If the old job does turn up after it was replaced, it leaves the work to the newer update.
    $runJob($stale);
    $check($row($stale->id)['status'] === EventTicketUpdate::STATUS_FAILED && $row($fresh->id)['status'] === EventTicketUpdate::STATUS_QUEUED, 'A replaced update’s job does nothing.');
    $runJob($fresh);
    $check($row($fresh->id)['status'] === EventTicketUpdate::STATUS_COMPLETE && $ticketCount($event) === 2, 'The new update generates the pending ticket.');

    // A slow queue doesn't lose work. If the original job runs after its update was reported as stale, and nothing
    // replaced it, it still applies the changes.
    $event = $fixture('Ticket updates regression (late job)');
    $late = $service->queueUpdate($event);
    Db::update('{{%events_ticket_updates}}', ['dateUpdated' => Db::prepareDateForDb(new DateTime('-1 day'))], ['id' => $late->id]);
    $check($service->getActiveUpdate((int)$event->id) === null, 'A stale update is no longer active.');
    $runJob($late);
    $check($row($late->id)['status'] === EventTicketUpdate::STATUS_COMPLETE && $ticketCount($event) === 2, 'A late job that wasn’t replaced still applies the changes.');

    // An event type enabled only for a non-primary site. The control panel and the queue run on the primary site, so
    // ticket updates must find the event, its sessions and ticket types on the event's own site, and create tickets there.
    $otherSite = null;

    foreach ($app->sites->getAllSites() as $site) {
        if (!$site->primary) {
            $otherSite = $site;

            break;
        }
    }

    if ($otherSite) {
        $otherType = new EventType(['name' => 'Ticket updates regression', 'handle' => 'ticketUpdatesRegression']);
        $otherType->setSiteSettings([$otherSite->id => new EventTypeSite(['siteId' => $otherSite->id, 'hasUrls' => false])]);
        $check(Events::$plugin->getEventTypes()->saveEventType($otherType), 'An event type can be saved for a non-primary site only.');
        $check($app->sites->getCurrentSite()->primary, 'Ticket updates run on the primary site, as in the control panel and the queue.');

        $event = new Event(['typeId' => $otherType->id, 'siteId' => $otherSite->id, 'title' => 'Ticket updates regression (other site)', 'postDate' => new DateTime('-1 day')]);
        $save($event);
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $otherSite->id, 'startDate' => new DateTime('+1 month'), 'endDate' => new DateTime('+1 month +2 hours')]));
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $otherSite->id, 'title' => 'Standard', 'price' => 10]));
        $event = Event::find()->id($event->id)->siteId($otherSite->id)->status(null)->one();
        $check($event->hasPendingTicketChanges(), 'The other-site event reports its pending ticket change.');
        $check(str_contains($event->getSidebarHtml(false), 'data-events-ticket-status'), 'The other-site event shows the Ticket Status widget with its Apply button.');

        $event->updateTickets = true;
        $save($event);
        $update = $service->getActiveUpdate((int)$event->id);
        $check($update !== null, 'Applying ticket updates queues an update for the other-site event.');
        $runJob($update);
        $check($row($update->id)['status'] === EventTicketUpdate::STATUS_COMPLETE, 'The other-site update completes (status: ' . $row($update->id)['status'] . ', error: ' . $row($update->id)['error'] . ').');
        $otherTickets = Ticket::find()->eventId($event->id)->status(null)->all();
        $check(count($otherTickets) === 1, 'The other-site event gets its ticket (found ' . count($otherTickets) . ').');

        // On the event's site, as on its front end, the ticket resolves its event and can be bought.
        $app->sites->setCurrentSite($otherSite);
        $otherTicket = Ticket::find()->id($otherTickets[0]->id)->one();
        $check($otherTicket?->getEvent()?->id === $event->id && $otherTicket->getIsAvailable(), 'The ticket resolves its event and is available on the event’s site.');
        $app->sites->setCurrentSite($siteId);

        $event = Event::find()->id($event->id)->siteId($otherSite->id)->status(null)->one();
        $check(!$event->hasPendingTicketChanges(), 'No ticket changes are pending after the update.');

        // `events/tickets/cleanup-orphaned` handles such tickets once their ticket type is trashed.
        $check($app->elements->deleteElement(TicketType::find()->eventId($event->id)->siteId($otherSite->id)->status(null)->one()), 'The other-site ticket type can be trashed.');
        $controller = new TicketsController('tickets', Events::$plugin);
        $controller->dryRun = false;
        ob_start();
        $controller->actionCleanupOrphaned();
        ob_end_clean();
        $check(Ticket::find()->id($otherTickets[0]->id)->site('*')->status(null)->trashed()->exists(), 'cleanup-orphaned trashes the other-site ticket of a trashed ticket type.');
    } else {
        echo "Skipped the non-primary site checks, as the installation has a single site.\n";
    }
} finally {
    $transaction->rollBack();
}

echo "Ticket update checks passed: $checks\n";
