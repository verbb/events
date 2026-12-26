<?php

use craft\db\Query;
use craft\db\Table;
use craft\elements\actions\Restore;
use craft\elements\User;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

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
$app->projectConfig->writeYamlAutomatically = false;
// Run with CRAFT_DISABLED_PLUGINS=commerce to check deleting and restoring without Commerce.
$commerce = $app->plugins->isPluginEnabled('commerce');

// An event with three sessions and two ticket types, one of each trashed on its own before the event is deleted.
$fixture = static function(string $title) use ($type, $siteId, $save): array {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $sessions = [];
    $ticketTypes = [];

    foreach ([1, 2, 3] as $month) {
        $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime("+$month month"), 'endDate' => new DateTime("+$month month +2 hours")]);
        $save($session);
        $sessions[] = $session->id;
    }

    foreach (['Standard', 'VIP'] as $ticketTitle) {
        $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => $ticketTitle, 'price' => 25, 'capacity' => 20]);
        $save($ticketType);
        $ticketTypes[] = $ticketType->id;
    }

    return [Event::find()->id($event->id)->status(null)->one(), $sessions, $ticketTypes];
};
// IDs are sorted, since PostgreSQL returns unordered rows in no fixed order.
$sorted = static function(array $ids): array {
    $ids = array_map('intval', $ids);
    sort($ids);

    return $ids;
};
$liveIds = static fn(string $class, array $ids) => $sorted($class::find()->id($ids)->status(null)->ids());
$trashedIds = static fn(string $class, array $ids) => $sorted($class::find()->id($ids)->status(null)->trashed()->ids());
$flagged = static fn(string $table, array $ids) => $sorted((new Query())->select('id')->from($table)->where(['id' => $ids, 'deletedWithEvent' => true])->column());

// The Trashed status only offers the actions each element type lists.
foreach ([Event::class => 'events', Session::class => 'sessions', TicketType::class => 'ticket types'] as $class => $label) {
    $actions = array_map(static fn($action) => is_array($action) ? $action['type'] : (is_object($action) ? $action::class : $action), $class::actions('*'));
    $check(in_array(Restore::class, $actions, true), "Trashed $label can be restored from the control panel: " . json_encode($actions));
}

$transaction = $app->db->beginTransaction();

try {
    $restorers = [
        'the control panel’s Restore action' => static function(Event $event) use ($app): bool {
            $action = $app->elements->createAction(['type' => Restore::class, 'elementType' => Event::class]);

            return $action->performAction(Event::find()->id($event->id)->status(null)->trashed());
        },
        'Craft’s restore service' => static fn(Event $event) => $app->elements->restoreElement($event),
    ];

    foreach ($restorers as $label => $restore) {
        [$event, $sessions, $ticketTypes] = $fixture("Restore regression ($label)");

        // Tickets are Commerce purchasables, so they're only generated while Commerce is enabled.
        if ($commerce) {
            $event->updateTickets();
            $ticketsBefore = Ticket::find()->eventId($event->id)->status(null)->orderBy(['elements.id' => SORT_ASC])->ids();
            $check(count($ticketsBefore) === 6, "Three sessions and two ticket types generate six tickets ($label).");
        }

        [$separateSession, $keptSessions] = [$sessions[0], array_slice($sessions, 1)];
        [$separateTicketType, $keptTicketTypes] = [$ticketTypes[0], array_slice($ticketTypes, 1)];
        $check($app->elements->deleteElement(Session::find()->id($separateSession)->status(null)->one()), "A session can be trashed on its own ($label).");
        $check($app->elements->deleteElement(TicketType::find()->id($separateTicketType)->status(null)->one()), "A ticket type can be trashed on its own ($label).");

        $check($app->elements->deleteElement($event), "The event can be trashed ($label).");
        $check($liveIds(Session::class, $sessions) === [] && $liveIds(TicketType::class, $ticketTypes) === [], "Trashing the event trashes its sessions and ticket types ($label).");
        $check($flagged('{{%events_sessions}}', $sessions) === $keptSessions && $flagged('{{%events_ticket_types}}', $ticketTypes) === $keptTicketTypes, "Only the sessions and ticket types trashed with the event are marked as deleted with it ($label).");

        $event = Event::find()->id($event->id)->status(null)->trashed()->one();
        $check($event !== null && $restore($event), "The event can be restored ($label).");
        $check(Event::find()->id($event->id)->status(null)->exists(), "The event is live again ($label).");
        $check($liveIds(Session::class, $sessions) === $keptSessions, "Sessions trashed with the event are restored with it ($label).");
        $check($liveIds(TicketType::class, $ticketTypes) === $keptTicketTypes, "Ticket types trashed with the event are restored with it ($label).");
        $check($trashedIds(Session::class, $sessions) === [$separateSession], "A session trashed before the event stays trashed ($label).");
        $check($trashedIds(TicketType::class, $ticketTypes) === [$separateTicketType], "A ticket type trashed before the event stays trashed ($label).");
        $check($flagged('{{%events_sessions}}', $keptSessions) === [] && $flagged('{{%events_ticket_types}}', $keptTicketTypes) === [], "Restored sessions and ticket types are no longer marked as deleted with the event ($label).");
        $check((new Query())->from(Table::ELEMENTS)->where(['id' => [...$keptSessions, ...$keptTicketTypes], 'deletedWithOwner' => true])->count() == 0, "Craft’s own deleted-with-owner flag is cleared on restored children ($label).");

        // Tickets aren't trashed with the event, so the restored event keeps the same tickets.
        if ($commerce) {
            $check(Ticket::find()->eventId($event->id)->status(null)->orderBy(['elements.id' => SORT_ASC])->ids() === $ticketsBefore, "The restored event keeps its tickets ($label).");
        }

        $check(count(Event::find()->id($event->id)->status(null)->one()->getSessions(true)) === 2, "The restored event lists its restored sessions ($label).");
        $check(count(Event::find()->id($event->id)->status(null)->one()->getTicketTypes(true)) === 1, "The restored event lists its restored ticket types ($label).");
    }

    // Restoring a child trashed on its own still works, and clears a stale flag left by an older delete.
    [$event, $sessions, $ticketTypes] = $fixture('Restore regression (children)');
    $session = Session::find()->id($sessions[0])->status(null)->one();
    $app->elements->deleteElement($session);
    $app->db->createCommand()->update('{{%events_sessions}}', ['deletedWithEvent' => true], ['id' => $session->id])->execute();
    $check($app->elements->restoreElement(Session::find()->id($session->id)->status(null)->trashed()->one()), 'A session trashed on its own can be restored.');
    $check($liveIds(Session::class, $sessions) === $sessions && $flagged('{{%events_sessions}}', $sessions) === [], 'A restored session is no longer marked as deleted with its event.');

    $app->elements->deleteElement(TicketType::find()->id($ticketTypes[0])->status(null)->one());
    $action = $app->elements->createAction(['type' => Restore::class, 'elementType' => TicketType::class]);
    $check($action->performAction(TicketType::find()->id($ticketTypes[0])->status(null)->trashed()) && $liveIds(TicketType::class, $ticketTypes) === $ticketTypes, 'A ticket type trashed on its own can be restored.');

    // Hard-deleting the event still removes everything.
    $check($app->elements->deleteElement(Event::find()->id($event->id)->status(null)->one(), true), 'The event can be hard-deleted.');
    $check((new Query())->from(Table::ELEMENTS)->where(['id' => [...$sessions, ...$ticketTypes]])->count() == 0, 'Hard-deleting the event removes its sessions and ticket types.');
} finally {
    $transaction->rollBack();
}

echo json_encode(['checks' => $checks, 'commerce' => $commerce]), "\n";
