<?php

use craft\db\Query;
use craft\db\Table;
use craft\fieldlayoutelements\CustomField;
use craft\fields\PlainText;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\queue\jobs\UpdateSearchIndex;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// Tickets render their names from the session and ticket type on the current site, which is the primary site in the
// control panel. A session or ticket type can be saved on any of its sites, and the primary site's copy only changes
// once that save reaches it. The descriptions Commerce stores, and the search indexes, must follow either way. Needs a
// second site the event type is enabled for, and skips without one.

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
$primarySiteId = (int)$app->sites->getPrimarySite()->id;
$type = null;
$otherSiteId = null;

foreach (Events::$plugin->getEventTypes()->getAllEventTypes() as $candidate) {
    $siteIds = array_map('intval', array_keys($candidate->getSiteSettings()));

    if (in_array($primarySiteId, $siteIds, true) && count($siteIds) > 1) {
        $type = $candidate;
        $otherSiteId = array_values(array_diff($siteIds, [$primarySiteId]))[0];
        break;
    }
}

if (!$type) {
    echo "Skipped: an event type enabled for the primary site and another one is required.\n";

    return;
}

$app->projectConfig->writeYamlAutomatically = false;
$app->sites->setCurrentSite($primarySiteId);
$stored = static fn(int $ticketId): string => (string)(new Query())->select('description')->from('{{%commerce_purchasables}}')->where(['id' => $ticketId])->scalar();
$live = static fn(int $ticketId): string => Ticket::find()->id($ticketId)->status(null)->one()->getDescription();
$lastJobId = static fn(): int => (int)(new Query())->from(Table::QUEUE)->max('[[id]]');

// The tickets and purchased tickets whose search indexes were queued since a given job
$indexedSince = static function(int $since): array {
    $ids = [Ticket::class => [], PurchasedTicket::class => []];

    foreach ((new Query())->select('job')->from(Table::QUEUE)->where(['>', 'id', $since])->column() as $job) {
        $job = unserialize(is_resource($job) ? stream_get_contents($job) : $job);

        if ($job instanceof UpdateSearchIndex && isset($ids[$job->elementType])) {
            array_push($ids[$job->elementType], ...(array)$job->elementId);
        }
    }

    return array_map(static fn(array $found): array => array_values(array_unique($found)), $ids);
};
$transaction = $app->db->beginTransaction();

try {
    $level = new PlainText(['name' => 'Level', 'handle' => 'level' . StringHelper::randomString(6), 'translationMethod' => PlainText::TRANSLATION_METHOD_NONE]);
    $check($app->fields->saveField($level), 'Save the fixture field.');
    $layout = new FieldLayout(['type' => TicketType::class]);
    $layout->setTabs([new FieldLayoutTab(['layout' => $layout, 'name' => 'Content', 'elements' => [new CustomField($level)]])]);
    $check($app->fields->saveLayout($layout), 'Save the fixture layout.');
    $type->ticketTypeFieldLayoutId = $layout->id;
    $type->getBehavior('ticketFieldLayout')->setFieldLayout($layout);
    $type->sessionTitleFormat = 'Session {startDate|date("Y-m-d")}';
    $type->ticketTitleFormat = "{type.title} {type.{$level->handle}} - {session.title}";
    $app->db->createCommand()->update('{{%events_event_types}}', $type->getAttributes(['ticketTypeFieldLayoutId', 'sessionTitleFormat', 'ticketTitleFormat']), ['id' => $type->id])->execute();

    $event = new Event(['title' => 'Saved site fixture', 'typeId' => $type->id, 'siteId' => $primarySiteId, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $primarySiteId, 'startDate' => new DateTime('2031-03-10 10:00'), 'endDate' => new DateTime('2031-03-10 12:00')]);
    $save($session);
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $primarySiteId, 'title' => 'Adult', 'price' => 25, 'capacity' => 20]);
    $ticketType->setFieldValue($level->handle, 'Beginner');
    $save($ticketType);
    $event->updateTickets();
    $ticketId = (int)Ticket::find()->eventId($event->id)->status(null)->one()->id;
    $purchased = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $session->id, 'ticketId' => $ticketId, 'ticketTypeId' => $ticketType->id, 'checkedIn' => false]);
    $save($purchased);
    $check($stored($ticketId) === 'Adult Beginner - Session 2031-03-10', 'The fixture ticket stores its name: ' . $stored($ticketId));

    foreach (['primary' => [$primarySiteId, '2031-04-20', 'Improver'], 'second' => [$otherSiteId, '2031-05-21', 'Advanced']] as $label => [$siteId, $date, $value]) {
        // Rescheduling the session
        $since = $lastJobId();
        $session = Session::find()->id($session->id)->siteId($siteId)->status(null)->one();
        $session->startDate = new DateTime("$date 10:00");
        $session->endDate = new DateTime("$date 12:00");
        $save($session);
        $check(str_ends_with($live($ticketId), "Session $date"), "Moving the session on the $label site changes the ticket’s name: " . $live($ticketId));
        $check($stored($ticketId) === $live($ticketId), "Moving the session on the $label site updates the stored description: " . $stored($ticketId));
        $check($indexedSince($since) === [Ticket::class => [$ticketId], PurchasedTicket::class => [$purchased->id]], "Moving the session on the $label site queues search updates for the ticket and purchased ticket: " . json_encode($indexedSince($since)));

        // Changing a ticket type field that every site shares
        $since = $lastJobId();
        $ticketType = TicketType::find()->id($ticketType->id)->siteId($siteId)->status(null)->one();
        $ticketType->setFieldValue($level->handle, $value);
        $save($ticketType);
        $check(str_starts_with($live($ticketId), "Adult $value"), "Changing the ticket type on the $label site changes the ticket’s name: " . $live($ticketId));
        $check($stored($ticketId) === $live($ticketId), "Changing the ticket type on the $label site updates the stored description: " . $stored($ticketId));
        $check($indexedSince($since) === [Ticket::class => [$ticketId], PurchasedTicket::class => [$purchased->id]], "Changing the ticket type on the $label site queues search updates for the ticket and purchased ticket: " . json_encode($indexedSince($since)));
    }

    // A draft of the session, started and applied on the second site, only counts once it's applied
    $before = $stored($ticketId);
    $session = Session::find()->id($session->id)->siteId($otherSiteId)->status(null)->one();
    $draft = $app->drafts->createDraft($session, $app->users->getUserById(1)?->id);
    $draft->startDate = new DateTime('2031-06-22 10:00');
    $draft->endDate = new DateTime('2031-06-22 12:00');
    $save($draft);
    $check($stored($ticketId) === $before, 'A session draft leaves the stored description alone: ' . $stored($ticketId));
    $app->drafts->applyDraft($draft);
    $check($stored($ticketId) === $live($ticketId) && str_ends_with($stored($ticketId), 'Session 2031-06-22'), 'Applying the draft on the second site updates the stored description: ' . $stored($ticketId));
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks ticket description saved site checks on PHP " . PHP_VERSION . ".\n";
