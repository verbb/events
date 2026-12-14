<?php

use craft\db\Query;
use craft\elements\User;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// Applying an event draft that was started before the last ticket update must not write the draft's older ticket
// cache key back, which made the event report pending ticket updates while its tickets were in sync.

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
$stored = static fn(int $id): ?string => (new Query())->select(['ticketsCache'])->from('{{%events_events}}')->where(['id' => $id])->scalar() ?: null;
$load = static fn(int $id): Event => Event::find()->id($id)->status(null)->one();
$addSession = static function(Event $event, string $day) use ($siteId, $save): void {
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime("$day 10:00"), 'endDate' => new DateTime("$day 12:00")]));
};

$transaction = $app->db->beginTransaction();

try {
    $admin = User::find()->admin()->one();
    $app->getUser()->setIdentity($admin);

    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Draft ticket cache']);
    $save($event);
    $addSession($event, '+60 days');
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Standard', 'price' => 10, 'capacity' => 5]));
    $load($event->id)->updateTickets();
    $check(!$load($event->id)->hasPendingTicketChanges(), 'Tickets start in sync.');

    // User 1 opens the event and edits its title (provisional draft).
    $draft = $app->getDrafts()->createDraft($load($event->id), $admin->id, null, null, [], true);
    $draft->title = 'Draft ticket cache (edited)';
    $save($draft);

    // User 2 adds a session, saves the event (as the CP and MCP do) and applies ticket updates. Craft compares
    // dates to the second to tell whether a draft is behind its canonical event.
    sleep(1);
    $addSession($load($event->id), '+61 days');
    $save($load($event->id));
    $check($load($event->id)->hasPendingTicketChanges(), 'A new session makes ticket updates pending.');
    $load($event->id)->updateTickets();
    $key = $load($event->id)->getTicketCacheKey();
    $check($stored($event->id) === $key && (int)Ticket::find()->eventId($event->id)->status(null)->count() === 2, 'Ticket updates bring the tickets in sync: ' . json_encode(['stored' => $stored($event->id), 'key' => $key, 'tickets' => Ticket::find()->eventId($event->id)->status(null)->count()]));

    // User 1 saves: the draft is applied.
    $draft = Event::find()->id($draft->id)->drafts(true)->provisionalDrafts(true)->status(null)->one();
    $check($draft->ticketsCache !== $key, 'The draft holds the older ticket cache key.');
    $applied = $app->getDrafts()->applyDraft($draft);
    $canonical = $load($event->id);
    $check($canonical->title === 'Draft ticket cache (edited)', 'The draft is applied.');
    $check($stored($event->id) === $key, 'Applying the draft keeps the current ticket cache key: ' . json_encode(['stored' => $stored($event->id), 'key' => $key]));
    $check(!$canonical->hasPendingTicketChanges(), 'The event doesn’t report pending ticket updates after the draft is applied: ' . json_encode(['stored' => $canonical->ticketsCache, 'key' => $canonical->getTicketCacheKey(), 'before' => $key, 'sessions' => Session::find()->eventId($event->id)->status(null)->ids(), 'types' => TicketType::find()->eventId($event->id)->status(null)->ids()]));
    $check(!$applied->hasPendingTicketChanges(), 'The applied event object reports the stored key too.');

    // A stale event object saved directly behaves the same.
    $stale = $load($event->id);
    $addSession($load($event->id), '+62 days');
    $save($load($event->id));
    $load($event->id)->updateTickets();
    $key = $load($event->id)->getTicketCacheKey();
    $stale->title = 'Draft ticket cache (stale save)';
    $save($stale);
    $check($stored($event->id) === $key && !$load($event->id)->hasPendingTicketChanges(), 'Saving an event loaded before a ticket update keeps the current key.');

    // Real pending changes are still reported after a save.
    $addSession($load($event->id), '+63 days');
    $event = $load($event->id);
    $event->title = 'Draft ticket cache (pending)';
    $save($event);
    $check($load($event->id)->hasPendingTicketChanges() && $event->hasPendingTicketChanges(), 'A session added without ticket updates is still reported as pending after a save.');
    $load($event->id)->updateTickets();
    $check(!$load($event->id)->hasPendingTicketChanges(), 'Applying ticket updates clears it.');

    // A new event keeps the key it was given.
    $copy = $app->getElements()->duplicateElement($load($event->id));
    $check($stored($copy->id) === $copy->ticketsCache, 'A duplicated event stores its key as before.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks event draft ticket cache checks on PHP " . PHP_VERSION . ".\n";
