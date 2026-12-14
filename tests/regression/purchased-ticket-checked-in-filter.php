<?php

use craft\db\Query;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// Purchased tickets that were never checked in must match `checkedIn(false)`, both when created the way checkout creates
// them (no `checkedIn` value) and for rows already stored with `checkedIn` null.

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
$stored = static fn(int $id) => (new Query())->select(['checkedIn'])->from('{{%events_purchased_tickets}}')->where(['id' => $id])->scalar();
// ID lists are compared sorted, so the checks don't depend on the query's default `dateCreated` order, which ties
// whenever the fixtures share a second.
$sorted = static function(array $ids): array {
    $ids = array_map('intval', $ids);
    sort($ids);

    return $ids;
};
$ids = static fn(?bool $checkedIn, int $eventId) => $sorted(PurchasedTicket::find()->eventId($eventId)->checkedIn($checkedIn)->status(null)->ids());
$transaction = $app->db->beginTransaction();

try {
    $event = new Event(['title' => 'Checked in filter fixture', 'typeId' => $type->id, 'siteId' => $siteId, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+1 day'), 'endDate' => new DateTime('+1 day +1 hour')]);
    $save($session);
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Standard', 'price' => 25, 'capacity' => 20]);
    $save($ticketType);
    $event->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->siteId($siteId)->one();
    $check($ticket !== null, 'Ticket generation succeeds.');

    // As `TicketCapacity::allocateOrder()` does at checkout, with no `checkedIn` value.
    $config = ['eventId' => $event->id, 'sessionId' => $session->id, 'ticketTypeId' => $ticketType->id, 'ticketId' => $ticket->id];
    $new = new PurchasedTicket($config);
    $save($new);
    $arrived = new PurchasedTicket($config);
    $save($arrived);
    $check(Events::$plugin->getPurchasedTickets()->checkInPurchasedTicket($arrived), 'A ticket can be checked in.');
    $returned = new PurchasedTicket($config);
    $save($returned);
    $check(Events::$plugin->getPurchasedTickets()->checkInPurchasedTicket($returned) && Events::$plugin->getPurchasedTickets()->checkOutPurchasedTicket($returned), 'A ticket can be checked in and out again.');

    $check($ids(false, $event->id) === $sorted([$new->id, $returned->id]), '`checkedIn(false)` returns the new and checked-out tickets: ' . json_encode($ids(false, $event->id)));
    $check(!in_array($stored($new->id), [null, '', true, 1, '1'], true), 'A new purchased ticket is stored as not checked in, not null: ' . var_export($stored($new->id), true));
    $check($ids(true, $event->id) === [$arrived->id], '`checkedIn(true)` returns only the checked-in ticket.');
    $check(count($ids(null, $event->id)) === 3, 'No filter returns all three.');

    // A row stored by earlier versions, with `checkedIn` null.
    $app->db->createCommand()->update('{{%events_purchased_tickets}}', ['checkedIn' => null], ['id' => $new->id])->execute();
    $check($stored($new->id) === null, 'The legacy row is null.');
    $check($ids(false, $event->id) === $sorted([$new->id, $returned->id]), '`checkedIn(false)` still matches a legacy null row.');
    $check($ids(true, $event->id) === [$arrived->id], '`checkedIn(true)` doesn’t match a legacy null row.');

    // The migration stores legacy rows as not checked in.
    $migration = new \verbb\events\migrations\m261209_000000_purchased_ticket_checked_in();
    $migration->compact = true;
    $check($migration->safeUp(), 'The migration runs.');
    $check(!in_array($stored($new->id), [null, '', true, 1, '1'], true), 'The migration stores the legacy row as not checked in.');
    $check(in_array($stored($arrived->id), [true, 1, '1'], true), 'The migration leaves checked-in rows alone.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks purchased ticket checked-in filter checks on PHP " . PHP_VERSION . ".\n";
