<?php

use craft\base\Element;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\jobs\UpdateEventTickets;
use verbb\events\models\EventTicketUpdate;
use yii\queue\ExecEvent;

// A ticket update whose job is killed, such as at the queue's time limit, fails straight away, and applying it again carries
// on from the tickets it created. Needs a disposable application with Craft's database queue. Fixtures roll back.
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
$queue = $app->getQueue();
$check($queue instanceof craft\queue\Queue && !$queue->proxyQueue, 'Craft’s database queue is required, so queued jobs can be read and rolled back.');
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)$app->sites->getPrimarySite()->id;
$app->sites->setCurrentSite($siteId);
$app->user->setIdentity(User::find()->admin()->status(null)->one());
$service = Events::$plugin->getEventTicketUpdates();
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$load = static fn(int $id): Event => Event::find()->id($id)->status(null)->one();
$row = static fn(int $updateId): array => (new Query())->select(['status', 'progress', 'error'])->from('{{%events_ticket_updates}}')->where(['id' => $updateId])->one();
$ticketCount = static fn(int $eventId): int => (int)Ticket::find()->eventId($eventId)->status(null)->count();
$jobCount = static fn(): int => (int)(new Query())->from(Table::QUEUE)->where(['like', 'job', 'UpdateEventTickets'])->count();
$message = 'Ticket updates didn’t finish. Apply them again.';

// Creates an event with three sessions and two ticket types, and no tickets
$create = static function(string $title) use ($type, $siteId, $save, $load): Event {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-1 day')]);
    $save($event);

    for ($i = 0; $i < 3; $i++) {
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime("+6 months +$i days"), 'endDate' => new DateTime("+6 months +$i days +1 hour")]));
    }

    foreach (['Adult', 'Child'] as $ticketType) {
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => $ticketType, 'price' => 10, 'capacity' => 10]));
    }

    return $load($event->id);
};
$job = static fn(EventTicketUpdate $update): UpdateEventTickets => new UpdateEventTickets(['eventId' => $update->eventId, 'updateId' => $update->id]);

// What the queue does when a job's process is killed. The job's own error handling never runs.
$error = static function(EventTicketUpdate $update, int $attempt = 1) use ($queue, $job): void {
    $queue->handleError(new ExecEvent(['id' => '0', 'job' => $job($update), 'ttr' => 300, 'attempt' => $attempt, 'error' => new RuntimeException('The process exceeded the timeout of 300 seconds.')]));
};

// Leaves an update as a killed job does, with two tickets created and the update still running
$interrupt = static function(EventTicketUpdate $update) use ($app, $service, $queue, $job, $row): void {
    $saved = 0;
    $listener = static function() use (&$saved): void {
        if (++$saved === 3) {
            throw new RuntimeException('Interrupted');
        }
    };
    yii\base\Event::on(Ticket::class, Element::EVENT_BEFORE_SAVE, $listener);

    try {
        $job($update)->execute($queue);
    } catch (RuntimeException) {
        // Undo what the job did about the error, as it wouldn't have had the chance
        $app->db->createCommand()->update('{{%events_ticket_updates}}', ['status' => EventTicketUpdate::STATUS_RUNNING, 'error' => null], ['id' => $update->id])->execute();
    } finally {
        yii\base\Event::off(Ticket::class, Element::EVENT_BEFORE_SAVE, $listener);
    }
};
$settings = Events::$plugin->getSettings();
$applyPendingTicketUpdates = $settings->applyPendingTicketUpdates;
$attempts = $queue->attempts;
$transaction = $app->db->beginTransaction();

try {
    $settings->applyPendingTicketUpdates = false;

    // Killed partway
    $event = $create('Killed');
    $update = $service->queueUpdate($event);
    $interrupt($update);
    $check($ticketCount($event->id) === 2 && $row($update->id)['status'] === EventTicketUpdate::STATUS_RUNNING, 'The update stops partway: ' . json_encode([$ticketCount($event->id), $row($update->id)]));
    $error($update);
    $status = $service->getEventStatusPayload($load($event->id));
    $check($status['state'] === EventTicketUpdate::STATUS_FAILED && $status['error'] === $message, 'A killed job fails its update straight away: ' . json_encode($status));

    // Applying it again
    $jobs = $jobCount();
    $again = $service->queueUpdate($load($event->id));
    $check($again->id !== $update->id && $jobCount() === $jobs + 1, 'The updates can be applied again.');
    $error($update);
    $check($row($again->id)['status'] === EventTicketUpdate::STATUS_QUEUED, 'An older job’s error doesn’t affect a newer update.');
    $ticketIds = Ticket::find()->eventId($event->id)->status(null)->ids();
    $job($again)->execute($queue);
    $check($row($again->id)['status'] === EventTicketUpdate::STATUS_COMPLETE && $ticketCount($event->id) === 6, 'Applying them again creates the rest of the tickets.');
    $check(!array_diff($ticketIds, Ticket::find()->eventId($event->id)->status(null)->ids()), 'The tickets that were already there are kept.');
    $check(!$load($event->id)->hasPendingTicketChanges(), 'Nothing is left pending.');

    // Killed as it finished, or before it started
    $error($again);
    $check($row($again->id)['status'] === EventTicketUpdate::STATUS_COMPLETE, 'A finished update stays complete.');
    $event = $create('Killed before it started');
    $update = $service->queueUpdate($event);
    $error($update);
    $check($row($update->id)['status'] === EventTicketUpdate::STATUS_FAILED, 'An update whose job was killed before it started fails too.');

    // An error inside the job
    $event = $create('Own error');
    $update = $service->queueUpdate($event);
    $service->markFailed($update, 'Its own message');
    $error($update);
    $check($row($update->id)['error'] === 'Its own message', 'An error the job reported itself is kept.');

    // A queue that's set to try again
    $queue->attempts = 2;
    $event = $create('Another attempt');
    $update = $service->queueUpdate($event);
    $error($update);
    $check($row($update->id)['status'] === EventTicketUpdate::STATUS_QUEUED, 'The update stays active when the queue will try its job again.');
    $error($update, 2);
    $check($row($update->id)['status'] === EventTicketUpdate::STATUS_FAILED, 'The update fails after the last attempt.');
} finally {
    $settings->applyPendingTicketUpdates = $applyPendingTicketUpdates;
    $queue->attempts = $attempts;

    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks killed ticket update checks on PHP " . PHP_VERSION . ".\n";
