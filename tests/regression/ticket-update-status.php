<?php

use craft\elements\User;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;
use verbb\events\models\EventTicketUpdate;

// The Ticket Status panel must only show a failed update while it's the event's latest one. New changes after a later
// successful update are ordinary pending changes.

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

// Queues an update for the event's current changes and finishes it without a worker.
$finish = static function(Event $event, ?string $error = null) use ($service, $load): void {
    $update = $service->queueUpdate($event);

    if ($error) {
        $service->markFailed($update, $error);

        return;
    }

    $load($event->id)->updateTickets();
    $service->markComplete($update);
};

$transaction = $app->db->beginTransaction();

try {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Ticket update status', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $addSession($event, '+60 days');
    $addTicketType($event, 'Standard');
    $status = static fn(): array => $service->getEventStatusPayload($load($event->id));

    $check($status()['state'] === 'pending', 'New changes are pending.');

    $finish($event, 'The first failure.');
    $payload = $status();
    $check($payload['state'] === EventTicketUpdate::STATUS_FAILED && $payload['error'] === 'The first failure.' && $payload['hasPendingChanges'], 'A failed update is shown with its error.');
    $html = $load($event->id)->getSidebarHtml(false);
    $check(str_contains($html, 'The first failure.') && str_contains($html, 'Retry ticket updates'), 'The panel offers to retry it.');

    $check($service->queueUpdate($load($event->id))->status === EventTicketUpdate::STATUS_QUEUED && $status()['state'] === EventTicketUpdate::STATUS_QUEUED, 'Retrying shows the queued update.');
    $finish($event);
    $check($status()['state'] === EventTicketUpdate::STATUS_COMPLETE, 'A successful retry clears the failure.');

    // The reported problem.
    $addSession($load($event->id), '+61 days');
    $payload = $status();
    $check($payload['state'] === 'pending' && $payload['error'] === null && $payload['hasPendingChanges'], 'New changes after a successful retry are pending, not failed: ' . json_encode($payload));
    $html = $load($event->id)->getSidebarHtml(false);
    $check(!str_contains($html, 'The first failure.') && str_contains($html, 'Apply ticket updates'), 'The panel offers to apply them and doesn’t show the old error.');

    // A new failure is shown with its own error.
    $finish($event, 'The second failure.');
    $payload = $status();
    $check($payload['state'] === EventTicketUpdate::STATUS_FAILED && $payload['error'] === 'The second failure.', 'A new failure is shown with its own error.');
    $finish($event, 'The third failure.');
    $check($status()['error'] === 'The third failure.', 'Repeated failures show the latest error.');
    $check($service->getLatestFailedUpdate((int)$event->id)?->error === 'The third failure.', 'The latest failed update can still be fetched.');
    $finish($event);
    $addSession($load($event->id), '+62 days');
    $check($status()['state'] === 'pending', 'New changes are pending again after the next success.');
    $check($service->getLatestFailedUpdate((int)$event->id)?->error === 'The third failure.', 'The latest failed update can still be fetched after a success.');
} finally {
    $transaction->rollBack();
}

echo "Passed $checks ticket update status checks on PHP " . PHP_VERSION . ".\n";
