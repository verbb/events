<?php

use craft\db\Query;
use craft\db\Table;
use craft\queue\jobs\ResaveElements;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;
use verbb\events\Events;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;
use yii\base\Event as YiiEvent;
use yii\queue\PushEvent;
use yii\queue\Queue;

// Turning a site off for an event type removes its events, sessions and ticket types from that site, whichever site it is.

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

$primarySite = $app->sites->getPrimarySite();
$otherSite = null;

foreach ($app->sites->getAllSites() as $site) {
    if (!$site->primary) {
        $otherSite = $site;
        break;
    }
}

if (!$otherSite) {
    echo json_encode(['skipped' => 'A second site is required.']), "\n";
    return;
}

$siteA = (int)$primarySite->id;
$siteB = (int)$otherSite->id;
// The queue runs on the primary site.
$app->sites->setCurrentSite($primarySite);
// Project config changes stay in memory: this script never ends a request, and the database rows roll back.
$app->projectConfig->writeYamlAutomatically = false;

// Remember the resave jobs an event type save queues, so they can be run here and one at a time.
$jobs = [];
YiiEvent::on(Queue::class, Queue::EVENT_AFTER_PUSH, function(PushEvent $event) use (&$jobs) {
    if ($event->job instanceof ResaveElements) {
        $jobs[$event->id] = $event->job->elementType;
    }
});

$service = Events::$plugin->getEventTypes();
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$setSites = static function(string $handle, array $siteIds, array $attributes = []) use ($service, $check, &$jobs): EventType {
    $jobs = [];
    $eventType = $service->getEventTypeByHandle($handle) ?? new EventType(['name' => "Disable site $handle", 'handle' => $handle]);

    foreach ($attributes as $name => $value) {
        $eventType->$name = $value;
    }

    $eventType->setSiteSettings(array_combine($siteIds, array_map(static fn(int $siteId) => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => true, 'uriFormat' => "$handle/{slug}", 'template' => 'events/_event']), $siteIds)));
    $check($service->saveEventType($eventType), 'The event type can be saved for sites ' . implode(', ', $siteIds) . '.');

    return $service->getEventTypeByHandle($handle);
};
$runJobs = static function(?string $elementType = null) use ($app, $check, &$jobs): void {
    foreach ($jobs as $id => $jobElementType) {
        if ($elementType === null || $jobElementType === $elementType) {
            $check($app->getQueue()->executeJob($id), "The $jobElementType resave job runs.");
            unset($jobs[$id]);
        }
    }
};
$sitesOf = static fn(array $ids): array => array_map(static fn(int $id): array => array_map('intval', (new Query())->select(['siteId'])->from(Table::ELEMENTS_SITES)->where(['elementId' => $id])->orderBy(['siteId' => SORT_ASC])->column()), $ids);
$title = static fn(int $id, int $siteId) => (new Query())->select(['title'])->from(Table::ELEMENTS_SITES)->where(['elementId' => $id, 'siteId' => $siteId])->scalar();
// Creates an event with a session and a ticket type, titled differently on the second site.
$newEvent = static function(EventType $eventType) use ($save, $check, $sitesOf, $siteA, $siteB): array {
    $event = new Event(['title' => 'First site title', 'typeId' => $eventType->id, 'siteId' => $siteA, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteA, 'startDate' => new DateTime('2027-01-01 09:00'), 'endDate' => new DateTime('2027-01-01 17:00')]);
    $save($session);
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteA, 'title' => 'Adult', 'price' => 25, 'capacity' => 20]);
    $save($ticketType);
    $ids = ['event' => $event->id, 'session' => $session->id, 'ticketType' => $ticketType->id];
    $check($sitesOf($ids) === array_fill_keys(array_keys($ids), [$siteA, $siteB]), 'The event, session and ticket type start on both sites: ' . json_encode($sitesOf($ids)));
    $otherEvent = Event::find()->id($event->id)->siteId($siteB)->status(null)->one();
    $otherEvent->title = 'Second site title';
    $save($otherEvent);

    return $ids;
};
$on = static fn(int $siteId): array => ['event' => [$siteId], 'session' => [$siteId], 'ticketType' => [$siteId]];
$transaction = $app->db->beginTransaction();

try {
    // Turning off the other site already worked.
    $handle = 'disableOther' . random_int(1000, 9999);
    $ids = $newEvent($setSites($handle, [$siteA, $siteB]));
    $setSites($handle, [$siteA]);
    $runJobs();
    $check($sitesOf($ids) === $on($siteA), 'Turning off the other site removes its rows: ' . json_encode($sitesOf($ids)));
    $check($title($ids['event'], $siteA) === 'First site title', 'The primary site keeps its title.');

    // Turning off the primary site, which is the site the queue runs on.
    $handle = 'disablePrimary' . random_int(1000, 9999);
    $eventType = $setSites($handle, [$siteA, $siteB]);
    $ids = $newEvent($eventType);
    $setSites($handle, [$siteB]);
    $runJobs();
    $check($sitesOf($ids) === $on($siteB), 'Turning off the primary site removes its rows: ' . json_encode($sitesOf($ids)));
    $check($title($ids['event'], $siteB) === 'Second site title', 'The other site keeps its title.');
    $check(!Event::find()->typeId($eventType->id)->siteId($siteA)->status(null)->exists(), 'The primary site no longer lists the event.');
    $check(Session::find()->eventId($ids['event'])->siteId($siteB)->status(null)->count() == 1 && TicketType::find()->eventId($ids['event'])->siteId($siteB)->status(null)->count() == 1, 'The other site keeps its session and ticket type.');

    // The session job has to use a site the event type still has as well, without relying on the event job.
    $handle = 'disableSessions' . random_int(1000, 9999);
    $ids = $newEvent($setSites($handle, [$siteA, $siteB]));
    $setSites($handle, [$siteB], ['sessionTitleFormat' => 'Starts {startDate|date("Y-m-d")}']);
    $check(in_array(Session::class, $jobs, true), 'A new Session Title Format queues a session resave.');
    $runJobs(Session::class);
    $check($title($ids['session'], $siteB) === 'Starts 2027-01-01', 'The session job renders the new format on the remaining site: ' . $title($ids['session'], $siteB));
    $runJobs();
    $check($sitesOf($ids) === $on($siteB), 'Both jobs leave the rows on the remaining site: ' . json_encode($sitesOf($ids)));

    // Turning a site back on starts from the site that was left on.
    $setSites($handle, [$siteA, $siteB]);
    $runJobs();
    $check($sitesOf($ids) === array_fill_keys(array_keys($ids), [$siteA, $siteB]), 'Turning the primary site back on adds its rows: ' . json_encode($sitesOf($ids)));
    $check($title($ids['event'], $siteA) === 'Second site title', 'The primary site starts from the other site’s content.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks event type site checks on PHP " . PHP_VERSION . ".\n";
