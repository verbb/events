<?php

use craft\db\Query;
use craft\db\Table;
use craft\elements\ElementCollection;
use craft\elements\User;
use craft\helpers\Db;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\elements\actions\DeleteSessions;
use verbb\events\migrations\m260708_000000_purchased_ticket_reservation_status;
use verbb\events\migrations\m261209_000000_restore_migrated_purchased_tickets;

// A session with purchased tickets can't be deleted on its own, as the purchased tickets would lose their session and
// ticket. Disabled and cancelled purchased tickets count, trashed ones don't. Deleting the whole event still works.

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
$siteId = $app->getSites()->getPrimarySite()->id;
$service = Events::$plugin->getPurchasedTickets();

// An event with two sessions and one ticket type.
$build = static function($eventType = null) use ($type, $siteId, $save): array {
    $event = new Event(['typeId' => ($eventType ?? $type)->id, 'siteId' => $siteId, 'title' => 'Session delete']);
    $save($event);
    $first = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+90 days 10:00'), 'endDate' => new DateTime('+90 days 12:00')]);
    $save($first);
    $second = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+91 days 10:00'), 'endDate' => new DateTime('+91 days 12:00')]);
    $save($second);
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 0]));
    $event->updateTickets();

    return [$event, $first, $second];
};
$buy = static function(Session $session) use ($save): PurchasedTicket {
    $ticket = Ticket::find()->sessionId($session->id)->status(null)->one();
    $purchasedTicket = new PurchasedTicket(['eventId' => $ticket->eventId, 'sessionId' => $ticket->sessionId, 'ticketId' => $ticket->id, 'ticketTypeId' => $ticket->typeId]);
    $save($purchasedTicket);

    return $purchasedTicket;
};
$session = static fn(int $id, bool $trashed = false): ?Session => Session::find()->id($id)->status(null)->trashed($trashed)->one();
$load = static fn(int $id): PurchasedTicket => PurchasedTicket::find()->id($id)->status(null)->one();
$action = static function(int $id, bool $hard = false): array {
    $action = new DeleteSessions();

    if ($hard) {
        $action->setHardDelete();
    }

    $result = $action->performAction(Session::find()->id($id)->status(null)->trashed(null));

    return [$result, (string)$action->getMessage()];
};

$transaction = $app->db->beginTransaction();

try {
    $app->getUser()->setIdentity(User::find()->admin()->one());

    // Refused while it has purchased tickets, saying how many, whether they're active, disabled or cancelled.
    [$event, $sold, $unsold] = $build();
    $active = $buy($sold);
    $disabled = $buy($sold);
    $disabled->enabled = false;
    $save($disabled);
    $cancelled = $buy($sold);
    Events::$plugin->getPurchasedTickets()->cancelPurchasedTicket($load($cancelled->id));
    $ids = [$active->sessionId, $active->ticketId];

    $element = $session($sold->id);
    $check(!$app->getElements()->deleteElement($element), 'Trashing a session with purchased tickets is refused.');
    $check(str_contains(implode(' ', $element->getFirstErrors()), '3 purchased tickets'), 'The session says how many purchased tickets it has: ' . json_encode($element->getErrors()));
    $check(!$app->getElements()->deleteElement($session($sold->id), true), 'Permanently deleting a session with purchased tickets is refused.');

    [$result, $message] = $action($sold->id);
    $check(!$result && str_contains($message, '3 purchased tickets'), "The Delete action is refused with a count: $message");
    [$result, $message] = $action($sold->id, true);
    $check(!$result && str_contains($message, '3 purchased tickets'), "The Delete permanently action is refused with a count: $message");

    // The edit page and slideouts delete through Craft's deletion manager, which only shows Craft's own failure message.
    // A blocker says how many before anything is deleted.
    $blockers = static fn(array $sessions, bool $hard = false): array => array_values(array_filter(Session::deletionBlockers(new ElementCollection($sessions), $hard), static fn($blocker) => $blocker->isActive()));
    foreach ([false, true] as $hard) {
        $found = $blockers([$session($sold->id)], $hard);
        $check(count($found) === 1 && str_contains($found[0]->getSummary(), '3 purchased tickets') && !$found[0]->getActions(), 'Deleting the session from its edit page is blocked with a count: ' . json_encode(array_map(static fn($blocker) => $blocker->getSummary(), $found)));
    }
    $found = $blockers([$session($sold->id), $session($unsold->id)]);
    $check(count($found) === 1 && str_contains($found[0]->getSummary(), '3 purchased tickets'), 'Deleting both sessions is blocked by the one with purchased tickets.');
    $check(!$blockers([$session($unsold->id)]), 'Nothing blocks deleting a session without purchased tickets.');

    $check($session($sold->id) !== null && [$load($active->id)->sessionId, $load($active->id)->ticketId] === $ids, 'The session and the purchased ticket’s session and ticket are kept.');
    $check(Ticket::find()->id($active->ticketId)->status(null)->one()?->getSession()?->id === $sold->id, 'The ticket still has its session.');

    // Trashed purchased tickets don't count.
    foreach ([$active, $disabled] as $purchasedTicket) {
        $app->getElements()->deleteElement($load($purchasedTicket->id));
    }

    $element = $session($sold->id);
    $check(!$app->getElements()->deleteElement($element) && str_contains(implode(' ', $element->getFirstErrors()), '1 purchased ticket.'), 'Only purchased tickets outside the trash count: ' . json_encode($element->getErrors()));

    // A session without purchased tickets is deleted as before.
    [$result, $message] = $action($unsold->id);
    $check($result && $session($unsold->id) === null && $session($unsold->id, true) !== null, "A session without purchased tickets can be deleted: $message");

    // Deleting the event takes the session with it, and restoring the event brings it back.
    $check($app->getElements()->deleteElement(Event::find()->id($event->id)->status(null)->one()), 'An event whose session has purchased tickets can be trashed.');
    $check($session($sold->id) === null && $session($sold->id, true) !== null, 'The session is trashed with its event.');
    $check($app->getElements()->restoreElement(Event::find()->id($event->id)->status(null)->trashed()->one()), 'The event can be restored.');
    $check($session($sold->id) !== null && $session($unsold->id) === null, 'Restoring the event restores the session trashed with it, but not the one trashed on its own.');

    // Permanently deleting the event still deletes the session.
    $check($app->getElements()->deleteElement(Event::find()->id($event->id)->status(null)->one(), true), 'An event whose session has purchased tickets can be permanently deleted.');
    $check(!Session::find()->id($sold->id)->status(null)->trashed(null)->exists(), 'The session is permanently deleted with its event.');

    // Reverting to a revision keeps a session added since if it has purchased tickets, and removes one that hasn't.
    [$event] = $build();
    $revisionId = $app->getRevisions()->createRevision(Event::find()->id($event->id)->status(null)->one(), User::find()->admin()->one()->id);
    $event = Event::find()->id($event->id)->status(null)->one();
    $addedSold = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+92 days 10:00'), 'endDate' => new DateTime('+92 days 12:00')]);
    $save($addedSold);
    $addedUnsold = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+93 days 10:00'), 'endDate' => new DateTime('+93 days 12:00')]);
    $save($addedUnsold);
    Event::find()->id($event->id)->status(null)->one()->updateTickets();
    $buy($addedSold);
    $app->getRevisions()->revertToRevision(Event::find()->id($revisionId)->status(null)->revisions()->one(), User::find()->admin()->one()->id);
    $check($session($addedSold->id) !== null && $session($addedUnsold->id) === null, 'Reverting keeps a session added since with purchased tickets, and removes one without.');
    $check(in_array($addedSold->id, Event::find()->id($event->id)->status(null)->one()->getAllSessions()->map(fn(Session $session) => $session->id)->all()), 'The kept session is still one of the event’s sessions.');

    // A purchased ticket can't be restored onto a session in the trash, as garbage collection would strip it.
    [$event, $sold] = $build();
    $purchasedTicket = $buy($sold);
    $check($app->getElements()->deleteElement($load($purchasedTicket->id)) && $app->getElements()->restoreElement(PurchasedTicket::find()->id($purchasedTicket->id)->status(null)->trashed()->one()), 'A trashed purchased ticket is restored while its session is live.');
    $check($app->getElements()->deleteElement($load($purchasedTicket->id)) && $app->getElements()->deleteElement($session($sold->id)), 'Once its purchased ticket is trashed, the session can be deleted.');
    $check(!$app->getElements()->restoreElement(PurchasedTicket::find()->id($purchasedTicket->id)->status(null)->trashed()->one()), 'Restoring the purchased ticket is refused while its session is in the trash.');
    $check(PurchasedTicket::find()->id($purchasedTicket->id)->status(null)->trashed()->exists(), 'The purchased ticket stays in the trash.');
    $check($app->getElements()->restoreElement($session($sold->id, true)) && $app->getElements()->restoreElement(PurchasedTicket::find()->id($purchasedTicket->id)->status(null)->trashed()->one()), 'Once the session is restored, so can the purchased ticket be.');

    // A cancelled purchased ticket can come back onto a trashed session, but Restore tickets can't make it active.
    [$event, $sold] = $build();
    $purchasedTicket = $buy($sold);
    $check($service->cancelPurchasedTicket($load($purchasedTicket->id)), 'A purchased ticket is cancelled.');
    $check($app->getElements()->deleteElement($load($purchasedTicket->id)) && $app->getElements()->deleteElement($session($sold->id)), 'Its session is deleted once the cancelled purchased ticket is trashed.');
    $check($app->getElements()->restoreElement(PurchasedTicket::find()->id($purchasedTicket->id)->status(null)->trashed()->one()), 'A cancelled purchased ticket can be restored while its session is in the trash.');
    $check(!$service->canRestorePurchasedTicket($load($purchasedTicket->id)) && !$service->restorePurchasedTicket($load($purchasedTicket->id)) && $load($purchasedTicket->id)->getIsCancelled(), 'Restore tickets is refused while its session is in the trash.');

    // Purchased tickets whose event isn't on the current site are found on the event's own site. Removing the event's
    // and session's rows for this site stands for an event type that's only on another site.
    $otherSite = array_values(array_filter($app->getSites()->getAllSites(), static fn($site) => $site->id !== $siteId))[0] ?? null;
    $check($otherSite !== null && isset($type->getSiteSettings()[$otherSite->id]), 'The event type is on another site too.');
    [$event, $sold] = $build();
    $purchasedTicket = $buy($sold);
    $app->getElements()->deleteElement($load($purchasedTicket->id));
    Db::delete(Table::ELEMENTS_SITES, ['elementId' => [$event->id, $sold->id], 'siteId' => $siteId]);
    $check(!Session::find()->id($sold->id)->status(null)->exists() && Session::find()->id($sold->id)->site('*')->status(null)->exists(), 'The session is only on the other site.');
    $check($app->getElements()->restoreElement(PurchasedTicket::find()->id($purchasedTicket->id)->status(null)->trashed()->one()), 'A purchased ticket is restored while the current site is one its event doesn’t use.');
    $check($service->cancelPurchasedTicket($load($purchasedTicket->id)) && $service->canRestorePurchasedTicket($load($purchasedTicket->id)), 'Restore tickets is allowed while the current site is one its event doesn’t use.');

    // Upgrades (F-050) restore trashed purchased tickets they've cancelled, even when the whole event is in the trash.
    $migrated = static function(PurchasedTicket $purchasedTicket) use ($app, $load): void {
        $app->getElements()->deleteElement($load($purchasedTicket->id));
        $dateDeleted = (new Query())->select(['dateDeleted'])->from(Table::ELEMENTS)->where(['id' => $purchasedTicket->id])->scalar();
        Db::update('{{%events_purchased_tickets}}', ['reservationStatus' => PurchasedTicket::RESERVATION_STATUS_CANCELLED, 'cancelledAt' => $dateDeleted, 'cancelledReason' => 'Migrated from trashed purchased ticket.'], ['id' => $purchasedTicket->id]);
    };
    [$event, $sold] = $build();
    $repaired = $buy($sold);
    $upgraded = $buy($sold);
    $check($app->getElements()->deleteElement(Event::find()->id($event->id)->status(null)->one()) && !$session($sold->id), 'The event and its session are in the trash.');
    $migrated($repaired);
    $check((new m261209_000000_restore_migrated_purchased_tickets())->safeUp() && !$load($repaired->id)->trashed && $load($repaired->id)->getIsCancelled(), 'The F-050 repair migration restores a migrated purchased ticket whose event is in the trash.');
    $app->getElements()->deleteElement($load($upgraded->id));
    $reservationStatus = new ReflectionMethod(m260708_000000_purchased_ticket_reservation_status::class, '_migrateTrashedPurchasedTickets');
    $reservationStatus->invoke(new m260708_000000_purchased_ticket_reservation_status());
    $check(!$load($upgraded->id)->trashed && $load($upgraded->id)->getIsCancelled(), 'The reservation status migration cancels and restores a trashed purchased ticket whose event is in the trash.');

    // Permanently deleting a trashed event works too.
    [$event, $sold] = $build();
    $buy($sold);
    $check($app->getElements()->deleteElement(Event::find()->id($event->id)->status(null)->one()), 'Another event is trashed.');
    $check($app->getElements()->deleteElement(Event::find()->id($event->id)->status(null)->trashed()->one(), true), 'A trashed event whose session has purchased tickets can be permanently deleted.');
    $check(!Session::find()->id($sold->id)->status(null)->trashed(null)->exists(), 'The trashed event’s session is permanently deleted with it.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks session delete checks on PHP " . PHP_VERSION . ".\n";
