<?php

use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\Events;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// A draft shares the live event's sessions until they're edited in the draft, so its dates come from the sessions it lists,
// not only the ones it created. Applying a draft renders the live event's URI and Generated Fields from the draft's dates.
// The same goes for revisions, which share a session's revision until the session changes, and for reverting to one.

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
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$admin = User::find()->admin()->status(null)->one();
$check($admin !== null, 'An admin user is required.');
$app->projectConfig->writeYamlAutomatically = false;
$siteId = $app->sites->getPrimarySite()->id;
$app->sites->setCurrentSite($siteId);
$year = (int)date('Y') + 5;

// Any event by ID, whether it's live, a draft or a revision.
$find = static fn(int $id): ?Event => Event::find()->id($id)->drafts(null)->provisionalDrafts(null)->revisions(null)->siteId($siteId)->status(null)->one();
$dates = static function(int $id) use ($find): array {
    $event = $find($id);

    return [$event?->startDate?->format('m-d'), $event?->endDate?->format('m-d')];
};
$addSession = static function(Event $event, string $day, array $attributes = []) use ($save, $siteId, $year): Session {
    $session = new Session($attributes + ['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime("$year-$day 10:00"), 'endDate' => new DateTime("$year-$day 12:00")]);
    $save($session);

    return $session;
};
// Edits a shared session in a draft as the control panel does, with a copy the draft owns replacing the shared one.
$editSession = static function(Session $session, Event $draft, string $day) use ($app, $save, $year): Session {
    $copy = $app->elements->duplicateElement($session, ['canonicalId' => $session->id, 'primaryOwner' => $draft, 'owner' => $draft]);
    Db::delete(Table::ELEMENTS_OWNERS, ['elementId' => $session->id, 'ownerId' => $draft->id]);
    $copy->startDate = new DateTime("$year-$day 10:00");
    $copy->endDate = new DateTime("$year-$day 12:00");
    $save($copy);

    return $copy;
};
$stored = static fn(int $id): array => (new Query())->select(['uri', 'content'])->from(Table::ELEMENTS_SITES)->where(['elementId' => $id, 'siteId' => $siteId])->one();
$transaction = $app->db->beginTransaction();

try {
    $handle = 'draftDates' . random_int(1000, 9999);
    $type = new EventType(['name' => $handle, 'handle' => $handle]);
    $type->setSiteSettings([$siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => true, 'uriFormat' => "$handle/{startDate|date('Y/m')}/{slug}", 'template' => 'events/_event'])]);
    $hasGeneratedFields = method_exists(FieldLayout::class, 'setGeneratedFields');

    if ($hasGeneratedFields) {
        $type->getFieldLayout()->setGeneratedFields([['uid' => $generatedUid = StringHelper::UUID(), 'name' => 'First date', 'handle' => 'firstDate', 'template' => "{startDate|date('Y-m-d')}"]]);
    }

    $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The event type can be saved: ' . json_encode($type->getErrors()));
    $type = Events::$plugin->getEventTypes()->getEventTypeByHandle($handle);

    $newEvent = static function(string $title, array $days) use ($type, $siteId, $save, $addSession, $find): Event {
        $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-1 day')]);
        $save($event);

        foreach ($days as $day) {
            $addSession($event, $day);
        }

        // Resave now that it has dates, as Craft does for an edited event.
        $save($find($event->id));

        return $find($event->id);
    };

    foreach (['draft' => false, 'provisional draft' => true] as $label => $provisional) {
        $event = $newEvent("Dates $label", ['03-01', '05-01']);
        [$first, $last] = $event->getSessions()->values()->all();
        $uri = $stored($event->id)['uri'];
        $check($dates($event->id) === ['03-01', '05-01'] && $uri === "$handle/$year/03/$event->slug", "The live event has its sessions’ dates, and its URI uses them: $uri");
        $drafts = static fn(): \verbb\events\elements\db\EventQuery => Event::find()->draftOf($event->id)->provisionalDrafts($provisional)->siteId($siteId)->status(null);

        // A draft that shares every session, which is what editing anything else gives.
        $draft = $app->drafts->createDraft($event, $admin->id, null, null, ['title' => "Dates $label edited"], $provisional);
        $check($dates($draft->id) === ['03-01', '05-01'], "A $label has the dates of the sessions it shares: " . json_encode($dates($draft->id)));
        $check($drafts()->startDate(">= $year-02-01")->endDate("< $year-06-01")->ids() == [$draft->id], "The date params find a $label by the sessions it shares.");
        $check($drafts()->startDate(">= $year-04-01")->ids() === [], "The date params leave out a $label whose first session is earlier.");
        $sorted = $drafts()->orderBy('startDate asc')->one();
        $check($sorted?->startDate?->format('m-d') === '03-01' && $sorted->endDate?->format('m-d') === '05-01', "A $label sorted by date has the same dates.");

        // Saving that draft keeps what's stored for the live event.
        $app->drafts->applyDraft($find($draft->id));
        $check($stored($event->id)['uri'] === $uri, "Applying a $label with no date changes keeps the URI: " . $stored($event->id)['uri']);
        $check(!$hasGeneratedFields || str_contains((string)$stored($event->id)['content'], "$year-03-01"), "Applying a $label with no date changes keeps the Generated Field: " . $stored($event->id)['content']);

        // A draft with some sessions of its own still counts the ones it shares.
        $draft = $app->drafts->createDraft($find($event->id), $admin->id, null, null, [], $provisional);
        $draft = $find($draft->id);
        $addSession($draft, '04-01');
        $check($dates($draft->id) === ['03-01', '05-01'], "A session added to a $label is counted along with the shared ones: " . json_encode($dates($draft->id)));
        $editSession($first, $draft, '02-01');
        $check($dates($draft->id) === ['02-01', '05-01'], "A session edited in a $label replaces the shared one: " . json_encode($dates($draft->id)));
        $shown = $find($draft->id)->getSessions()->map(static fn(Session $session) => $session->startDate->format('m-d'))->sort()->values()->all();
        $check($shown === ['02-01', '04-01', '05-01'], "A $label lists the same sessions its dates come from: " . json_encode($shown));
        $check($dates($event->id) === ['03-01', '05-01'], "The live event’s dates don’t change until a $label is applied.");
        $check($drafts()->startDate("< $year-02-02")->ids() == [$draft->id] && Event::find()->id($event->id)->startDate("< $year-02-02")->ids() === [], "The date params tell the $label and the live event apart.");

        // The new dates reach the live event with the draft, once the draft is saved with its sessions marked as changed.
        $draft = $find($draft->id);
        $draft->setDirtyAttributes(['allSessions']);
        $save($draft);
        $app->drafts->applyDraft($find($draft->id));
        $check($dates($event->id) === ['02-01', '05-01'] && $stored($event->id)['uri'] === "$handle/$year/02/$event->slug", "Applying a $label with an earlier session updates the dates and the URI: " . json_encode([$dates($event->id), $stored($event->id)['uri']]));

        // Removing a shared session from the draft only.
        $draft = $app->drafts->createDraft($find($event->id), $admin->id, null, null, [], $provisional);
        Db::delete(Table::ELEMENTS_OWNERS, ['elementId' => $last->id, 'ownerId' => $draft->id]);
        $check($dates($draft->id) === ['02-01', '04-01'] && $dates($event->id) === ['02-01', '05-01'], "A session removed from a $label only changes the {$label}’s dates.");
        $app->elements->deleteElement($find($draft->id), true);
    }

    // Unsaved changes to a session belong to the session's draft, not to the event yet.
    $event = $newEvent('Session draft dates', ['03-01']);
    $sessionDraft = $app->drafts->createDraft($event->getSessions()->first(), $admin->id, null, null, ['startDate' => new DateTime("$year-01-01 10:00"), 'endDate' => new DateTime("$year-12-01 12:00")], true);
    $check($dates($event->id) === ['03-01', '03-01'], 'A session’s unsaved draft doesn’t change the event’s dates: ' . json_encode($dates($event->id)));
    $check(Event::find()->id($event->id)->endDate(">= $year-04-01")->ids() === [], 'The date params don’t count a session’s unsaved draft.');
    $app->elements->deleteElement($sessionDraft, true);

    // Disabled and deleted sessions don't count, for a live event or its draft.
    $event = $newEvent('Disabled dates', ['03-01', '04-01', '05-01']);
    [, $middle, $last] = $event->getSessions()->values()->all();
    $draft = $app->drafts->createDraft($event, $admin->id);
    $last->enabled = false;
    $save($last);
    $check($dates($event->id) === ['03-01', '04-01'] && $dates($draft->id) === ['03-01', '04-01'], 'A disabled session isn’t counted.');
    $app->elements->deleteElement($middle);
    $check($dates($event->id) === ['03-01', '03-01'] && $dates($draft->id) === ['03-01', '03-01'], 'A deleted session isn’t counted.');

    // Two revisions with only a title change between them share the first one's copies of the sessions.
    $event = $newEvent('Revision dates', ['03-01', '05-01']);
    $uri = $stored($event->id)['uri'];
    $revise = static function(string $title) use ($app, $admin, $find, $save, $event): int {
        $live = $find($event->id);
        $live->title = $title;
        $save($live);

        return $app->revisions->createRevision($find($event->id), $admin->id, null, [], true);
    };
    $firstRevision = $revise('Revision dates 1');
    $secondRevision = $revise('Revision dates 2');
    $check((new Query())->from('{{%events_sessions}}')->where(['primaryOwnerId' => $secondRevision])->count() == 0, 'The second revision shares the first one’s sessions.');

    // As Craft loads a revision to view, preview and revert to it.
    $revisionQueries = [
        'the edit page' => static fn(int $id) => Event::find()->draftId(null)->revisionId($find($id)->revisionId)->provisionalDrafts(false)->siteId([$siteId])->preferSites([$siteId])->unique()->status(null)->trashed(null),
        'a preview' => static fn(int $id) => Event::find()->siteId($siteId)->status(null)->revisionId($find($id)->revisionId),
        '`revisions()`' => static fn(int $id) => Event::find()->id($id)->revisions()->siteId($siteId)->status(null),
        'its ID' => static fn(int $id) => Event::find()->id($id)->drafts(null)->provisionalDrafts(null)->revisions(null)->siteId($siteId)->status(null),
    ];
    $revisionDates = static function(string $label, int $id) use ($revisionQueries): array {
        $revision = $revisionQueries[$label]($id)->one();

        return [$revision?->startDate?->format('m-d'), $revision?->endDate?->format('m-d')];
    };

    foreach ($revisionQueries as $label => $query) {
        foreach ([$firstRevision, $secondRevision] as $i => $id) {
            $check($revisionDates($label, $id) === ['03-01', '05-01'], "Revision $i loaded for $label has the dates of its sessions: " . json_encode($revisionDates($label, $id)));
        }
    }

    $check(Event::find()->revisionOf($event->id)->siteId($siteId)->status(null)->startDate("< $year-03-02")->orderBy('startDate asc')->count() == 2, 'The date params find both revisions.');
    $revise('Revision dates 3');
    $app->revisions->revertToRevision($revisionQueries['the edit page']($secondRevision)->one(), $admin->id);
    $check($find($event->id)->title === 'Revision dates 2' && $stored($event->id)['uri'] === $uri, 'Reverting keeps the URI: ' . $stored($event->id)['uri']);
    $check(!$hasGeneratedFields || str_contains((string)$stored($event->id)['content'], "$year-03-01"), 'Reverting keeps the Generated Field: ' . $stored($event->id)['content']);

    // Deleting a session puts its revisions in the trash too. Reverting restores it, so it still counts for the revision.
    $app->elements->deleteElement($find($event->id)->getSessions()->first());
    $save($find($event->id));
    $check($dates($event->id) === ['05-01', '05-01'] && $stored($event->id)['uri'] === "$handle/$year/05/$event->slug", 'Deleting the first session updates the live event: ' . json_encode([$dates($event->id), $stored($event->id)['uri']]));

    foreach ($revisionQueries as $label => $query) {
        $check($revisionDates($label, $secondRevision) === ['03-01', '05-01'], "A revision loaded for $label counts a session deleted since: " . json_encode($revisionDates($label, $secondRevision)));
    }

    $app->revisions->revertToRevision($revisionQueries['the edit page']($secondRevision)->one(), $admin->id);
    $check($dates($event->id) === ['03-01', '05-01'] && $stored($event->id)['uri'] === $uri, 'Reverting brings the session back with its URI: ' . json_encode([$dates($event->id), $stored($event->id)['uri']]));

    // An event that has never been published owns its sessions, and keeps them when it's published.
    $new = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'New event dates', 'slug' => 'new-event-dates', 'postDate' => new DateTime('-1 day')]);
    $check($app->drafts->saveElementAsDraft($new, $admin->id, markAsSaved: false), 'An unpublished event can be saved.');
    $check($dates($new->id) === [null, null], 'An event with no sessions has no dates.');
    $addSession($new, '03-01');
    $addSession($new, '06-01');
    $check($dates($new->id) === ['03-01', '06-01'], 'An unpublished event has the dates of its sessions: ' . json_encode($dates($new->id)));
    $published = $app->drafts->applyDraft($find($new->id));
    $check($dates($published->id) === ['03-01', '06-01'] && $stored($published->id)['uri'] === "$handle/$year/03/new-event-dates", 'Publishing it uses those dates in the URI: ' . $stored($published->id)['uri']);

    echo "Passed $checks event draft date checks on PHP " . PHP_VERSION . ".\n";
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}
