<?php

use craft\db\Query;
use craft\db\Table;
use craft\queue\jobs\UpdateSearchIndex;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\jobs\UpdateTicketDescriptions;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// Commerce stores each ticket's description, which follows changes to its event, session, ticket type and Ticket Title
// Format. An event type doesn't have to be enabled for the primary site, which is the current site in the control panel
// and the queue, so its tickets' descriptions must still follow from there. Needs a second site, and skips without one.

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
// Project config changes stay in memory: this script never ends a request, and the database rows roll back.
$app->projectConfig->writeYamlAutomatically = false;
$primarySiteId = (int)$app->sites->getPrimarySite()->id;
$app->sites->setCurrentSite($primarySiteId);
$otherSiteId = array_values(array_diff($app->sites->getAllSiteIds(), [$primarySiteId]))[0] ?? null;

if ($otherSiteId === null) {
    echo "Skipped: a second site is required.\n";

    return;
}

$stored = static fn(int $ticketId): string => (string)(new Query())->from('{{%commerce_purchasables}}')->select('description')->where(['id' => $ticketId])->scalar();
$jobIds = static fn(): array => (new Query())->from(Table::QUEUE)->select('id')->column();

// The tickets whose search indexes were queued since the given jobs
$indexedSince = static function(array $before): array {
    $ids = [];

    foreach ((new Query())->from(Table::QUEUE)->select('job')->where(['not', ['id' => $before]])->column() as $job) {
        $job = unserialize(is_resource($job) ? stream_get_contents($job) : $job);

        if ($job instanceof UpdateSearchIndex && $job->elementType === Ticket::class) {
            array_push($ids, ...(array)$job->elementId);
        }
    }

    return array_map('intval', $ids);
};

// Creates an event type for the given sites, with an event that has a session, a ticket type and a ticket
$create = static function(string $handle, array $siteIds) use ($save, $check): array {
    $type = new EventType(['name' => $handle, 'handle' => $handle, 'sessionTitleFormat' => '{startDate|date("Y-m-d")}', 'ticketTitleFormat' => '{event.title}: {type.title} - {session.title}']);
    $type->setSiteSettings(array_map(static fn(int $siteId) => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false]), array_combine($siteIds, $siteIds)));
    $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The fixture event type can be saved: ' . json_encode($type->getErrors()));
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteIds[0], 'title' => 'Workshop', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteIds[0], 'startDate' => new DateTime('2031-01-10 10:00'), 'endDate' => new DateTime('2031-01-10 12:00')]);
    $save($session);
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteIds[0], 'title' => 'Adult', 'price' => 30, 'capacity' => 10]);
    $save($ticketType);
    $event->updateTickets();
    $ticketId = (int)(Ticket::find()->eventId($event->id)->status(null)->ids()[0] ?? 0);
    $check($ticketId > 0, 'The fixture event generates a ticket.');

    return [$type->id, $event->id, $session->id, $ticketType->id, $ticketId];
};
$transaction = $app->db->beginTransaction();

try {
    [$typeId, $eventId, $sessionId, $ticketTypeId, $ticketId] = $create('descriptionsOtherSite', [$otherSiteId]);
    $check($stored($ticketId) === 'Workshop: Adult - 2031-01-10', 'A new ticket stores its name: ' . $stored($ticketId));
    $check(Ticket::find()->id($ticketId)->status(null)->one()->getEvent()?->siteId === $otherSiteId, 'The ticket loads its event from its own site.');

    // Each change is made on the event's own site while the primary site is current, as in the control panel
    $event = Event::find()->id($eventId)->siteId($otherSiteId)->status(null)->one();
    $event->title = 'Pottery';
    $save($event);
    $check($stored($ticketId) === 'Pottery: Adult - 2031-01-10', 'Renaming the event updates the stored description: ' . $stored($ticketId));

    $jobs = $jobIds();
    $session = Session::find()->id($sessionId)->siteId($otherSiteId)->status(null)->one();
    $session->startDate = new DateTime('2031-02-20 10:00');
    $session->endDate = new DateTime('2031-02-20 12:00');
    $save($session);
    $check($stored($ticketId) === 'Pottery: Adult - 2031-02-20', 'Moving the session updates the stored description: ' . $stored($ticketId));
    $check(in_array($ticketId, $indexedSince($jobs), true), 'Moving the session queues a search update for the ticket.');

    $ticketType = TicketType::find()->id($ticketTypeId)->siteId($otherSiteId)->status(null)->one();
    $ticketType->title = 'Child';
    $save($ticketType);
    $check($stored($ticketId) === 'Pottery: Child - 2031-02-20', 'Renaming the ticket type updates the stored description: ' . $stored($ticketId));

    $type = Events::$plugin->getEventTypes()->getEventTypeById($typeId);
    $type->ticketTitleFormat = '{type.title} at {event.title}';
    $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The event type can be saved.');
    (new UpdateTicketDescriptions(['eventTypeId' => $type->id]))->execute($app->queue);
    $check($stored($ticketId) === 'Child at Pottery', 'Changing the Ticket Title Format updates the stored description: ' . $stored($ticketId));
    $check(Ticket::find()->id($ticketId)->status(null)->one()->getEvent()?->siteId === $otherSiteId, 'The ticket still loads its event from its own site.');

    // A ticket whose session is in the trash keeps its last description
    $app->elements->deleteElement(Session::find()->id($sessionId)->siteId($otherSiteId)->status(null)->one());
    $event = Event::find()->id($eventId)->siteId($otherSiteId)->status(null)->one();
    $event->title = 'Renamed again';
    $save($event);
    $check($stored($ticketId) === 'Child at Pottery', 'A ticket without a live session keeps its stored description: ' . $stored($ticketId));

    // An event on both sites keeps using the primary site's names
    [$typeId, $eventId, , , $ticketId] = $create('descriptionsBothSites', [$primarySiteId, $otherSiteId]);
    $event = Event::find()->id($eventId)->siteId($otherSiteId)->status(null)->one();
    $event->title = 'Second site title';
    $save($event);
    $check($stored($ticketId) === 'Workshop: Adult - 2031-01-10', 'Renaming an event on the second site leaves the primary site’s name stored: ' . $stored($ticketId));
    $type = Events::$plugin->getEventTypes()->getEventTypeById($typeId);
    $type->ticketTitleFormat = '{type.title} at {event.title}';
    $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The event type for both sites can be saved.');
    (new UpdateTicketDescriptions(['eventTypeId' => $type->id]))->execute($app->queue);
    $check($stored($ticketId) === 'Adult at Workshop', 'Changing the Ticket Title Format uses the primary site’s names: ' . $stored($ticketId));

    // Enabling an event type for the primary site doesn't copy its events there until they're next saved. A new format saved
    // along with it has to find them where they are.
    [$typeId, $eventId, , , $ticketId] = $create('descriptionsAddedSite', [$otherSiteId]);
    $type = Events::$plugin->getEventTypes()->getEventTypeById($typeId);
    $type->setSiteSettings([
        $primarySiteId => new EventTypeSite(['siteId' => $primarySiteId, 'hasUrls' => false]),
        $otherSiteId => new EventTypeSite(['siteId' => $otherSiteId, 'hasUrls' => false]),
    ]);
    $type->ticketTitleFormat = '{type.title} at {event.title}';
    $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The event type can be enabled for the primary site.');
    (new UpdateTicketDescriptions(['eventTypeId' => $type->id]))->execute($app->queue);
    $check(Event::find()->id($eventId)->siteId($primarySiteId)->status(null)->one() === null, 'The event isn’t on the primary site yet.');
    $check($stored($ticketId) === 'Adult at Workshop', 'A new format saved with the primary site updates the stored description: ' . $stored($ticketId));
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks ticket description other site checks on PHP " . PHP_VERSION . ".\n";
