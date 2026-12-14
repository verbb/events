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

// A session or ticket type that changes while ticket updates are running must not be reported as in sync. With
// applyPendingTicketUpdates on, its changes must be applied by one more update, and no more than one.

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
$addSession = static function(Event $event, string $day) use ($siteId, $save): Session {
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime("$day 10:00"), 'endDate' => new DateTime("$day 12:00")]);
    $save($session);

    return $session;
};
$addTicketType = static function(Event $event, string $title) use ($siteId, $save): TicketType {
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => $title, 'price' => 10]);
    $save($ticketType);

    return $ticketType;
};
$check($app->getQueue() instanceof craft\queue\Queue, 'Craft’s database queue is required, so pushed jobs can be counted and rolled back.');
$settings = Events::$plugin->getSettings();
$updates = static fn(Event $event): array => (new Query())->select(['id', 'status'])->from('{{%events_ticket_updates}}')->where(['eventId' => $event->id])->orderBy(['id' => SORT_ASC])->all();
$jobs = static fn(): int => (int)(new Query())->from(Table::QUEUE)->where(['like', 'job', 'UpdateEventTickets'])->count();
$ticketCount = static fn(array $criteria): int => (int)Craft::configure(Ticket::find()->status(null), $criteria)->count();

// An event with two sessions and a ticket type, and ticket updates queued for them.
$fixture = static function(string $title) use ($type, $siteId, $save, $load, $addSession, $addTicketType): Event {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => "Ticket update changes ($title)", 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $addSession($event, '+60 days');
    $addSession($event, '+61 days');
    $addTicketType($event, 'Standard');

    return $load($event->id);
};

// Runs an update's job, making a change as soon as its first ticket is saved, as another request would.
$run = static function(EventTicketUpdate $update, ?callable $change = null) use ($app): void {
    $listener = static function() use (&$listener, $change): void {
        yii\base\Event::off(Ticket::class, Element::EVENT_AFTER_SAVE, $listener);
        $change();
    };

    if ($change) {
        yii\base\Event::on(Ticket::class, Element::EVENT_AFTER_SAVE, $listener);
    }

    (new UpdateEventTickets(['eventId' => $update->eventId, 'updateId' => $update->id]))->execute($app->getQueue());
};

$transaction = $app->db->beginTransaction();

try {
    // Manual updates, the default. The event has to keep asking for an update, and applying it has to work.
    $settings->applyPendingTicketUpdates = false;

    $changes = [
        'session added' => [static fn(Event $event) => $addSession($event, '+62 days'), 3],
        'ticket type added' => [static fn(Event $event) => $addTicketType($event, 'Late'), 4],
        'session removed' => [static fn(Event $event) => $app->elements->deleteElement(Session::find()->eventId($event->id)->one()), 1],
        'session disabled' => [static function(Event $event) use ($save): void {
            $session = Session::find()->eventId($event->id)->one();
            $session->enabled = false;
            $save($session);
        }, 2],
    ];

    foreach ($changes as $name => [$change, $expectedTickets]) {
        $event = $fixture($name);
        $update = $service->queueUpdate($event);
        $jobsBefore = $jobs();
        $repeated = null;

        $run($update, static function() use ($event, $change, $load, $save, $service, &$repeated): void {
            $change($load($event->id));
            $changed = $load($event->id);
            $changed->updateTickets = true;
            $save($changed);
            $repeated = $service->getActiveUpdate((int)$event->id);
        });

        $check($repeated?->id === $update->id, "A second apply during the run uses the running update ($name).");
        $check($updates($event) == [['id' => $update->id, 'status' => EventTicketUpdate::STATUS_COMPLETE]] && $jobs() === $jobsBefore, "Nothing more is queued while updates are manual ($name).");
        $check($load($event->id)->hasPendingTicketChanges(), "The event still reports pending ticket updates after the run ($name).");
        $check($service->getEventStatusPayload($load($event->id))['state'] === 'pending', "The Ticket Status panel offers to apply them ($name).");

        $run($service->queueUpdate($load($event->id)));
        $check($ticketCount(['eventId' => $event->id]) === $expectedTickets, "Applying again brings the tickets in sync ($name).");
        $check(!$load($event->id)->hasPendingTicketChanges(), "Nothing is pending after applying again ($name).");
    }

    // Automatic updates. The save made during the run can't queue an update, so the running one has to be followed up.
    $settings->applyPendingTicketUpdates = true;
    $event = $fixture('automatic');
    $update = $service->queueUpdate($event);
    $jobsBefore = $jobs();
    $added = null;
    $run($update, static function() use ($event, $addSession, $load, $save, &$added): void {
        $added = $addSession($load($event->id), '+62 days');
        $save($load($event->id));
    });
    $rows = $updates($event);
    $check(count($rows) === 2 && $rows[0]['status'] === EventTicketUpdate::STATUS_COMPLETE && $rows[1]['status'] === EventTicketUpdate::STATUS_QUEUED && $jobs() === $jobsBefore + 1, 'A change during the run queues one more update when updates are automatic: ' . json_encode($rows));
    $check($ticketCount(['sessionId' => $added->id]) === 0, 'The new session has no ticket before the next update.');
    $run($service->getUpdateById((int)$rows[1]['id']));
    $check($ticketCount(['sessionId' => $added->id]) === 1 && !$load($event->id)->hasPendingTicketChanges(), 'The next update creates the new session’s ticket.');
    $check(count($updates($event)) === 2 && $jobs() === $jobsBefore + 1, 'An update without changes during its run queues nothing more.');

    // The event is trashed once the run has created its last ticket. Another update could never find it.
    $event = $fixture('trashed');
    $event->updateTickets();
    $addSession($load($event->id), '+62 days');
    $update = $service->queueUpdate($event);
    $run($update, static fn() => $app->elements->deleteElement($load($event->id)));
    $check($updates($event) == [['id' => $update->id, 'status' => EventTicketUpdate::STATUS_COMPLETE]], 'An event trashed during the run gets no further update: ' . json_encode($updates($event)));

    // Sessions created in the same second share a sort position. That must not look like a change.
    $event = $fixture('ties');
    $app->db->createCommand()->update('{{%events_sessions}}', ['dateCreated' => '2026-01-01 00:00:00'], ['id' => Session::find()->eventId($event->id)->ids()])->execute();
    $run($service->queueUpdate($event));
    $check(count($updates($event)) === 1 && !$load($event->id)->hasPendingTicketChanges(), 'An update for sessions created together queues nothing more.');

    // An event that's already in sync.
    $run($service->queueUpdate($load($event->id)));
    $check(count($updates($event)) === 2 && !$load($event->id)->hasPendingTicketChanges(), 'Applying updates to an event in sync queues nothing more.');
} finally {
    $transaction->rollBack();
}

echo "Passed $checks ticket update change checks on PHP " . PHP_VERSION . ".\n";
