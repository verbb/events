<?php

use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\queue\jobs\PropagateElements;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use yii\queue\sync\Queue as SyncQueue;

// A Session Title Format that can't be rendered must not stop sessions, or events with sessions, from being saved. It can
// read through a value a new session doesn't have yet, or name a field that's been removed. The session gets the title
// the default format gives it instead, or keeps the title it has when its dates haven't changed.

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

// The checks count logged messages, so keep them in memory
Craft::getLogger()->flushInterval = PHP_INT_MAX;

$checks = 0;
$check = static function(bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'An explicitly named disposable database is required.');
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$admin = User::find()->admin()->status(null)->one();
$check($type !== null && $admin !== null, 'An event type and an admin user are required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$app->getUser()->setIdentity($admin);
$try = static function(callable $save): ?string {
    try {
        return $save() ? null : 'Not saved';
    } catch (Throwable $e) {
        return get_class($e) . ': ' . substr($e->getMessage(), 0, 160);
    }
};
$save = static fn($element): ?string => $try(static fn() => $app->elements->saveElement($element));
$session = static fn(Event $event, array $attributes = []): Session => new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, ...$attributes]);
$dates = static fn(int $days): array => ['startDate' => new DateTime("+$days days 10:00"), 'endDate' => new DateTime("+$days days 12:00")];
$storedTitle = static fn(Session $session, ?int $onSite = null): string => (string)(new Query())->select(['title'])->from(Table::ELEMENTS_SITES)->where(['elementId' => $session->id, 'siteId' => $onSite ?? $siteId])->scalar();
$logged = static fn(): array => array_column(array_filter(Craft::getLogger()->messages, static fn(array $message) => is_string($message[0]) && str_contains($message[0], 'render the Session Title Format')), 0);
$transaction = $app->db->beginTransaction();

try {
    // The type instance is the one the service caches, so the format applies to sessions saved below
    $check(Events::$plugin->getEventTypes()->getEventTypeById($type->id) === $type, 'The event type instance is shared.');
    $event = new Event(['title' => 'Title format fixture', 'typeId' => $type->id, 'siteId' => $siteId, 'postDate' => new DateTime('-1 day')]);
    $check($save($event) === null, 'The event saves.');

    // What the default format gives sessions with the same dates
    $type->sessionTitleFormat = '{dateSummary}';
    $default = [];

    foreach ([1, 2] as $days) {
        $reference = $session($event, $dates($days));
        $check($save($reference) === null && $reference->title !== '', 'A session saves with the default format.');
        $default[$days] = $reference->title;
    }

    // "New session" saves an empty draft first, so its dates and fields have no values yet
    $type->sessionTitleFormat = "{startDate.format('j M Y')}";
    $new = $session($event);
    $error = $try(static fn() => $app->drafts->saveElementAsDraft($new, $admin->id, markAsSaved: false));
    $check($error === null, "A new session with no dates saves when the format needs one: $error");
    $check($storedTitle($new) === '' && $logged() === [], 'It has no title yet, and nothing is logged.');

    // Once it has dates, it gets the title from the format
    Craft::configure($new, $dates(1));
    $check($save($new) === null && $storedTitle($new) === $new->startDate->format('j M Y'), 'The session gets its title from the format once it has dates: ' . $storedTitle($new));

    // A field that's been removed from the session fields, for a new session, an existing one, and one in an unpublished event
    $type->sessionTitleFormat = '{removedField} {dateSummary}';
    $added = $session($event, $dates(1));
    $error = $save($added);
    $check($error === null, "A session saves when the format names a removed field: $error");
    $check($storedTitle($added) === $default[1] && $added->title === $default[1], 'It gets the default title: ' . $storedTitle($added));
    $check(count($logged()) === 1 && str_contains($logged()[0], $type->name) && str_contains($logged()[0], '{removedField}'), 'The problem is logged with the event type and its format: ' . json_encode($logged()));

    $existing = Session::find()->id($added->id)->siteId($siteId)->one();
    Craft::configure($existing, $dates(2));
    $check($save($existing) === null && $storedTitle($existing) === $default[2], 'An existing session keeps up with its dates: ' . $storedTitle($existing));
    $check(count($logged()) === 1, 'The same format is only logged once.');

    $type->sessionTitleFormat = '{dateSummary}';
    $unpublished = new Event(['title' => 'Unpublished fixture', 'typeId' => $type->id, 'siteId' => $siteId]);
    $check($app->drafts->saveElementAsDraft($unpublished, $admin->id), 'The unpublished event saves.');
    $check($save($session($unpublished, $dates(1))) === null, 'Its session saves.');
    $type->sessionTitleFormat = '{removedField} {dateSummary}';
    $unpublished = Event::find()->id($unpublished->id)->siteId($siteId)->drafts()->status(null)->one();
    $error = $try(static fn() => (bool)$app->drafts->applyDraft($unpublished));
    $check($error === null, "An event with sessions can be published: $error");

    // A session whose dates haven't changed keeps the title it has on each site, and so does its ticket. Craft resaves
    // sessions directly, or with their event, such as after an event type changes. Adding a site propagates every event,
    // and publishing an event's draft can save all of its sessions, neither of which is a resave.
    $otherSiteId = (int)(array_keys($type->getSiteSettings())[1] ?? 0);
    $type->sessionTitleFormat = 'Town Hall {dateSummary}';
    $type->ticketTitleFormat = '{type.title} - {session.title}';
    $kept = $session($event, $dates(1));
    $check($save($kept) === null && $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 25, 'capacity' => 20])) === null, 'The session and its ticket type save.');
    Event::find()->id($event->id)->siteId($siteId)->one()->updateTickets();
    $ticketId = Ticket::find()->eventId($event->id)->sessionId($kept->id)->status(null)->one()->id;
    $ticketName = static fn(): string => (string)(new Query())->select(['description'])->from('{{%commerce_purchasables}}')->where(['id' => $ticketId])->scalar();
    $titles = static fn(): array => [$storedTitle($kept), $otherSiteId ? $storedTitle($kept, $otherSiteId) : '', $ticketName()];

    if ($otherSiteId) {
        $app->db->createCommand()->update(Table::ELEMENTS_SITES, ['title' => 'Rathaus'], ['elementId' => $kept->id, 'siteId' => $otherSiteId])->execute();
    }

    $before = $titles();
    $check($before[0] === "Town Hall $default[1]" && $before[2] === "Adult - Town Hall $default[1]", 'The session and its ticket have the title from the format: ' . json_encode($before));
    $type->sessionTitleFormat = '{removedField} {dateSummary}';
    $saves = [];
    $handler = static function($saveEvent) use (&$saves, $kept): void {
        if ($saveEvent->sender->id === $kept->id) {
            $saves[] = $saveEvent->sender->resaving;
        }
    };
    yii\base\Event::on(Session::class, Session::EVENT_AFTER_SAVE, $handler);

    $resave = static fn($query) => $app->elements->resaveElements($query->siteId('*')->unique()->status(null));
    $propagate = static fn() => (new PropagateElements(['elementType' => Event::class, 'criteria' => ['id' => $event->id, 'siteId' => $siteId, 'status' => null], 'siteId' => $otherSiteId ?: $siteId]))->execute(new SyncQueue());
    $publish = static function() use ($app, $admin, $event, $siteId, $save): void {
        $draft = $app->drafts->createDraft(Event::find()->id($event->id)->siteId($siteId)->one(), $admin->id, null, null, [], true);
        $draft->setAttributes(['allSessions' => '*'], false);
        $saved = $save($draft);

        // As Craft's control panel does
        $draft = Event::find()->id($draft->id)->siteId($siteId)->provisionalDrafts()->status(null)->one();
        $draft->applyingDraft = true;
        $saved ??= $save($draft);
        $draft->applyingDraft = false;

        if ($saved !== null) {
            throw new RuntimeException($saved);
        }

        $app->drafts->applyDraft($draft);
    };
    $routes = [
        'Resaving the session' => [true, static fn() => $resave(Session::find()->id($kept->id))],
        'Resaving its event' => [true, static fn() => $resave(Event::find()->id($event->id))],
        'Propagating its event' => [false, $propagate],
        'Publishing its event' => [false, $publish],
        'Changing its capacity' => [false, static function() use ($kept, $siteId, $save): void {
            $session = Session::find()->id($kept->id)->siteId($siteId)->status(null)->one();
            $session->capacity = 15;

            if ($error = $save($session)) {
                throw new RuntimeException($error);
            }
        }],
    ];

    foreach ($routes as $route => [$resaving, $run]) {
        $saves = [];
        $error = $try(static function() use ($run): bool {
            $run();
            return true;
        });
        $check($error === null && in_array($resaving, $saves, true), "$route saves the session when its title can't be rendered: $error " . json_encode($saves));
        $check($titles() === $before, "$route keeps its titles and its ticket's name: " . json_encode($titles()));
    }

    yii\base\Event::off(Session::class, Session::EVENT_AFTER_SAVE, $handler);

    if ($otherSiteId) {
        // A site the session is only now added to has no title to keep
        foreach (['resave' => static fn() => $app->elements->resaveElements(Session::find()->id($kept->id)->siteId($siteId)->status(null)), 'propagation' => $propagate] as $how => $run) {
            $app->db->createCommand()->delete(Table::ELEMENTS_SITES, ['elementId' => $how === 'propagation' ? [$kept->id, $event->id] : $kept->id, 'siteId' => $otherSiteId])->execute();
            $run();
            $added = $storedTitle($kept, $otherSiteId);
            $check($added !== '' && !str_contains($added, 'Town Hall') && $added !== 'Rathaus' && $storedTitle($kept) === $before[0] && $ticketName() === $before[2], "A site the session is added to by a $how gets the default title: " . json_encode($titles()));
        }
    }

    // An empty title, or the placeholder a save can leave behind, isn't one to keep
    foreach (['', "Session $kept->id"] as $stored) {
        $app->db->createCommand()->update(Table::ELEMENTS_SITES, ['title' => $stored], ['elementId' => $kept->id])->execute();
        $resave(Session::find()->id($kept->id));
        $check($storedTitle($kept) === $default[1] && $ticketName() === "Adult - $default[1]", "Resaving a session titled “{$stored}” gives it the default title: " . json_encode($titles()));
    }

    $app->db->createCommand()->update(Table::ELEMENTS_SITES, ['title' => $before[0]], ['elementId' => $kept->id, 'siteId' => $siteId])->execute();

    // Moving it does change it
    $kept = Session::find()->id($kept->id)->siteId($siteId)->status(null)->one();
    Craft::configure($kept, $dates(2));
    $check($save($kept) === null && $storedTitle($kept) === $default[2] && $ticketName() === "Adult - $default[2]", 'Moving the session gives it its new dates: ' . json_encode($titles()));

    // A format that can only be rendered on one site. Each site gets its own title, in its own language.
    if ($otherSiteId) {
        $type->sessionTitleFormat = '{dateSummary}';
        $reference = $session($event, $dates(3));
        $check($save($reference) === null && $storedTitle($reference, $otherSiteId) !== '', 'A session saves on both sites with the default format.');

        $type->sessionTitleFormat = "{{ object.siteId == $siteId ? 'Hall ' ~ object.dateSummary : object.removedField }}";
        $shared = $session($event, $dates(3));
        $error = $save($shared);
        $check($error === null, "A session saves when the format fails on its second site: $error");
        $check($storedTitle($shared) === 'Hall ' . $storedTitle($reference), 'The first site’s title follows the format: ' . $storedTitle($shared));
        $check($storedTitle($shared, $otherSiteId) === $storedTitle($reference, $otherSiteId), 'The second site gets the default title: ' . $storedTitle($shared, $otherSiteId));
    }

    // The time zones the render switches are put back
    $check($app->getFormatter()->timeZone === $app->getTimeZone(), 'The time zone is put back after a failed render.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks session title format error checks on PHP " . PHP_VERSION . ".\n";
