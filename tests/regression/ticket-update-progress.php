<?php

use craft\db\Query;
use craft\queue\Queue;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\jobs\UpdateEventTickets;
use verbb\events\models\EventTicketUpdate;
use verbb\events\services\EventTicketUpdates;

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

$checks = 0;
$check = static function(bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'An explicitly named disposable database is required.');
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);

$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$create = static function(string $title, int $sessions, int $ticketTypes) use ($type, $siteId, $save): Event {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-1 day')]);
    $save($event);

    for ($i = 1; $i <= $sessions; $i++) {
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime("+$i days"), 'endDate' => new DateTime("+$i days +1 hour")]));
    }

    for ($i = 1; $i <= $ticketTypes; $i++) {
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => "Type $i", 'price' => 10, 'capacity' => 10]));
    }

    return $event;
};
$tickets = static fn(Event $event): array => Ticket::find()->eventId($event->id)->siteId($siteId)->status(null)->orderBy('elements.id')->all();
$ticketIds = static fn(Event $event): array => array_column($tickets($event), 'id');

// Record what the job reports, without needing a reserved queue job.
$queue = new class() extends Queue {
    public array $progress = [];

    public function setProgress(int $progress, ?string $label = null): void
    {
        $this->progress[] = [$progress, $label];
    }
};
$service = new class() extends EventTicketUpdates {
    public array $progress = [];

    public function updateProgress(EventTicketUpdate $update, float $progress, string $description): void
    {
        $this->progress[] = (int)round(100 * $progress);
        parent::updateProgress($update, $progress, $description);
    }
};
$original = Events::$plugin->getEventTicketUpdates();
Events::$plugin->set('eventTicketUpdates', $service);
$run = static function(Event $event) use ($queue, $service, $check): array {
    $queue->progress = $service->progress = [];
    $update = $service->queueUpdate($event);
    (new UpdateEventTickets(['eventId' => $event->id, 'updateId' => $update->id]))->execute($queue);
    $row = (new Query())->select(['status', 'progress', 'description'])->from('{{%events_ticket_updates}}')->where(['id' => $update->id])->one();
    $check($row['status'] === EventTicketUpdate::STATUS_COMPLETE && (float)$row['progress'] === 1.0 && $row['description'] === 'Ticket updates complete.', 'The update must finish as complete: ' . json_encode($row));
    $check(end($queue->progress) === [100, 'Ticket updates complete.'], 'The queue must finish at 100%.');

    return $service->progress;
};

$transaction = $app->db->beginTransaction();

try {
    $small = $create('Small', 2, 1);
    $check($run($small) === [10, 50, 90, 92, 100], 'A small event must still report each ticket: ' . json_encode($service->progress));
    $check(array_column($queue->progress, 1)[2] === 'Syncing tickets (1 of 2)…', 'Each report must describe the ticket it got to.');

    $large = $create('Large', 60, 4);
    $largeWrites = $run($large);
    $largeReports = count($queue->progress);
    $pairs = array_map(static fn(Ticket $ticket): string => "$ticket->sessionId:$ticket->typeId", $tickets($large));
    $check(count($pairs) === 240 && count(array_unique($pairs)) === 240, 'Every session and ticket type must get one ticket.');
    $check($largeWrites[0] === 10 && array_slice($largeWrites, -2) === [92, 100], 'A large event must report its start, clean-up and end.');

    // A run with nothing to change keeps every ticket.
    $ids = $ticketIds($large);
    $run($large);
    $check($ticketIds($large) === $ids, 'Running again must keep the same tickets.');

    // A second ticket for the same session and type keeps the first and removes the other.
    $sessions = Session::find()->eventId($large->id)->siteId($siteId)->status(null)->all();
    $ticketTypes = TicketType::find()->eventId($large->id)->siteId($siteId)->status(null)->all();
    $first = Ticket::find()->eventId($large->id)->sessionId($sessions[0]->id)->typeId($ticketTypes[0]->id)->status(null)->one();
    $duplicate = new Ticket(['eventId' => $large->id, 'sessionId' => $sessions[0]->id, 'typeId' => $ticketTypes[0]->id]);
    $save($duplicate);
    $run($large);
    $left = Ticket::find()->eventId($large->id)->sessionId($sessions[0]->id)->typeId($ticketTypes[0]->id)->status(null)->ids();
    $check(count($left) === 1 && in_array($left[0], [$first->id, $duplicate->id]), 'Only one ticket must be left for a session and ticket type.');

    // Disabled, deleted and new parents change only their own tickets.
    $before = $ticketIds($large);
    $sessions[1]->enabled = false;
    $save($sessions[1]);
    $app->elements->deleteElement($ticketTypes[3]);
    $save(new Session(['primaryOwner' => $large, 'owner' => $large, 'siteId' => $siteId, 'startDate' => new DateTime('+90 days'), 'endDate' => new DateTime('+90 days +1 hour')]));
    $run($large);
    $after = $tickets($large);
    $disabled = array_values(array_filter($after, static fn(Ticket $ticket): bool => !$ticket->enabled));
    $check(count($after) === 61 * 3 && count(array_diff(array_column($after, 'id'), $before)) === 3, 'A deleted ticket type must lose its tickets and a new session must gain them.');
    $check(count($disabled) === 3 && array_unique(array_column($disabled, 'sessionId')) === [$sessions[1]->id], 'Only the disabled session’s tickets must be disabled.');

    $callbacks = 0;
    $large->updateTickets(static function() use (&$callbacks): void {
        $callbacks++;
    });
    $check($callbacks === 61 * 3 + 3, 'Other callers of `updateTickets()` must still hear about every ticket.');

    $check($largeWrites === array_values(array_unique($largeWrites)), 'A large event must save its progress once per whole percent; saved ' . count($largeWrites) . ' times for 240 tickets.');
    $check($largeReports <= 101, "A large event must update the queue once per whole percent; updated $largeReports times for 240 tickets.");
} finally {
    Events::$plugin->set('eventTicketUpdates', $original);

    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks ticket update progress checks on PHP " . PHP_VERSION . ".\n";
