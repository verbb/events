<?php

use craft\db\Query;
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
$app->user->setIdentity(null);
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$storedEnabled = static fn(int $id): bool => (bool)(new Query())->select('enabled')->from('{{%elements}}')->where(['id' => $id])->scalar();
// What `craft resave/events-tickets --element-id=<id>` does.
$resave = static function(int $id) use ($app): void {
    $app->elements->resaveElements(Ticket::find()->id($id)->siteId('*')->unique()->status(null)->drafts(null)->provisionalDrafts(null), true, true);
};
$fixture = static function(string $label) use ($type, $siteId, $save): array {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => "Resave trashed $label", 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+3 months'), 'endDate' => new DateTime('+3 months +2 hours')]);
    $save($session);
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'General', 'price' => 10, 'capacity' => 5]);
    $save($ticketType);
    $event->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->siteId($siteId)->one();

    return [$event, $session, $ticketType, (int)$ticket->id];
};
$transaction = $app->db->beginTransaction();

try {
    foreach (['session', 'ticket type'] as $trashed) {
        [$event, $session, $ticketType, $ticketId] = $fixture($trashed);
        $owner = $trashed === 'session' ? $session : $ticketType;
        $check($storedEnabled($ticketId) && Ticket::find()->id($ticketId)->siteId($siteId)->one()?->getIsAvailable(), "The $trashed fixture ticket starts on sale.");

        $check($app->elements->deleteElement($owner), "Trash the $trashed.");
        $loaded = Ticket::find()->id($ticketId)->siteId($siteId)->status(null)->one();
        $check($loaded !== null && $loaded->enabled === false, "With its $trashed trashed, the ticket loads disabled (the runtime guard).");
        $check($storedEnabled($ticketId), "Trashing the $trashed leaves the stored ticket enabled.");

        $resave($ticketId);
        $check($storedEnabled($ticketId), "Resaving the ticket while its $trashed is trashed must not store enabled=0.");

        $check($app->elements->restoreElement($owner::find()->id($owner->id)->siteId($siteId)->status(null)->trashed()->one()), "Restore the $trashed.");
        $restored = Ticket::find()->id($ticketId)->siteId($siteId)->one();
        $check($restored !== null && $restored->getStatus() === Ticket::STATUS_ENABLED && $restored->getIsAvailable(), "After the $trashed is restored, the ticket is enabled and on sale again.");
    }

    // A normal disable is still stored.
    [$event, $session, $ticketType, $ticketId] = $fixture('control');
    $ticket = Ticket::find()->id($ticketId)->siteId($siteId)->one();
    $ticket->enabled = false;
    $save($ticket);
    $check(!$storedEnabled($ticketId), 'Disabling a ticket whose session and ticket type load is still saved.');
    $ticket = Ticket::find()->id($ticketId)->siteId($siteId)->status(null)->one();
    $ticket->enabled = true;
    $save($ticket);
    $check($storedEnabled($ticketId), 'Re-enabling it is saved too.');

    // A ticket that was stored disabled stays disabled through a resave while its session is trashed.
    \craft\helpers\Db::update('{{%elements}}', ['enabled' => false], ['id' => $ticketId]);
    $check($app->elements->deleteElement($session), 'Trash the control session.');
    $resave($ticketId);
    $check(!$storedEnabled($ticketId), 'A stored disabled ticket stays disabled.');
} finally {
    $transaction->rollBack();
}

echo "Ticket resave with trashed owner regression checks passed: $checks\n";
