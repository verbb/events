<?php

use craft\db\Table;
use craft\elements\User;
use craft\helpers\Db;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\fieldlayoutelements\SessionsField;
use verbb\events\fieldlayoutelements\TicketTypesField;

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
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$admin = User::find()->admin()->status(null)->one();
$check($admin !== null, 'An admin user is required.');
$app->user->setIdentity($admin);

$canonical = static fn(int $id): Event => Event::find()->id($id)->siteId($siteId)->status(null)->one();
$liveIds = static fn(string $class, int $eventId): array => array_map('intval', $class::find()->eventId($eventId)->siteId($siteId)->status(null)->orderBy(['elements.id' => SORT_ASC])->ids());
$trashedIds = static fn(string $class, int $eventId): array => array_map('intval', $class::find()->eventId($eventId)->siteId($siteId)->status(null)->trashed()->ids());
$transaction = $app->db->beginTransaction();

try {
    // An event with three sessions and two ticket types, on sale, with two tickets sold. The last session and ticket type
    // are deleted after the revision.
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Revert v1', 'postDate' => new DateTime('-1 day')]);
    $save($event);

    foreach (['2027-06-01', '2027-06-02', '2027-06-04'] as $day) {
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'capacity' => 50, 'startDate' => new DateTime("$day 10:00"), 'endDate' => new DateTime("$day 12:00")]));
    }

    foreach (['General Admission', 'Balcony'] as $title) {
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => $title, 'price' => 10, 'capacity' => 10]));
    }

    $event = $canonical($event->id);
    $event->updateTickets();
    $sessionIds = $liveIds(Session::class, $event->id);
    $typeIds = $liveIds(TicketType::class, $event->id);
    $sell = static function(int $sessionId, int $typeId) use ($event, $siteId, $save): array {
        $ticket = Ticket::find()->eventId($event->id)->sessionId($sessionId)->typeId($typeId)->siteId($siteId)->status(null)->one();
        $purchase = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $ticket->sessionId, 'ticketTypeId' => $ticket->typeId, 'ticketId' => $ticket->id, 'checkedIn' => false]);
        $save($purchase);

        return [$ticket, $purchase];
    };
    $check(count($sessionIds) === 3 && count($typeIds) === 2, 'The event has three sessions and two ticket types.');
    [$ticket, $purchase] = $sell($sessionIds[0], $typeIds[0]);
    [$deletedTicket, $deletedPurchase] = $sell($sessionIds[2], $typeIds[1]);

    // Revision 1 holds this state.
    $revisionId = $app->revisions->createRevision($canonical($event->id), $admin->id, 'Before changes');
    $revision = Event::find()->revisionId(null)->id($revisionId)->siteId($siteId)->status(null)->revisions()->one();
    $check($revision !== null && $revision->getIsRevision(), 'The revision exists.');
    $check(count($revision->getAllSessions()) === 3 && count($revision->getAllTicketTypes()) === 2, 'The revision’s own sessions and ticket types load: ' . json_encode([count($revision->getAllSessions()), count($revision->getAllTicketTypes())]));
    $check(!array_filter($revision->getAllSessions()->all(), static fn(Session $session) => !$session->getIsRevision()), 'The revision lists revision sessions, not the live ones.');

    // Nothing can be added to a revision from its panels, as it would never reach the event. Craft only gives a panel's
    // index what its “New” button needs when it can create elements.
    $view = $app->getView();
    $canCreate = static function($field, Event $owner) use ($view): bool {
        $view->startJsBuffer();
        $field->formHtml($owner);

        return str_contains((string)$view->clearJsBuffer(), '"canCreate":true');
    };

    foreach (['Sessions' => new SessionsField(), 'Ticket Types' => new TicketTypesField()] as $name => $field) {
        $check($canCreate($field, $canonical($event->id)), "The $name panel can add to the live event.");
        $check(!$canCreate($field, $revision), "The $name panel can’t add to a revision.");
    }

    // Then the content changes: title, ticket type capacity, a session's capacity, a new session, and a deleted session and ticket type.
    $event = $canonical($event->id);
    $event->title = 'Revert v2';
    $save($event);
    $ticketType = TicketType::find()->id($typeIds[0])->siteId($siteId)->status(null)->one();
    $ticketType->capacity = 20;
    $save($ticketType);
    $session = Session::find()->id($sessionIds[0])->siteId($siteId)->status(null)->one();
    $session->capacity = 80;
    $save($session);
    $added = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('2027-06-03 10:00'), 'endDate' => new DateTime('2027-06-03 12:00')]);
    $save($added);
    // A session with purchased tickets can't be deleted, and a purchased ticket can't be restored onto a trashed session.
    // Sites can still hold a sold session in the trash from before that, so make one: trash its purchased ticket, delete
    // the session, then bring the purchased ticket back as a restore did then.
    $check($app->elements->deleteElement(PurchasedTicket::find()->id($deletedPurchase->id)->status(null)->one()), 'The sold session’s purchased ticket is trashed.');
    $check($app->elements->deleteElement(Session::find()->id($sessionIds[2])->siteId($siteId)->status(null)->one()), 'The session is deleted once it has no purchased tickets.');
    Db::update(Table::ELEMENTS, ['dateDeleted' => null], ['id' => $deletedPurchase->id]);
    $check(PurchasedTicket::find()->id($deletedPurchase->id)->status(null)->exists(), 'The purchased ticket is back, on a trashed session.');
    $app->elements->deleteElement(TicketType::find()->id($typeIds[1])->siteId($siteId)->status(null)->one());
    $check($liveIds(Session::class, $event->id) === [$sessionIds[0], $sessionIds[1], (int)$added->id] && $liveIds(TicketType::class, $event->id) === [$typeIds[0]], 'Before the revert, the live event has the new session and not the deleted session and ticket type.');

    // Revert to revision 1.
    $revision = Event::find()->id($revisionId)->siteId($siteId)->status(null)->revisions()->one();
    $app->revisions->revertToRevision($revision, $admin->id);
    $event = $canonical($event->id);
    $check($event->title === 'Revert v1', 'The event title is reverted.');
    $check($liveIds(Session::class, $event->id) === $sessionIds, 'The revision’s sessions are live with their IDs, including the one deleted since: ' . json_encode([$liveIds(Session::class, $event->id), $sessionIds]));
    $check($liveIds(TicketType::class, $event->id) === $typeIds, 'The revision’s ticket types are live with their IDs, including the one deleted since: ' . json_encode([$liveIds(TicketType::class, $event->id), $typeIds]));
    $check(array_values(array_intersect($trashedIds(Session::class, $event->id), $sessionIds)) === [] && $trashedIds(TicketType::class, $event->id) === [], 'No session or ticket type from the revision is trashed.');
    $check($trashedIds(Session::class, $event->id) === [(int)$added->id], 'A session added after the revision is removed, as with Craft’s nested entries.');
    $check((int)TicketType::find()->id($typeIds[0])->siteId($siteId)->status(null)->one()->capacity === 10, 'The ticket type takes the revision’s capacity.');
    $check((int)Session::find()->id($sessionIds[0])->siteId($siteId)->status(null)->one()->capacity === 50, 'The session takes the revision’s capacity.');

    // Sold tickets keep their session and ticket type, and the tickets stay on sale, including those of the deleted session.
    foreach ([[$ticket, $purchase], [$deletedTicket, $deletedPurchase]] as [$soldTicket, $sold]) {
        $sold = PurchasedTicket::find()->id($sold->id)->status(null)->one();
        $check($sold->getSession()?->id === $soldTicket->sessionId && $sold->getTicketType()?->id === $soldTicket->typeId, 'A purchased ticket keeps its session and ticket type.');
        $check(Ticket::find()->id($soldTicket->id)->siteId($siteId)->status(null)->one()?->enabled, 'A sold ticket stays enabled.');
    }

    // The live event's own queries still exclude revisions.
    $check(!array_filter($event->getAllSessions()->all(), static fn(Session $session) => $session->getIsRevision()) && count($event->getAllSessions()) === 3, 'The live event lists only its live sessions.');
} finally {
    $transaction->rollBack();
}

echo "Passed $checks event revision revert checks on PHP " . PHP_VERSION . ".\n";
