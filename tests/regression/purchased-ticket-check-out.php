<?php

use craft\elements\User;
use verbb\events\Events;
use verbb\events\controllers\PurchasedTicketsController;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\events\PurchasedTicketEvent;
use verbb\events\services\PurchasedTickets;
use yii\base\Event as YiiEvent;

// The control panel's Check out action reports whether the check-out happened, including when a listener prevents it.
// A prevented check-out keeps the check-in, also when a cancellation checks the ticket out first.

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
$_SERVER['REQUEST_URI'] = '/' . (getenv('VERBB_TEST_CP_TRIGGER') ?: 'admin') . '/actions/events/purchased-tickets/check-out';
$_SERVER['REQUEST_METHOD'] = 'POST';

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
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$admin = User::find()->admin()->status(null)->one();
$check($admin !== null, 'An admin user is required.');
$app->user->setIdentity($admin);
// The action runs in-process, so there's no CSRF token to send.
$app->request->enableCsrfValidation = false;

$service = Events::$plugin->getPurchasedTickets();
$checkOut = static function(PurchasedTicket $purchase) use ($app): array {
    $app->session->getAllFlashes(true);
    $app->request->setBodyParams(['id' => $purchase->id]);
    (new PurchasedTicketsController('purchased-tickets', Events::$plugin))->runAction('check-out');
    $messages = ['notice' => [], 'error' => []];

    // Control panel notifications are stored as `cp-notification-<type>` flashes holding the message and its settings.
    foreach ($app->session->getAllFlashes(true) as $key => $value) {
        if (preg_match('/(notice|success|error)$/', $key, $match)) {
            $messages[$match[1] === 'error' ? 'error' : 'notice'][] = is_array($value) ? $value[0] : $value;
        }
    }

    return $messages;
};
$checkedIn = static fn(PurchasedTicket $purchase) => (bool)PurchasedTicket::find()->id($purchase->id)->status(null)->one()?->checkedIn;
$transaction = $app->db->beginTransaction();

try {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Check-out regression', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+40 days 10:00'), 'endDate' => new DateTime('+40 days 12:00')]);
    $save($session);
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 10, 'capacity' => 5]);
    $save($ticketType);
    $event->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->status(null)->one();
    $check($ticket !== null, 'The fixture event generates a ticket.');

    // Purchases are saved directly, since checkout isn't what this covers.
    $purchase = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $session->id, 'ticketTypeId' => $ticketType->id, 'ticketId' => $ticket->id]);
    $save($purchase);
    $check($service->checkInPurchasedTicket(PurchasedTicket::find()->id($purchase->id)->status(null)->one()) && $checkedIn($purchase), 'The fixture purchased ticket can be checked in.');

    // The documented listener that prevents the check-out.
    $prevent = static function(PurchasedTicketEvent $event): void {
        $event->isValid = false;
    };
    YiiEvent::on(PurchasedTickets::class, PurchasedTickets::EVENT_BEFORE_CHECK_OUT, $prevent);
    $flashes = $checkOut($purchase);
    $check($checkedIn($purchase), 'A prevented check-out leaves the ticket checked in.');
    $check($flashes['notice'] === [], 'A prevented check-out doesn’t report success: ' . json_encode($flashes));
    $check($flashes['error'] === ['Couldn’t check out purchased ticket.'], 'A prevented check-out reports an error: ' . json_encode($flashes));
    YiiEvent::off(PurchasedTickets::class, PurchasedTickets::EVENT_BEFORE_CHECK_OUT, $prevent);

    // Without the listener the check-out happens and is reported as before.
    $flashes = $checkOut($purchase);
    $check(!$checkedIn($purchase), 'An allowed check-out checks the ticket out.');
    $check($flashes === ['notice' => ['Ticket checked out.'], 'error' => []], 'An allowed check-out reports success: ' . json_encode($flashes));

    // A prevented check-out leaves the ticket it was given checked in, with its date.
    $check($service->checkInPurchasedTicket(PurchasedTicket::find()->id($purchase->id)->status(null)->one()), 'The fixture purchased ticket is checked in again.');
    $stored = PurchasedTicket::find()->id($purchase->id)->status(null)->one();
    $checkedInDate = $stored->checkedInDate;
    $afterCheckOut = 0;
    $countAfter = static function() use (&$afterCheckOut): void {
        $afterCheckOut++;
    };
    YiiEvent::on(PurchasedTickets::class, PurchasedTickets::EVENT_BEFORE_CHECK_OUT, $prevent);
    YiiEvent::on(PurchasedTickets::class, PurchasedTickets::EVENT_AFTER_CHECK_OUT, $countAfter);
    $check(!$service->checkOutPurchasedTicket($stored), 'The service reports a prevented check-out.');
    $check($stored->checkedIn && $stored->checkedInDate == $checkedInDate, 'The ticket it was given is still checked in, with its date.');

    // Cancelling a checked-in ticket while a listener prevents the check-out cancels it and keeps the check-in.
    $check($service->cancelPurchasedTicket(PurchasedTicket::find()->id($purchase->id)->status(null)->one()), 'The ticket is cancelled.');
    $cancelled = PurchasedTicket::find()->id($purchase->id)->status(null)->one();
    $check($cancelled->getIsCancelled(), 'The cancellation continues.');
    $check($cancelled->checkedIn && $cancelled->checkedInDate == $checkedInDate, 'The cancelled ticket keeps its check-in and date: ' . json_encode($cancelled->getAttributes(['checkedIn', 'checkedInDate'])));
    $check($afterCheckOut === 0, 'No check-out is reported.');
    YiiEvent::off(PurchasedTickets::class, PurchasedTickets::EVENT_BEFORE_CHECK_OUT, $prevent);

    // Without the listener, cancelling checks the ticket out as before.
    $other = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $session->id, 'ticketTypeId' => $ticketType->id, 'ticketId' => $ticket->id]);
    $save($other);
    $service->checkInPurchasedTicket(PurchasedTicket::find()->id($other->id)->status(null)->one());
    $check($service->cancelPurchasedTicket(PurchasedTicket::find()->id($other->id)->status(null)->one()) && !$checkedIn($other) && $afterCheckOut === 1, 'Cancelling without the listener checks the ticket out.');
    YiiEvent::off(PurchasedTickets::class, PurchasedTickets::EVENT_AFTER_CHECK_OUT, $countAfter);
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks purchased ticket check-out checks on PHP " . PHP_VERSION . ".\n";
