<?php

use craft\db\Query;
use craft\db\Table;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\queue\jobs\UpdateSearchIndex;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\Events;
use verbb\events\migrations\m261225_000500_restore_event_titles;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;
use yii\i18n\MessageSource;

// The Events 2 upgrade used to leave titles in Craft 4's content table for events whose event type had no field layout. The
// migration copies them back, and never replaces a title. If there's no content table, the test adds one and drops it at the end,
// as creating one can't be rolled back. A second site is used when there is one. Everything else rolls back.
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
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'The connected database must match the explicitly named disposable database.');
$migrate = static fn(): bool => (new m261225_000500_restore_event_titles())->safeUp();
$addsTable = !$app->db->tableExists('{{%content}}');

if ($addsTable) {
    $check($migrate(), 'Without a content table, there’s nothing to do.');
    $app->db->createCommand()->createTable('{{%content}}', ['id' => 'pk', 'elementId' => 'integer NOT NULL', 'siteId' => 'integer NOT NULL'])->execute();
    $app->db->getSchema()->refresh();
}

try {
    if ($addsTable) {
        $check($migrate(), 'Without a title column, there’s nothing to do.');
        $app->db->createCommand()->addColumn('{{%content}}', 'title', 'string')->execute();
        $app->db->getSchema()->refresh();
    }

    $app->projectConfig->writeYamlAutomatically = false;
    $app->projectConfig->readOnly = false;
    $transaction = $app->db->beginTransaction();

    try {
        $siteId = (int)$app->sites->getPrimarySite()->id;
        $siteIds = array_slice(array_unique([$siteId, ...array_map('intval', $app->sites->getAllSiteIds())]), 0, 2);
        $save = static function($element) use ($app): void {
            if (!$app->elements->saveElement($element)) {
                throw new RuntimeException($element::class . ': ' . json_encode($element->getErrors()));
            }
        };

        $handle = 'titles' . StringHelper::randomString(8);
        $type = new EventType(['name' => $handle, 'handle' => $handle, 'ticketTitleFormat' => '{event.title}: {type.title}']);
        $type->setSiteSettings(array_combine($siteIds, array_map(static fn($id) => new EventTypeSite(['siteId' => $id, 'hasUrls' => false]), $siteIds)));
        $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The event type must save: ' . json_encode($type->getErrors()));

        $setTitle = static fn(int $id, ?string $title) => Db::update(Table::ELEMENTS_SITES, ['title' => $title, 'dateUpdated' => '2024-01-02 03:04:05'], ['elementId' => $id], updateTimestamp: false);
        $titles = static fn(int $id): array => array_values((new Query())->select(['siteId', 'title'])->from(Table::ELEMENTS_SITES)->where(['elementId' => $id])->orderBy(['siteId' => SORT_ASC])->pairs());

        // An event as the upgrade left it, with its title from each site in the old table.
        $create = static function(?string $title, ?string $oldTitle) use ($type, $siteId, $siteIds, $save, $setTitle): int {
            $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Upgraded']);
            $save($event);
            $setTitle($event->id, $title);

            foreach ($siteIds as $id) {
                Db::insert('{{%content}}', ['elementId' => $event->id, 'siteId' => $id, 'title' => $oldTitle ? "$oldTitle $id" : $oldTitle]);
            }

            return $event->id;
        };
        $old = static fn(string $title): array => array_map(static fn($id) => "$title $id", $siteIds);
        sort($siteIds);

        $sold = $create(null, 'Sold');
        $empty = $create('', 'Empty');
        $renamed = $create('Renamed since', 'Before');
        $noTitle = $create(null, null);
        $trashed = $create(null, 'Trashed');
        $check($app->elements->deleteElementById($trashed), 'The fixture event is trashed.');

        // A ticket whose name includes the event's title, and one that's been sold.
        $event = Event::find()->id($sold)->status(null)->one();
        $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+10 days 10:00'), 'endDate' => new DateTime('+10 days 12:00')]);
        $save($session);
        $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 10]);
        $save($ticketType);
        $ticket = new Ticket(['eventId' => $sold, 'sessionId' => $session->id, 'typeId' => $ticketType->id]);
        $save($ticket);
        $purchased = new PurchasedTicket(['eventId' => $sold, 'sessionId' => $session->id, 'ticketTypeId' => $ticketType->id, 'ticketId' => $ticket->id, 'checkedIn' => false]);
        $save($purchased);
        $description = static fn(): string => (string)(new Query())->select(['description'])->from('{{%commerce_purchasables}}')->where(['id' => $ticket->id])->scalar();
        $check(!str_contains($description(), 'Sold'), 'The ticket has no event name to start with: ' . $description());

        // Staff opening an event makes a draft with the same empty title. Another draft has been given one.
        $draftId = $app->drafts->createDraft($event, provisional: true)->id;
        $namedDraftId = $app->drafts->createDraft($event)->id;
        $revisionId = $app->revisions->createRevision($event, force: true);
        $setTitle($draftId, null);
        $setTitle($namedDraftId, 'Named draft');
        $setTitle($revisionId, null);
        $numberedDraftId = $app->drafts->createDraft($event)->id;
        $setTitle($numberedDraftId, 'Event 2027');

        // On the event's other sites, Craft names them after the element type and their own ID, in the language of whoever made them.
        $standIns = [
            'draft' => ['Event', $app->drafts->createDraft($event)->id],
            'revision' => ['Event', $app->revisions->createRevision($event, force: true)],
        ];
        $language = $app->language;
        $app->i18n->translations['events'] = new class () extends MessageSource {
            protected function loadMessages($category, $language): array
            {
                return $language === 'de' ? ['Event' => 'Veranstaltung'] : [];
            }
        };
        $app->language = 'de';
        $standIns['German draft'] = ['Veranstaltung', $app->drafts->createDraft($event)->id];
        $app->language = $language;

        foreach ($standIns as $label => [$name, $id]) {
            $expected = array_map(static fn($site) => $site === $siteId ? null : "$name $id", $siteIds);
            $check($titles($id) === $expected, "The $label only has a stand-in title on other sites: " . json_encode($titles($id)));
        }

        $lastJobId = static fn(): int => (int)(new Query())->from(Table::QUEUE)->max('[[id]]');
        $indexed = static function(int $since) use ($app): array {
            $ids = [];

            foreach ((new Query())->select(['job'])->from(Table::QUEUE)->where(['>', 'id', $since])->column() as $job) {
                $job = $app->getQueue()->serializer->unserialize(is_resource($job) ? stream_get_contents($job) : $job);

                if ($job instanceof UpdateSearchIndex) {
                    $ids[$job->elementType] = array_merge($ids[$job->elementType] ?? [], (array)$job->elementId);
                }
            }

            return $ids;
        };
        $since = $lastJobId();
        $app->elements->invalidateAllCaches();
        $check($migrate(), 'The migration must succeed.');

        $check($titles($sold) === $old('Sold'), 'A missing title comes back on each site: ' . json_encode($titles($sold)));
        $check($titles($empty) === $old('Empty'), 'So does an empty one: ' . json_encode($titles($empty)));
        $check($titles($trashed) === $old('Trashed'), 'And one for an event in the trash: ' . json_encode($titles($trashed)));
        $check(array_unique($titles($renamed)) === ['Renamed since'], 'A title entered since the upgrade stays: ' . json_encode($titles($renamed)));
        $check(array_unique($titles($noTitle)) === [null], 'An event with no old title is left alone: ' . json_encode($titles($noTitle)));
        $check($titles($draftId) === $titles($sold) && $titles($revisionId) === $titles($sold), 'Drafts and revisions with no title get their event’s: ' . json_encode([$titles($draftId), $titles($revisionId)]));
        $check(array_unique($titles($namedDraftId)) === ['Named draft'], 'A draft with a title keeps it: ' . json_encode($titles($namedDraftId)));
        $check(array_unique($titles($numberedDraftId)) === ['Event 2027'], 'So does one with another number: ' . json_encode($titles($numberedDraftId)));

        foreach ($standIns as $label => [$name, $id]) {
            $check($titles($id) === $titles($sold), "The $label gets its event’s title in place of a stand-in: " . json_encode($titles($id)));
        }

        $check(array_unique((new Query())->select(['dateUpdated'])->from(Table::ELEMENTS_SITES)->where(['elementId' => $empty])->column()) === ['2024-01-02 03:04:05'], 'The updated date stays.');
        $check($description() === "Sold $siteId: Adult", 'Commerce’s name for the ticket has the event’s title: ' . $description());

        $ids = $indexed($since);
        $check(in_array($sold, $ids[Event::class] ?? [], true) && in_array($empty, $ids[Event::class], true) && !array_intersect([$trashed, $renamed, $noTitle], $ids[Event::class]), 'Only events that changed, and aren’t in the trash, are indexed again: ' . json_encode($ids));
        $check(in_array($ticket->id, $ids[Ticket::class] ?? [], true) && in_array($purchased->id, $ids[PurchasedTicket::class] ?? [], true), 'So are their tickets and purchased tickets: ' . json_encode($ids));

        $state = static fn(): array => (new Query())->select(['id', 'title', 'dateUpdated'])->from(Table::ELEMENTS_SITES)->orderBy('id')->all();
        $before = $state();
        $since = $lastJobId();
        $check($migrate() && $state() === $before && $lastJobId() === $since, 'Running it again changes nothing.');
    } finally {
        $transaction->rollBack();
    }
} finally {
    if ($addsTable) {
        $app->db->createCommand()->dropTable('{{%content}}')->execute();
    }
}

echo "Passed $checks upgraded event title checks on PHP " . PHP_VERSION . ".\n";
