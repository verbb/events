<?php

use craft\elements\User;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\elements\actions\CancelPurchasedTickets;
use verbb\events\elements\actions\RestorePurchasedTickets;
use verbb\events\events\PurchasedTicketEvent;
use verbb\events\services\PurchasedTickets;

// When only some of the selected purchased tickets can be restored or cancelled, the message has to say so.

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
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'The connected database must match the explicitly named disposable database.');

$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0];
$siteId = (int)array_key_first($type->getSiteSettings());
$app->getSites()->setCurrentSite($siteId);
// Runs an action on some purchased tickets. Returns whether it succeeded, its message and the ones left active.
$run = static function(string $class, array $ids): array {
    $action = new $class();
    $result = $action->performAction(PurchasedTicket::find()->id($ids)->status(null)->orderBy(['elements.id' => SORT_ASC]));

    return [$result, $action->getMessage(), PurchasedTicket::find()->id($ids)->reservationStatus('active')->status(null)->orderBy(['elements.id' => SORT_ASC])->ids()];
};

$transaction = $app->db->beginTransaction();

try {
    $app->getUser()->setIdentity(User::find()->admin()->one());

    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Action messages', 'capacity' => 3]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+90 days 10:00'), 'endDate' => new DateTime('+90 days 12:00')]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 0]));
    $event->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->status(null)->one();
    $ids = [];

    foreach ([1, 2, 3] as $i) {
        $purchasedTicket = new PurchasedTicket(['eventId' => $ticket->eventId, 'sessionId' => $ticket->sessionId, 'ticketId' => $ticket->id, 'ticketTypeId' => $ticket->typeId]);
        $save($purchasedTicket);
        $ids[] = $purchasedTicket->id;
    }

    $check($run(CancelPurchasedTickets::class, $ids) === [true, 'Purchased tickets cancelled.', []], 'All three are cancelled.');
    $check($run(CancelPurchasedTickets::class, $ids) === [false, 'No purchased tickets were cancelled.', []], 'None are left to cancel.');
    $check($run(RestorePurchasedTickets::class, $ids) === [true, 'Purchased tickets restored.', $ids], 'All three are restored while there’s room.');

    // Room for two, then for none
    $run(CancelPurchasedTickets::class, $ids);
    $setCapacity = static function(int $capacity) use ($event, $save): void {
        $event = Event::find()->id($event->id)->status(null)->one();
        $event->capacity = $capacity;
        $save($event);
    };
    $setCapacity(2);
    $result = $run(RestorePurchasedTickets::class, $ids);
    $check($result === [true, '2 purchased tickets restored. 1 couldn’t be restored and is still cancelled.', array_slice($ids, 0, 2)], 'Restoring some says how many weren’t: ' . json_encode($result, JSON_UNESCAPED_UNICODE));
    $result = $run(RestorePurchasedTickets::class, $ids);
    $check($result === [false, 'No purchased tickets were restored.', array_slice($ids, 0, 2)], 'Restoring none says so: ' . json_encode($result, JSON_UNESCAPED_UNICODE));

    // One that's already active didn't need restoring, so it isn't reported
    $setCapacity(3);
    $result = $run(RestorePurchasedTickets::class, $ids);
    $check($result === [true, 'Purchased tickets restored.', $ids], 'Already active ones aren’t counted as refused: ' . json_encode($result, JSON_UNESCAPED_UNICODE));

    // Custom code can prevent a cancellation
    $prevent = static function(PurchasedTicketEvent $e) use ($ids): void {
        $e->isValid = $e->purchasedTicket->id === $ids[0];
    };
    Events::$plugin->getPurchasedTickets()->on(PurchasedTickets::EVENT_BEFORE_CANCEL, $prevent);
    $result = $run(CancelPurchasedTickets::class, $ids);
    $check($result === [true, '1 purchased ticket cancelled. 2 couldn’t be cancelled and are still active.', array_slice($ids, 1)], 'Cancelling some says how many weren’t: ' . json_encode($result, JSON_UNESCAPED_UNICODE));
    Events::$plugin->getPurchasedTickets()->off(PurchasedTickets::EVENT_BEFORE_CANCEL, $prevent);
    $result = $run(CancelPurchasedTickets::class, $ids);
    $check($result === [true, 'Purchased tickets cancelled.', []], 'Already cancelled ones aren’t counted as refused: ' . json_encode($result, JSON_UNESCAPED_UNICODE));
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks purchased ticket action message checks on PHP " . PHP_VERSION . ".\n";
