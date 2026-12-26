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
use yii\base\ModelEvent;

// A check-in or check-out that's refused or can't be saved must leave the purchased ticket it was given as it was. The
// control panel's Check in action shows its edit page from that same object.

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
$_SERVER['REQUEST_URI'] = '/' . (getenv('VERBB_TEST_CP_TRIGGER') ?: 'admin') . '/actions/events/purchased-tickets/check-in';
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
$load = static fn(int $id): PurchasedTicket => PurchasedTicket::find()->id($id)->status(null)->one();
$during = static function(string $class, string $name, callable $handler, callable $run): mixed {
    YiiEvent::on($class, $name, $handler);
    try {
        return $run();
    } finally {
        YiiEvent::off($class, $name, $handler);
    }
};
$checkIn = static fn(callable $handler, PurchasedTicket $purchasedTicket): bool => $during(PurchasedTickets::class, PurchasedTickets::EVENT_BEFORE_CHECK_IN, $handler, fn() => $service->checkInPurchasedTicket($purchasedTicket));
$notCheckedIn = static fn(PurchasedTicket $purchasedTicket): bool => !$purchasedTicket->checkedIn && $purchasedTicket->checkedInDate === null;
$refuse = static function(PurchasedTicketEvent $event): void {
    $event->isValid = false;
};
$failSave = static function(ModelEvent $event): void {
    $event->isValid = false;
};
$transaction = $app->db->beginTransaction();

try {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Refused check-in regression', 'postDate' => new DateTime('-1 day')]);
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
    $id = (int)$purchase->id;

    // The documented listener that prevents the check-in, through the Check in action.
    $app->request->setBodyParams(['id' => $id]);
    $during(PurchasedTickets::class, PurchasedTickets::EVENT_BEFORE_CHECK_IN, $refuse, fn() => (new PurchasedTicketsController('purchased-tickets', Events::$plugin))->runAction('check-in'));
    $shown = $app->urlManager->getRouteParams()['purchasedTicket'] ?? null;
    $check($shown instanceof PurchasedTicket && $shown->id === $id, 'A refused check-in shows the edit page again.');
    $check($notCheckedIn($shown), 'The edit page must not show a refused check-in as checked in.');
    $check($notCheckedIn($load($id)), 'A refused check-in isn’t saved.');

    // The other ways a listener or a failed save stops a check-in.
    $cases = [
        'isValid set to false' => $refuse,
        'checkedIn set back to false' => static function(PurchasedTicketEvent $event): void {
            $event->purchasedTicket->checkedIn = false;
        },
        'another purchased ticket' => static function(PurchasedTicketEvent $event): void {
            $event->purchasedTicket = new PurchasedTicket(['checkedIn' => true]);
        },
        'the same ticket loaded again, then refused' => static function(PurchasedTicketEvent $event) use ($load): void {
            $event->purchasedTicket = $load($event->purchasedTicket->id);
            $event->isValid = false;
        },
        'cancelled meanwhile' => static function(PurchasedTicketEvent $event) use ($app): void {
            $app->db->createCommand()->update('{{%events_purchased_tickets}}', ['reservationStatus' => PurchasedTicket::RESERVATION_STATUS_CANCELLED], ['id' => $event->purchasedTicket->id])->execute();
        },
    ];

    foreach ($cases as $label => $handler) {
        $given = $load($id);
        $check(!$checkIn($handler, $given), "The check-in is refused ($label).");
        $check($notCheckedIn($given), "The ticket it was given isn’t checked in and has no date ($label).");
        $check($notCheckedIn($load($id)), "Nothing is saved ($label).");
        $app->db->createCommand()->update('{{%events_purchased_tickets}}', ['reservationStatus' => PurchasedTicket::RESERVATION_STATUS_ACTIVE], ['id' => $id])->execute();
    }

    $failCheckIn = static fn(PurchasedTicket $purchasedTicket): bool => $during(PurchasedTicket::class, PurchasedTicket::EVENT_BEFORE_SAVE, $failSave, fn() => $service->checkInPurchasedTicket($purchasedTicket));
    $given = $load($id);
    $check(!$failCheckIn($given), 'A check-in that can’t be saved is reported.');
    $check($notCheckedIn($given), 'A ticket whose check-in couldn’t be saved isn’t checked in and has no date.');

    // The same when a listener replaces the ticket with another copy of it.
    $given = $load($id);
    $copy = $load($id);
    $copy->checkedIn = true;
    $copy->checkedInDate = new DateTime();
    $check(!$checkIn(static function(PurchasedTicketEvent $event) use ($copy, $failSave): void {
        $event->purchasedTicket = $copy;
        $copy->on(PurchasedTicket::EVENT_BEFORE_SAVE, $failSave);
    }, $given), 'A check-in of a replaced copy that can’t be saved is reported.');
    $check($notCheckedIn($given), 'The original isn’t checked in when its copy couldn’t be saved.');
    $check($notCheckedIn($copy), 'The copy that couldn’t be saved isn’t checked in.');

    // A listener that saves the ticket has already stored its check-in, so the ticket must show that when the check-in is
    // then refused or can't be saved.
    foreach (['refused' => $refuse, 'not saved' => static fn(PurchasedTicketEvent $event) => $event->purchasedTicket->on(PurchasedTicket::EVENT_BEFORE_SAVE, $failSave)] as $label => $then) {
        $given = $load($id);
        $check(!$checkIn(static function(PurchasedTicketEvent $event) use ($save, $then): void {
            $save($event->purchasedTicket);
            $then($event);
        }, $given), "A check-in that a listener saved, and is then $label, is reported.");
        $stored = $load($id);
        $check($stored->checkedIn && $given->checkedIn && $given->checkedInDate == $stored->checkedInDate, "The ticket shows the check-in the listener saved ($label): " . json_encode([$stored->checkedIn, $given->checkedIn]));
        $check($service->checkOutPurchasedTicket($load($id)), 'The fixture ticket checks out.');
    }

    // Saving the ticket after a refusal doesn't check it in.
    $given = $load($id);
    $checkIn($refuse, $given);
    $save($given);
    $check($notCheckedIn($load($id)), 'Saving a ticket after a refused check-in doesn’t check it in.');

    // An allowed check-in still works on the same object, with a date set by a listener.
    $check($checkIn(static function(PurchasedTicketEvent $event): void {
        $event->purchasedTicket->checkedInDate = new DateTime('2026-01-02 03:04:00');
    }, $given), 'An allowed check-in succeeds after a refused one.');
    $check($given->checkedIn && $given->checkedInDate->format('Y-m-d H:i') === '2026-01-02 03:04', 'The ticket is checked in with the listener’s date.');
    $stored = $load($id);
    $check($stored->checkedIn && $stored->checkedInDate == $given->checkedInDate, 'The check-in and its date are saved.');

    // A second check-in is refused before anything changes.
    $check(!$service->checkInPurchasedTicket($stored) && $stored->checkedIn && $stored->checkedInDate == $given->checkedInDate, 'A ticket that’s already checked in keeps its check-in and date.');

    // A check-out that can't be saved keeps the check-in, as a prevented one does.
    $check(!$during(PurchasedTicket::class, PurchasedTicket::EVENT_BEFORE_SAVE, $failSave, fn() => $service->checkOutPurchasedTicket($stored)), 'A check-out that can’t be saved is reported.');
    $check($stored->checkedIn && $stored->checkedInDate == $given->checkedInDate, 'A ticket whose check-out couldn’t be saved is still checked in, with its date.');
    $check($service->checkOutPurchasedTicket($stored) && $notCheckedIn($stored) && $notCheckedIn($load($id)), 'An allowed check-out still works.');

    // It shows the stored check-in when the ticket was checked out after it was loaded.
    $service->checkInPurchasedTicket($load($id));
    $stale = $load($id);
    $service->checkOutPurchasedTicket($load($id));
    $failCheckOut = static fn(PurchasedTicket $purchasedTicket): bool => $during(PurchasedTicket::class, PurchasedTicket::EVENT_BEFORE_SAVE, $failSave, fn() => $service->checkOutPurchasedTicket($purchasedTicket));
    $check(!$failCheckOut($stale) && $notCheckedIn($stale), 'A failed check-out of a ticket that was checked out meanwhile shows it as checked out.');
    $save($stale);
    $check($notCheckedIn($load($id)), 'Saving it afterwards doesn’t check it in again.');

    // Saving a ticket after a failed check-in or check-out keeps its stored check-in.
    $given = $load($id);
    $failCheckIn($given);
    $save($given);
    $check($notCheckedIn($load($id)), 'Saving a ticket after a failed check-in doesn’t check it in.');
    $service->checkInPurchasedTicket($load($id));
    $given = $load($id);
    $failCheckOut($given);
    $save($given);
    $check($load($id)->checkedIn && $load($id)->checkedInDate !== null, 'Saving a ticket after a failed check-out doesn’t check it out.');

    // Saving a ticket after a failed or refused check-in or check-out doesn't undo a change made since.
    $given = $load($id);
    $failCheckOut($given);
    $check($service->checkOutPurchasedTicket($load($id)), 'The fixture ticket checks out.');
    $save($given);
    $check($notCheckedIn($load($id)), 'Saving a ticket after a failed check-out must not undo a later check-out.');
    $given = $load($id);
    $failCheckIn($given);
    $check($service->checkInPurchasedTicket($load($id)), 'The fixture ticket checks in.');
    $save($given);
    $check($load($id)->checkedIn && $load($id)->checkedInDate !== null, 'Saving a ticket after a failed check-in must not undo a later check-in.');

    // This ticket was loaded as checked in, and has been checked out since.
    $given = $load($id);
    $service->checkOutPurchasedTicket($load($id));
    $check(!$checkIn($refuse, $given) && $notCheckedIn($given), 'The check-in of a ticket that was checked out meanwhile is refused.');
    $check($service->checkInPurchasedTicket($load($id)), 'The fixture ticket checks in.');
    $save($given);
    $check($load($id)->checkedIn && $load($id)->checkedInDate !== null, 'Saving a ticket after a refused check-in must not undo a later check-in.');

    // A listener saved this check-in before it was refused.
    $service->checkOutPurchasedTicket($load($id));
    $given = $load($id);
    $check(!$checkIn(static function(PurchasedTicketEvent $event) use ($save): void {
        $save($event->purchasedTicket);
        $event->isValid = false;
    }, $given) && $given->checkedIn, 'The check-in a listener saved is refused.');
    $check($service->checkOutPurchasedTicket($load($id)), 'The fixture ticket checks out.');
    $save($given);
    $check($notCheckedIn($load($id)), 'Saving a ticket after a refused check-in must not undo a later check-out.');
    $service->checkInPurchasedTicket($load($id));

    // A cancellation goes ahead when only its check-out can't be saved, and keeps the check-in, as when a listener prevents
    // the check-out.
    $checkedInDate = $load($id)->checkedInDate;
    $failFirst = static function(ModelEvent $event) use (&$failFirst): void {
        YiiEvent::off(PurchasedTicket::class, PurchasedTicket::EVENT_BEFORE_SAVE, $failFirst);
        $event->isValid = false;
    };
    $check($during(PurchasedTicket::class, PurchasedTicket::EVENT_BEFORE_SAVE, $failFirst, fn() => $service->cancelPurchasedTicket($load($id))), 'The ticket cancels when its check-out can’t be saved.');
    $cancelled = $load($id);
    $check($cancelled->getIsCancelled() && $cancelled->checkedIn && $cancelled->checkedInDate == $checkedInDate, 'The cancelled ticket keeps its check-in and date: ' . json_encode($cancelled->getAttributes(['reservationStatus', 'checkedIn', 'checkedInDate'])));
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks refused check-in checks on PHP " . PHP_VERSION . ".\n";
