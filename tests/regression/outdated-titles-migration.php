<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\events\InvalidateElementCachesEvent;
use craft\events\PopulateElementsEvent;
use craft\helpers\StringHelper;
use craft\queue\jobs\UpdateSearchIndex;
use craft\services\Elements;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\elements\db\SessionQuery;
use verbb\events\helpers\TicketDescriptions;
use verbb\events\jobs\UpdateSessionTitles;
use verbb\events\migrations\m261225_000000_update_outdated_titles;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// Session titles on other sites, ticket names in Commerce and purchased ticket search indexes that went out of date before
// saves kept them in step must be corrected by the upgrade migration, without saving the elements again. A second site is
// used when there is one. Fixtures roll back.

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

// Project config changes stay in memory: this script never ends a request, and the database rows roll back.
$app->projectConfig->writeYamlAutomatically = false;
$siteId = (int)$app->sites->getPrimarySite()->id;
$siteIds = array_map('intval', $app->sites->getAllSiteIds());
$app->sites->setCurrentSite($siteId);

$title = static fn(int $id, int $site): string => (string)(new Query())->select(['title'])->from(Table::ELEMENTS_SITES)->where(['elementId' => $id, 'siteId' => $site])->scalar();
$setTitle = static fn(int $id, string $value, ?array $sites = null) => $app->db->createCommand()->update(Table::ELEMENTS_SITES, ['title' => $value], ['elementId' => $id] + ($sites ? ['siteId' => $sites] : []))->execute();
$description = static fn(int $id): string => (string)(new Query())->select(['description'])->from('{{%commerce_purchasables}}')->where(['id' => $id])->scalar();
$allKeywords = static fn(int $id): array => (new Query())->select(['attribute', 'keywords'])->from(Table::SEARCHINDEX)->where(['elementId' => $id])->orderBy(['attribute' => SORT_ASC])->pairs();
$keywords = static fn(int $id, string $attribute): string => trim((string)(new Query())->select(['keywords'])->from(Table::SEARCHINDEX)->where(['elementId' => $id, 'siteId' => $siteId, 'attribute' => $attribute])->scalar());
$index = static fn(string $class, int $id) => (new UpdateSearchIndex(['elementType' => $class, 'elementId' => $id]))->execute($app->getQueue());

// Everything about the elements that a resave could touch
$snapshot = static fn(array $ids): array => [
    (new Query())->select(['id', 'enabled', 'dateCreated', 'dateUpdated', 'dateLastMerged'])->from(Table::ELEMENTS)->where(['id' => $ids])->orderBy(['id' => SORT_ASC])->all(),
    (new Query())->select(['id', 'elementId', 'siteId', 'slug', 'uri', 'content', 'enabled', 'dateCreated', 'dateUpdated'])->from(Table::ELEMENTS_SITES)->where(['elementId' => $ids])->orderBy(['id' => SORT_ASC])->all(),
];

// Runs the jobs pushed since the given one, and any they push, and returns them
$lastJobId = static fn(): int => (int)(new Query())->from(Table::QUEUE)->max('[[id]]');
$runJobs = static function(int $since) use ($app): array {
    $jobs = [];

    while ($row = (new Query())->select(['id', 'job'])->from(Table::QUEUE)->where(['>', 'id', $since])->orderBy(['id' => SORT_ASC])->one()) {
        $since = (int)$row['id'];
        $job = $app->getQueue()->serializer->unserialize(is_resource($row['job']) ? stream_get_contents($row['job']) : $row['job']);

        if ($job instanceof UpdateSessionTitles || ($job instanceof UpdateSearchIndex && !$job->queued)) {
            $job->execute($app->getQueue());
            $jobs[] = $job;
        }
    }

    return $jobs;
};
$jobIds = static fn(array $jobs, string $class): array => array_merge(...array_map(static fn($job): array => $job instanceof UpdateSearchIndex && $job->elementType === $class ? (array)$job->elementId : [], $jobs));

// A session's title with its dates in another format. Craft keeps the first formatter it creates, so set it again.
$titleIn = static function(int $id, string $locale, string $fallback) use ($app, $check): string {
    $session = Session::find()->id($id)->one();
    $formatter = $app->getComponents()['formatter'];
    $app->set('formatter', $formatter);
    $title = method_exists($session, 'renderTitle') ? $session->renderTitle($session->getOwner(), $locale) : $fallback;
    $app->set('formatter', $formatter);
    $check($title !== $session->title, "The $locale title must be different: $title");
    return $title;
};

$transaction = $app->db->beginTransaction();

try {
    $handle = 'outdatedTitles' . random_int(1000, 9999);
    $type = new EventType(['name' => $handle, 'handle' => $handle, 'sessionTitleFormat' => '{dateSummary}', 'ticketTitleFormat' => '{type.title} - {session.title}', 'purchasedTicketTitleFormat' => '{event.title} - {ticket.title}']);
    $type->setSiteSettings(array_map(static fn(int $id) => new EventTypeSite(['siteId' => $id, 'hasUrls' => false]), array_combine($siteIds, $siteIds)));
    $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The fixture event type can be saved: ' . json_encode($type->getErrors()));

    $order = new Order(['number' => StringHelper::randomString(32), 'orderSiteId' => $siteId, 'storeId' => Commerce::getInstance()->getStores()->getCurrentStore()->id, 'email' => 'buyer@example.test', 'reference' => 'outdated']);
    $save($order);
    $create = static function(string $name, ?EventType $eventType = null) use ($type, $siteId, $save, $order): array {
        $type = $eventType ?? $type;
        $siteId = isset($type->getSiteSettings()[$siteId]) ? $siteId : (int)array_key_first($type->getSiteSettings());
        $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $name, 'postDate' => new DateTime('-1 day')]);
        $save($event);
        $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('2027-03-08 10:00'), 'endDate' => new DateTime('2027-03-08 12:00')]);
        $save($session);
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 10, 'capacity' => 20]));
        $event->updateTickets();
        $ticket = Ticket::find()->eventId($event->id)->one();
        $purchased = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $session->id, 'ticketId' => $ticket->id, 'ticketTypeId' => $ticket->typeId, 'orderId' => $order->id, 'checkedIn' => false]);
        $save($purchased);

        return ['event' => $event->id, 'session' => $session->id, 'ticket' => $ticket->id, 'purchased' => $purchased->id];
    };

    $moved = $create('Moved');
    $renamed = $create('Spring Gala');
    $british = $create('British');
    $trashed = $create('Trashed');
    $spaced = $create('Spaced');
    $japanese = $create('Japanese');
    $rescheduled = $create('Rescheduled');
    $gone = array_map($create, ['event' => 'Gone event', 'session' => 'Gone session', 'ticketType' => 'Gone type', 'order' => 'Gone order', 'site' => 'Gone site']);

    foreach ([$moved, $renamed, $british, $trashed, $spaced, $japanese, $rescheduled, ...array_values($gone)] as $ids) {
        $index(Session::class, $ids['session']);
        $index(Ticket::class, $ids['ticket']);
        $index(PurchasedTicket::class, $ids['purchased']);
    }

    // The session was moved from 1 March before other sites' titles and Commerce's ticket names followed. The primary site
    // got the new title, as the session was saved there.
    $date = static fn(int $id): string => $app->getI18n()->getLocaleById($app->sites->getSiteById($id)->language)->getFormatter()->asDate(new DateTime('2027-03-08'), 'short');
    $otherSiteIds = array_values(array_diff($siteIds, [$siteId]));

    if ($otherSiteIds) {
        $setTitle($moved['session'], 'Old 1 March title', $otherSiteIds);
    }

    $currentDescription = $description($moved['ticket']);
    $app->db->createCommand()->update('{{%commerce_purchasables}}', ['description' => 'Adult - 1 March'], ['id' => $moved['ticket']])->execute();

    // The event was renamed before its purchased tickets were indexed again
    $setTitle($renamed['event'], 'Autumn Gala');
    $check($keywords($renamed['purchased'], 'event') === 'spring gala', 'The fixture leaves the purchased ticket indexed by the old name.');

    // Someone who writes dates the British way saved this one, so its title isn't outdated
    $admin = User::find()->admin()->status(null)->one();
    $app->db->createCommand()->upsert(Table::USERPREFERENCES, ['userId' => $admin->id, 'preferences' => ['language' => 'en-GB', 'locale' => 'en-GB']])->execute();
    $britishTitle = $titleIn($british['session'], 'en-GB', '08/03/2027, 10:00 — 12:00');
    $setTitle($british['session'], $britishTitle);
    $app->db->createCommand()->update('{{%commerce_purchasables}}', ['description' => 'Adult - ' . $britishTitle], ['id' => $british['ticket']])->execute();

    $setTitle($trashed['session'], 'Old trashed title');
    $check($app->elements->deleteElement(PurchasedTicket::find()->id($trashed['purchased'])->status(null)->one()), 'The purchased ticket can be trashed.');
    $check($app->elements->deleteElement(Session::find()->id($trashed['session'])->one()), 'The session can be trashed.');

    // Newer ICU versions put a different space before AM and PM, so one of these has a title from another version
    $rendered = Session::find()->id($spaced['session'])->one()->title;
    $check(preg_match('/[\x{00A0}\x{202F}]| /u', $rendered) === 1, 'The fixture title has a space.');
    $spacedTitle = str_contains($rendered, "\u{202F}") ? str_replace("\u{202F}", ' ', $rendered) : str_replace(' ', "\u{202F}", $rendered);
    $setTitle($spaced['session'], $spacedTitle, [$siteId]);

    // Someone without a language of their own gets `defaultCpLanguage`
    $app->getConfig()->getGeneral()->defaultCpLanguage = 'ja';
    $japaneseTitle = $titleIn($japanese['session'], 'ja', '2027/03/08 10:00 — 12:00');
    $setTitle($japanese['session'], $japaneseTitle);

    // Purchased tickets stay when what they were for is in the trash, and are still found by its name
    $goneOrder = new Order(['number' => StringHelper::randomString(32), 'orderSiteId' => $siteId, 'storeId' => $order->storeId, 'email' => 'gone@example.test', 'reference' => 'gone']);
    $save($goneOrder);
    $app->db->createCommand()->update('{{%events_purchased_tickets}}', ['orderId' => $goneOrder->id], ['id' => $gone['order']['purchased']])->execute();
    $index(PurchasedTicket::class, $gone['order']['purchased']);
    $goneIds = [$gone['event']['event'], $gone['session']['session'], Ticket::find()->id($gone['ticketType']['ticket'])->one()->typeId, $goneOrder->id];
    $goneKeywords = array_map(static fn(array $ids): array => $allKeywords($ids['purchased']), $gone);
    $check(str_contains($goneKeywords['event']['event'], 'gone event') && $goneKeywords['order']['order'] !== '', 'The fixtures are indexed by what they’re for.');
    $app->db->createCommand()->update(Table::ELEMENTS, ['dateDeleted' => '2026-12-01 00:00:00'], ['id' => $goneIds])->execute();
    $app->db->createCommand()->delete(Table::ELEMENTS_SITES, ['elementId' => $gone['site']['event'], 'siteId' => $siteId])->execute();

    // An order isn't needed
    $app->db->createCommand()->update('{{%events_purchased_tickets}}', ['orderId' => null], ['id' => $renamed['purchased']])->execute();

    // Someone moves this session once the job has loaded it
    $setTitle($rescheduled['session'], 'Old 1 March title');
    $isRescheduled = false;
    yii\base\Event::on(SessionQuery::class, SessionQuery::EVENT_AFTER_POPULATE_ELEMENTS, static function(PopulateElementsEvent $event) use (&$isRescheduled, $rescheduled, $setTitle): void {
        foreach ($event->elements as $element) {
            if (!$isRescheduled && $element instanceof Session && $element->id === $rescheduled['session'] && in_array(UpdateSessionTitles::class, array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'class'), true)) {
                $isRescheduled = true;
                $setTitle($rescheduled['session'], 'New 15 March title');
            }
        }
    });

    $all = array_merge(array_values($moved), array_values($renamed), array_values($british), array_values($trashed));
    $before = $snapshot($all);
    // A new request's own formatter
    $app->set('formatter', $app->getComponents()['formatter']);
    $formatter = $app->getFormatter();
    $check(class_exists(m261225_000000_update_outdated_titles::class), 'Nothing corrects the titles, names and indexes left from before the update.');

    $cleared = [];
    $app->elements->on(Elements::EVENT_INVALIDATE_CACHES, static function(InvalidateElementCachesEvent $clearEvent) use (&$cleared): void {
        $cleared[] = $clearEvent->element?->id;
    });

    $since = $lastJobId();
    $check((new m261225_000000_update_outdated_titles())->safeUp(), 'The migration runs.');
    $check($title($renamed['event'], $siteId) === 'Autumn Gala' && $description($moved['ticket']) === 'Adult - 1 March', 'The migration leaves the work to the queue.');
    $jobs = $runJobs($since);

    foreach ($siteIds as $id) {
        $check(str_starts_with($title($moved['session'], $id), $date($id)), "Site $id has the current title, in its own date format: " . $title($moved['session'], $id));
    }

    $check($description($moved['ticket']) === $currentDescription, 'Commerce stores the ticket’s current name: ' . $description($moved['ticket']));
    $check(in_array($moved['ticket'], $jobIds($jobs, Ticket::class), true), 'The ticket whose name changed is indexed again.');
    $check(!in_array($british['session'], $cleared, true) && (!$otherSiteIds || in_array($moved['session'], $cleared, true)), 'Only sessions with a new title have their caches cleared.');
    $check($keywords($renamed['purchased'], 'event') === 'autumn gala', 'The purchased ticket is indexed by its event’s current name: ' . $keywords($renamed['purchased'], 'event'));
    $check($title($british['session'], $siteId) === $britishTitle, 'A title that’s only in another date format is left alone: ' . $title($british['session'], $siteId));
    $check($title($trashed['session'], $siteId) === 'Old trashed title' && !in_array($trashed['purchased'], $jobIds($jobs, PurchasedTicket::class), true), 'Trashed sessions and purchased tickets are left alone.');
    $check(!in_array($british['session'], $jobIds($jobs, Session::class), true), 'A session whose title didn’t change isn’t indexed again.');
    $failures = [];
    foreach ($goneKeywords as $what => $stored) {
        if ($allKeywords($gone[$what]['purchased']) !== $stored) {
            $failures[] = "trashed $what: " . json_encode([$stored, $allKeywords($gone[$what]['purchased'])]);
        }
    }
    $check($failures === [], 'Purchased tickets for something in the trash keep their search keywords. ' . implode(' | ', $failures));
    $check($isRescheduled && $title($rescheduled['session'], $siteId) === 'New 15 March title', 'A title saved while the job runs is kept: ' . $title($rescheduled['session'], $siteId));
    $check($title($spaced['session'], $siteId) === $spacedTitle, 'A title with only another kind of space is left alone: ' . json_encode([$spacedTitle, $title($spaced['session'], $siteId)]));
    $check($title($japanese['session'], $siteId) === $japaneseTitle, 'A title in the default control panel language’s format is left alone: ' . $title($japanese['session'], $siteId));
    $check($snapshot($all) === $before, 'Nothing else about the elements changes, including their dates.');
    $check($app->getFormatter() === $formatter, 'The job leaves the formatter as it was.');

    // Running it again finds nothing to write
    $session = Session::find()->id($rescheduled['session'])->one();
    $session->updateTitle($session->getOwner());
    TicketDescriptions::sync(['sessionId' => $session->id]);
    $since = $lastJobId();
    (new m261225_000000_update_outdated_titles())->safeUp();
    $jobs = $runJobs($since);
    $check($jobIds($jobs, Session::class) === [] && $jobIds($jobs, Ticket::class) === [], 'A second run corrects nothing.');

    // Each site is its own job. The primary site's is first, and updates the ticket names that use its titles, so they don't
    // wait for the other sites.
    foreach ([$siteId, ...$otherSiteIds] as $id) {
        $setTitle($spaced['session'], 'Old 1 March title', [$id]);
    }
    $app->db->createCommand()->update('{{%commerce_purchasables}}', ['description' => 'Adult - 1 March'], ['id' => $spaced['ticket']])->execute();
    $since = $lastJobId();
    (new UpdateSessionTitles(['sessionIds' => [$spaced['session']]]))->execute($app->getQueue());
    $check($title($spaced['session'], $siteId) === $rendered && $description($spaced['ticket']) === "Adult - $rendered", 'The first job corrects the primary site’s title and the ticket’s name: ' . json_encode([$title($spaced['session'], $siteId), $description($spaced['ticket'])]));
    foreach ($otherSiteIds as $id) {
        $check($title($spaced['session'], $id) === 'Old 1 March title', "Site $id is left for the next job.");
    }
    $runJobs($since);
    foreach ($otherSiteIds as $id) {
        $check(str_starts_with($title($spaced['session'], $id), $date($id)), "Site $id is corrected by its own job: " . $title($spaced['session'], $id));
    }

    // An event type that isn't on the primary site. The ticket's name can only follow if Events finds the ticket's event on
    // another site, so this skips when it doesn't.
    if ($otherSiteIds) {
        $awayType = new EventType(['name' => "$handle away", 'handle' => "{$handle}Away", 'sessionTitleFormat' => '{dateSummary}', 'ticketTitleFormat' => '{type.title} - {session.title}']);
        $awayType->setSiteSettings([$otherSiteIds[0] => new EventTypeSite(['siteId' => $otherSiteIds[0], 'hasUrls' => false])]);
        $check(Events::$plugin->getEventTypes()->saveEventType($awayType), 'The second site’s event type can be saved: ' . json_encode($awayType->getErrors()));
        $away = $create('Away', $awayType);
        $current = $title($away['session'], $otherSiteIds[0]);
        $setName = static fn(string $name) => $app->db->createCommand()->update('{{%commerce_purchasables}}', ['description' => $name], ['id' => $away['ticket']])->execute();
        $setName('');
        TicketDescriptions::sync(['sessionId' => $away['session']]);

        if ($description($away['ticket']) !== '') {
            $check($description($away['ticket']) === "Adult - $current", 'The ticket is named after its session on the second site: ' . $description($away['ticket']));
            $setTitle($away['session'], 'Old 1 March title');
            $setName('Adult - Old 1 March title');
            $since = $lastJobId();
            $app->getQueue()->push(new UpdateSessionTitles(['sessionIds' => [$away['session']]]));
            $runJobs($since);
            $corrected = $title($away['session'], $otherSiteIds[0]);
            $check(str_starts_with($corrected, $date($otherSiteIds[0])) && $description($away['ticket']) === "Adult - $corrected", 'A ticket named after a title on the second site follows it: ' . json_encode([$title($away['session'], $otherSiteIds[0]), $description($away['ticket'])]));
        }
    }

    // A title format can fail for one session, such as one that relies on something it doesn't have
    $type->sessionTitleFormat = '{{ 100 // object.capacity }} each';
    $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The event type can be saved: ' . json_encode($type->getErrors()));
    $app->db->createCommand()->update('{{%events_sessions}}', ['capacity' => 0], ['id' => $moved['session']])->execute();
    $app->db->createCommand()->update('{{%events_sessions}}', ['capacity' => 50], ['id' => $spaced['session']])->execute();
    $setTitle($moved['session'], 'Town Hall 8 March');
    $since = $lastJobId();
    $app->getQueue()->push(new UpdateSessionTitles(['sessionIds' => [$moved['session'], $spaced['session']]]));
    $runJobs($since);
    $check($title($spaced['session'], $siteId) === '2 each' && $title($moved['session'], $siteId) === 'Town Hall 8 March', 'A title that can’t be rendered is kept, and doesn’t stop the others: ' . json_encode([$title($moved['session'], $siteId), $title($spaced['session'], $siteId)]));
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks outdated title checks on PHP " . PHP_VERSION . ".\n";
