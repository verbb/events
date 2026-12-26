<?php

use craft\db\Query;
use craft\elements\User;
use craft\events\MultiElementActionEvent;
use craft\services\Elements;
use verbb\events\Events;
use verbb\events\controllers\PurchasedTicketsController;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use yii\base\Event as YiiEvent;
use yii\base\ModelEvent;

// Saving a purchased ticket that was loaded before it was cancelled, restored, checked in or checked out must keep that
// change, while values set on it are still saved. Needs a disposable application with an event type. Fixtures roll back.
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
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ACCEPT'] = 'application/json';
require $appPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';
if ($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() !== $database) {
    throw new RuntimeException('An explicitly named disposable database is required.');
}
$app->getRequest()->enableCsrfValidation = false;
$app->user->setIdentity(User::find()->admin()->status(null)->one());
$checks = 0;
$check = static function(bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0];
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$service = Events::$plugin->getPurchasedTickets();
$load = static fn(int $id): PurchasedTicket => PurchasedTicket::find()->id($id)->status(null)->one();
$row = static fn(int $id): array => (new Query())
    ->select(['reservationStatus', 'cancelledAt', 'cancelledReason', 'cancelledById', 'checkedIn', 'checkedInDate'])
    ->from('{{%events_purchased_tickets}}')
    ->where(['id' => $id])
    ->one();
$isCancelled = static fn(array $row, string $reason): bool => $row['reservationStatus'] === PurchasedTicket::RESERVATION_STATUS_CANCELLED && $row['cancelledAt'] !== null && $row['cancelledReason'] === $reason && $row['cancelledById'] !== null;
$isActive = static fn(array $row): bool => $row['reservationStatus'] === PurchasedTicket::RESERVATION_STATUS_ACTIVE && $row['cancelledAt'] === null && $row['cancelledReason'] === null && $row['cancelledById'] === null;
$isCheckedIn = static fn(array $row): bool => $row['checkedIn'] && $row['checkedInDate'] !== null;
$isCheckedOut = static fn(array $row): bool => !$row['checkedIn'] && $row['checkedInDate'] === null;

$transaction = $app->db->beginTransaction();
try {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Stale save regression', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+2 months'), 'endDate' => new DateTime('+2 months +2 hours')]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Seat', 'price' => 10, 'capacity' => 50]));
    $event->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->siteId($siteId)->status(null)->one();
    $purchase = static function() use ($event, $ticket, $save): int {
        $purchasedTicket = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $ticket->sessionId, 'ticketTypeId' => $ticket->typeId, 'ticketId' => $ticket->id]);
        $save($purchasedTicket);

        return (int)$purchasedTicket->id;
    };

    // Each change is made after the ticket being saved was loaded.
    $id = $purchase();
    $stale = $load($id);
    $check($service->cancelPurchasedTicket($load($id), 'Refunded'), 'The fixture must cancel.');
    $save($stale);
    $check($isCancelled($row($id), 'Refunded'), 'A stale save must not undo a cancellation: ' . json_encode($row($id)));
    $check($stale->getIsCancelled() && $stale->cancelledReason === 'Refunded', 'The saved purchased ticket must have the stored status.');
    $save($stale);
    $check($isCancelled($row($id), 'Refunded'), 'Saving it again must not undo the cancellation either.');

    $stale = $load($id);
    $check($service->restorePurchasedTicket($load($id)), 'The fixture must restore.');
    $save($stale);
    $check($isActive($row($id)), 'A stale save must not undo a restore: ' . json_encode($row($id)));

    $stale = $load($id);
    $check($service->checkInPurchasedTicket($load($id)), 'The fixture must check in.');
    $checkedInDate = $row($id)['checkedInDate'];
    $save($stale);
    $check($isCheckedIn($row($id)) && $row($id)['checkedInDate'] === $checkedInDate, 'A stale save must not undo a check-in: ' . json_encode($row($id)));

    $stale = $load($id);
    $check($service->checkOutPurchasedTicket($load($id)), 'The fixture must check out.');
    $save($stale);
    $check($isCheckedOut($row($id)), 'A stale save must not undo a check-out: ' . json_encode($row($id)));

    // A resave loads every ticket before it saves the first one.
    $ids = [$purchase(), $purchase(), $purchase()];
    $change = static function(MultiElementActionEvent $event) use ($service, $load, $ids): void {
        if ($event->position === 1) {
            $service->cancelPurchasedTicket($load($ids[1]), 'During resave');
            $service->checkInPurchasedTicket($load($ids[2]));
        }
    };
    YiiEvent::on(Elements::class, Elements::EVENT_BEFORE_RESAVE_ELEMENT, $change);
    try {
        $app->elements->resaveElements(PurchasedTicket::find()->id($ids)->status(null)->orderBy(['elements.id' => SORT_ASC]));
    } finally {
        YiiEvent::off(Elements::class, Elements::EVENT_BEFORE_RESAVE_ELEMENT, $change);
    }
    $check($isActive($row($ids[0])) && $isCheckedOut($row($ids[0])), 'A resave must leave an unchanged ticket as it was.');
    $check($isCancelled($row($ids[1]), 'During resave'), 'A resave must not undo a cancellation: ' . json_encode($row($ids[1])));
    $check($isActive($row($ids[2])) && $isCheckedIn($row($ids[2])), 'A resave must not undo a check-in: ' . json_encode($row($ids[2])));

    // Values that custom code sets are saved, including while resaving and when they're set back again.
    $id = $purchase();
    $custom = $load($id);
    $custom->checkedIn = true;
    $custom->checkedInDate = new DateTime('2026-01-02 03:04:05', new DateTimeZone('UTC'));
    $save($custom);
    $check($row($id)['checkedIn'] && $row($id)['checkedInDate'] === '2026-01-02 03:04:05', 'A check-in set on the element must be saved.');
    $custom->checkedInDate->modify('+1 day');
    $save($custom);
    $check($row($id)['checkedInDate'] === '2026-01-03 03:04:05', 'A check-in date changed in place must be saved.');
    $custom->checkedIn = false;
    $custom->checkedInDate = null;
    $save($custom);
    $check($isCheckedOut($row($id)), 'A check-in cleared on the same element must be saved.');
    $custom->reservationStatus = PurchasedTicket::RESERVATION_STATUS_CANCELLED;
    $custom->cancelledReason = 'Custom';
    $save($custom);
    $check($row($id)['reservationStatus'] === PurchasedTicket::RESERVATION_STATUS_CANCELLED && $row($id)['cancelledReason'] === 'Custom', 'A cancellation set on the element must be saved.');
    $custom->reservationStatus = PurchasedTicket::RESERVATION_STATUS_ACTIVE;
    $custom->cancelledReason = null;
    $save($custom);
    $check($isActive($row($id)), 'A reservation set back to active on the same element must be saved.');
    $set = static function(MultiElementActionEvent $event): void {
        $event->element->checkedIn = true;
        $event->element->checkedInDate = new DateTime();
    };
    YiiEvent::on(Elements::class, Elements::EVENT_BEFORE_RESAVE_ELEMENT, $set);
    try {
        $app->elements->resaveElements(PurchasedTicket::find()->id($id)->status(null));
    } finally {
        YiiEvent::off(Elements::class, Elements::EVENT_BEFORE_RESAVE_ELEMENT, $set);
    }
    $check($isCheckedIn($row($id)), 'A check-in set while resaving must be saved.');

    // One value set on a stale ticket doesn't bring its other old values with it.
    $id = $purchase();
    $custom = $load($id);
    $service->cancelPurchasedTicket($load($id), 'Refunded');
    $custom->checkedInDate = new DateTime('2026-01-02 03:04:05', new DateTimeZone('UTC'));
    $save($custom);
    $check($isCancelled($row($id), 'Refunded') && $row($id)['checkedInDate'] === '2026-01-02 03:04:05', 'Setting a check-in date on a stale ticket must save it and keep the cancellation: ' . json_encode($row($id)));

    // The service's own changes are saved from a stale ticket, whatever it was loaded with.
    $id = $purchase();
    $service->checkInPurchasedTicket($load($id));
    $stale = $load($id);
    $service->checkOutPurchasedTicket($load($id));
    $check($service->checkInPurchasedTicket($stale) && $isCheckedIn($row($id)), 'A ticket loaded as checked in, and checked out since, must check in: ' . json_encode($row($id)));
    $service->checkOutPurchasedTicket($load($id));
    $stale = $load($id);
    $service->checkInPurchasedTicket($load($id));
    $check($service->checkOutPurchasedTicket($stale) && $isCheckedOut($row($id)), 'A ticket loaded as checked out, and checked in since, must check out: ' . json_encode($row($id)));
    $service->checkInPurchasedTicket($load($id));
    $same = $load($id);
    $check($service->cancelPurchasedTicket($same, 'Same object') && $isCancelled($row($id), 'Same object') && $isCheckedOut($row($id)), 'A checked-in ticket must cancel.');
    $check($service->restorePurchasedTicket($same) && $isActive($row($id)), 'The same object must restore: ' . json_encode($row($id)));
    $check($service->checkInPurchasedTicket($same) && $isCheckedIn($row($id)), 'The same object must check in.');

    // Restoring clears the details of the latest cancellation, not just the one that was loaded.
    $id = $purchase();
    $service->cancelPurchasedTicket($load($id));
    $stale = $load($id);
    $service->restorePurchasedTicket($load($id));
    $service->cancelPurchasedTicket($load($id), 'Second time');
    $check($service->restorePurchasedTicket($stale) && $isActive($row($id)), 'Restoring must clear every cancellation detail: ' . json_encode($row($id)));

    // A refused restore leaves the ticket with its stored status, so saving it later doesn't undo a restore.
    $id = $purchase();
    $service->cancelPurchasedTicket($load($id), 'Refunded');
    $stale = $load($id);
    $service->restorePurchasedTicket($load($id));
    $check(!$service->restorePurchasedTicket($stale), 'A ticket that was restored since it was loaded can’t be restored again.');
    $save($stale);
    $check($stale->getIsActive() && $isActive($row($id)), 'Saving a ticket after a refused restore must not undo the earlier restore: ' . json_encode($row($id)));

    // Nor does it undo a check-in made since the ticket was restored.
    $id = $purchase();
    $service->cancelPurchasedTicket($load($id));
    $stale = $load($id);
    $service->restorePurchasedTicket($load($id));
    $service->checkInPurchasedTicket($load($id));
    $check(!$service->restorePurchasedTicket($stale) && $stale->checkedIn, 'A refused restore must leave the ticket with its stored check-in.');
    $save($stale);
    $check($isActive($row($id)) && $isCheckedIn($row($id)), 'Saving a ticket after a refused restore must not undo a later check-in: ' . json_encode($row($id)));

    // A refused cancellation doesn't check a cancelled ticket in again.
    $id = $purchase();
    $service->checkInPurchasedTicket($load($id));
    $stale = $load($id);
    $service->cancelPurchasedTicket($load($id), 'Refunded');
    $check(!$service->cancelPurchasedTicket($stale) && !$stale->checkedIn, 'A refused cancellation must leave the ticket with its stored check-in.');
    $save($stale);
    $check($isCancelled($row($id), 'Refunded') && $isCheckedOut($row($id)), 'Saving a ticket after a refused cancellation must not check it in again: ' . json_encode($row($id)));

    // The same when the restore can't be saved, whether the save is refused or fails. Its old cancellation mustn't come back
    // once someone else has restored the ticket.
    foreach (['refused' => static function(ModelEvent $event): void {
        $event->isValid = false;
    }, 'fails' => static function(): void {
        throw new RuntimeException('Fixture save failure.');
    }] as $label => $stop) {
        $id = $purchase();
        $service->cancelPurchasedTicket($load($id), 'Refunded');
        $given = $load($id);
        YiiEvent::on(PurchasedTicket::class, PurchasedTicket::EVENT_BEFORE_SAVE, $stop);
        try {
            $restored = $service->restorePurchasedTicket($given);
        } catch (RuntimeException) {
            $restored = false;
        } finally {
            YiiEvent::off(PurchasedTicket::class, PurchasedTicket::EVENT_BEFORE_SAVE, $stop);
        }
        $check(!$restored && $given->getIsCancelled() && $given->cancelledReason === 'Refunded', "A restore that can’t be saved leaves the ticket cancelled ($label).");
        $check($service->restorePurchasedTicket($load($id)), 'Someone else must be able to restore it.');
        $save($given);
        $check($isActive($row($id)), "Saving a ticket after its restore couldn’t be saved must not undo a later restore ($label): " . json_encode($row($id)));
    }

    // Enabling a ticket checks the capacity for its stored status, not the one it was loaded with.
    $id = $purchase();
    $service->cancelPurchasedTicket($load($id), 'Refunded');
    $disabled = $load($id);
    $disabled->enabled = false;
    $save($disabled);
    $stale = $load($id);
    $check($service->restorePurchasedTicket($load($id)), 'A disabled ticket must restore.');
    $setCapacity = static fn(int $capacity) => $app->db->createCommand()->update('{{%events_ticket_types}}', ['capacity' => $capacity], ['id' => $ticket->typeId])->execute();
    $setCapacity(0);
    $stale->enabled = true;
    $check(!$app->elements->saveElement($stale) && $stale->hasErrors('enabled'), 'A ticket restored since it was loaded must not be enabled without a seat.');
    $check(!$load($id)->enabled, 'The refused ticket must stay disabled.');
    $setCapacity(50);
    $stale = $load($id);
    $stale->enabled = true;
    $save($stale);
    $check($load($id)->enabled && $isActive($row($id)), 'It must be enabled once there’s a seat.');

    // A save that changes none of these values doesn't write the purchased ticket's row, where it could wait for checkout.
    $app->db->createCommand()->update('{{%events_purchased_tickets}}', ['dateUpdated' => '2020-01-01 00:00:00'], ['id' => $id])->execute();
    $app->elements->resaveElements(PurchasedTicket::find()->id($id)->status(null));
    $check((new Query())->select('dateUpdated')->from('{{%events_purchased_tickets}}')->where(['id' => $id])->scalar() === '2020-01-01 00:00:00', 'An unchanged save must not write the purchased ticket’s row.');

    // The control panel's save.
    $cpSave = static function(array $params) use ($app): void {
        $app->getRequest()->setIsCpRequest(true);
        $app->getRequest()->setBodyParams($params);
        (new PurchasedTicketsController('purchased-tickets', Events::$plugin))->runAction('save');
    };
    $id = $purchase();
    $cpSave(['id' => $id, 'checkedIn' => '1']);
    $check((bool)$row($id)['checkedIn'], 'A check-in posted to the save action must be saved.');
    $cancelled = false;
    $during = static function() use ($service, $load, $id, &$cancelled): void {
        if (!$cancelled) {
            $cancelled = true;
            $service->cancelPurchasedTicket($load($id), 'During save');
        }
    };
    YiiEvent::on(PurchasedTicket::class, PurchasedTicket::EVENT_BEFORE_VALIDATE, $during);
    try {
        $cpSave(['id' => $id]);
    } finally {
        YiiEvent::off(PurchasedTicket::class, PurchasedTicket::EVENT_BEFORE_VALIDATE, $during);
    }
    $check($cancelled && $isCancelled($row($id), 'During save'), 'A control panel save must not undo a cancellation: ' . json_encode($row($id)));

    // Copies are saved with their own values.
    $copy = $app->elements->duplicateElement($load($id));
    $check($row($copy->id)['reservationStatus'] === PurchasedTicket::RESERVATION_STATUS_CANCELLED, 'A duplicate must keep the original’s status.');
} finally {
    $transaction->rollBack();
}
echo "Passed $checks purchased ticket stale save checks on PHP " . PHP_VERSION . ".\n";
