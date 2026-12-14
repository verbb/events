<?php

use craft\db\Query;
use craft\db\Table;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// Permanently deleting a session or ticket type cascades its tickets' `events_tickets` rows away, but leaves their
// element and Commerce purchasable rows. `events/tickets/cleanup-orphaned` must find and soft-delete those as well as
// tickets whose event, session or ticket type is in the trash. Runs the real console action inside a rolled-back transaction.

$appPath = getenv('VERBB_TEST_APP');
$database = getenv('VERBB_TEST_DISPOSABLE_DATABASE');

if (!$appPath || !$database) {
    throw new RuntimeException('Set VERBB_TEST_APP and VERBB_TEST_DISPOSABLE_DATABASE to a disposable, populated Craft installation.');
}

require $appPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

$checks = 0;
$check = static function(bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'An explicitly named disposable database is required.');
$check($app->plugins->isPluginEnabled('commerce'), 'Tickets need Craft Commerce.');
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);

// Runs `events/tickets/cleanup-orphaned` with the given --dry-run value and returns its exit code.
$cleanup = static function(bool $dryRun) use ($app): int {
    echo '$ craft events/tickets/cleanup-orphaned --dry-run=' . (int)$dryRun . "\n";

    return (int)$app->runAction('events/tickets/cleanup-orphaned', ['dryRun' => $dryRun]);
};
$state = static fn(int $id) => [
    'element' => (new Query())->select(['dateDeleted'])->from(Table::ELEMENTS)->where(['id' => $id])->one() ?: null,
    'ticketRow' => (new Query())->from('{{%events_tickets}}')->where(['id' => $id])->exists(),
    'purchasable' => (new Query())->from('{{%commerce_purchasables}}')->where(['id' => $id])->exists(),
];
$fixture = static function(string $title) use ($save, $type, $siteId): array {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+30 days 10:00'), 'endDate' => new DateTime('+30 days 12:00')]);
    $save($session);
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 10, 'capacity' => 5]);
    $save($ticketType);
    $event->updateTickets();
    $ticketId = (int)(Ticket::find()->eventId($event->id)->status(null)->ids()[0] ?? 0);

    return [$event, $session, $ticketType, $ticketId];
};
$transaction = $app->db->beginTransaction();

try {
    // A session that's permanently deleted.
    [, $session, , $sessionTicketId] = $fixture('Cleanup: session deleted');
    $check($sessionTicketId > 0, 'The session fixture generates a ticket.');
    $check($app->elements->deleteElement($session, true), 'The session can be permanently deleted.');
    $check($state($sessionTicketId) === ['element' => ['dateDeleted' => null], 'ticketRow' => false, 'purchasable' => true], 'Permanently deleting a session leaves its ticket’s element and purchasable behind: ' . json_encode($state($sessionTicketId)));

    // A ticket type that's permanently deleted, as garbage collection does once it has been in the trash.
    [, , $ticketType, $typeTicketId] = $fixture('Cleanup: ticket type deleted');
    $check($app->elements->deleteElement($ticketType, true), 'The ticket type can be permanently deleted.');
    $check(!$state($typeTicketId)['ticketRow'] && $state($typeTicketId)['element'] === ['dateDeleted' => null], 'Permanently deleting a ticket type leaves its ticket’s element behind.');

    // A session in the trash, which the command already handled.
    [, $trashedSession, , $trashedTicketId] = $fixture('Cleanup: session trashed');
    $check($app->elements->deleteElement($trashedSession), 'The session can be trashed.');

    // A ticket that isn't orphaned.
    [, , , $liveTicketId] = $fixture('Cleanup: live');

    $controller = $app->createController('events/tickets/cleanup-orphaned')[0];
    $orphans = (new ReflectionMethod($controller, '_orphanedTicketIds'))->invoke($controller);
    $orphans = array_map('intval', $orphans);
    $check(in_array($sessionTicketId, $orphans, true), 'The command finds a ticket whose session was permanently deleted.');
    $check(in_array($typeTicketId, $orphans, true), 'The command finds a ticket whose ticket type was permanently deleted.');
    $check(in_array($trashedTicketId, $orphans, true), 'The command finds a ticket whose session is in the trash.');
    $check(!in_array($liveTicketId, $orphans, true), 'The command leaves a live ticket alone.');
    $check(count($orphans) === count(array_unique($orphans)), 'Each orphaned ticket is listed once.');

    $check($cleanup(true) === 0, 'The dry run succeeds.');
    $check($state($sessionTicketId)['element'] === ['dateDeleted' => null], 'The dry run doesn’t delete anything.');

    $check($cleanup(false) === 0, 'The cleanup succeeds.');

    foreach ([$sessionTicketId, $typeTicketId] as $id) {
        $after = $state($id);
        $check($after['element'] !== null && $after['element']['dateDeleted'] !== null, "Ticket {$id} is soft-deleted: " . json_encode($after));
        $check($after['purchasable'] === $state($trashedTicketId)['purchasable'], "Ticket {$id}’s Commerce purchasable is handled as for any other deleted ticket.");
    }

    $check($state($trashedTicketId)['element']['dateDeleted'] !== null, 'A ticket whose session is in the trash is still soft-deleted.');
    $check($state($liveTicketId) === ['element' => ['dateDeleted' => null], 'ticketRow' => true, 'purchasable' => true], 'A live ticket is untouched.');
    $remaining = array_map('intval', (new ReflectionMethod($controller, '_orphanedTicketIds'))->invoke($controller));
    $check(array_intersect([$sessionTicketId, $typeTicketId, $trashedTicketId], $remaining) === [], 'Deleted tickets aren’t found again.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks orphaned ticket cleanup checks on PHP " . PHP_VERSION . ".\n";
