<?php

use craft\elements\User;
use craft\helpers\Json;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// Reordering ticket types doesn't add or remove tickets, so it must not make ticket updates pending. Keys stored by
// releases that included the order must still match.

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
// The key as releases up to 3.4.0 stored it.
$olderKey = static fn(Event $event): string => hash('sha256', Json::encode(array_merge(
    Session::find()->eventId($event->id)->ids(),
    TicketType::find()->eventId($event->id)->ids(),
    Ticket::find()->eventId($event->id)->ids(),
)));
$store = static function(Event $event, string $key) use ($app): void {
    $app->db->createCommand()->update('{{%events_events}}', ['ticketsCache' => $key], ['id' => $event->id])->execute();
};
// What the control panel's Move forward and Move backward actions do.
$reverse = static function(Event $event) use ($app): void {
    foreach (array_reverse(TicketType::find()->eventId($event->id)->ids()) as $i => $id) {
        $app->db->createCommand()->update('{{%elements_owners}}', ['sortOrder' => $i + 1], ['elementId' => $id, 'ownerId' => $event->id])->execute();
    }
};
$fixture = static function(string $title) use ($type, $siteId, $save, $load, $addSession, $addTicketType): Event {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => "Ticket cache key ($title)", 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $addSession($event, '+60 days');
    $addSession($event, '+61 days');
    $addTicketType($event, 'Adult');
    $addTicketType($event, 'Child');
    $load($event->id)->updateTickets();

    return $load($event->id);
};

$transaction = $app->db->beginTransaction();

try {
    $event = $fixture('reorder');
    $check(!$event->hasPendingTicketChanges(), 'Tickets start in sync.');
    $types = TicketType::find()->eventId($event->id)->ids();
    $reverse($event);
    $check(TicketType::find()->eventId($event->id)->ids() === array_reverse($types), 'The ticket types are reordered.');
    $check(!$load($event->id)->hasPendingTicketChanges(), 'Reordering ticket types leaves nothing pending.');
    $save($load($event->id));
    $check(!$load($event->id)->hasPendingTicketChanges(), 'Saving the event afterwards leaves nothing pending.');

    // Real changes are still reported, whatever the order.
    $session = $addSession($load($event->id), '+62 days');
    $check($load($event->id)->hasPendingTicketChanges(), 'Adding a session makes ticket updates pending.');
    $load($event->id)->updateTickets();
    $check(!$load($event->id)->hasPendingTicketChanges(), 'Applying them clears it.');
    $app->elements->deleteElement($session);
    $check($load($event->id)->hasPendingTicketChanges(), 'Removing a session makes ticket updates pending.');
    $load($event->id)->updateTickets();
    $late = $addTicketType($load($event->id), 'Late');
    $check($load($event->id)->hasPendingTicketChanges(), 'Adding a ticket type makes ticket updates pending.');
    $load($event->id)->updateTickets();
    $late->enabled = false;
    $save($late);
    $check($load($event->id)->hasPendingTicketChanges(), 'Disabling a ticket type makes ticket updates pending.');
    $load($event->id)->updateTickets();
    $app->elements->deleteElement(Ticket::find()->eventId($event->id)->one());
    $check($load($event->id)->hasPendingTicketChanges(), 'Deleting a ticket makes ticket updates pending.');

    // An event last updated on an older release, whose ticket types were reordered before that update.
    $event = $fixture('older key');
    $reverse($event);
    $key = $olderKey($event);
    $check($key !== $load($event->id)->getTicketCacheKey(), 'The older key depends on the order.');
    $store($event, $key);
    $check(!$load($event->id)->hasPendingTicketChanges(), 'An event in sync on an older release stays in sync after updating.');
    $session = $addSession($load($event->id), '+62 days');
    $check($load($event->id)->hasPendingTicketChanges(), 'Its real changes are still reported.');
    $app->elements->deleteElement($session, true);
    $check(!$load($event->id)->hasPendingTicketChanges(), 'Undoing the change clears it.');
    $load($event->id)->updateTickets();
    $reverse($event);
    $check(!$load($event->id)->hasPendingTicketChanges(), 'Reordering leaves nothing pending once ticket updates have been applied on this release.');

    // An event with changes pending on an older release.
    $event = $fixture('older pending');
    $store($event, $olderKey($event));
    $addTicketType($load($event->id), 'Late');
    $check($load($event->id)->hasPendingTicketChanges(), 'An event with pending changes on an older release still reports them.');
} finally {
    $transaction->rollBack();
}

echo "Passed $checks ticket cache key checks on PHP " . PHP_VERSION . ".\n";
