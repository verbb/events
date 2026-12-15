<?php

use craft\db\Query;
use craft\db\Table;
use craft\helpers\Search;
use craft\queue\jobs\UpdateSearchIndex;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// Tickets and purchased tickets are indexed by their event's title and their ticket's name, which includes the
// session and ticket type. Renaming or rescheduling any of those queues a search index update for the affected
// tickets and purchased tickets, without saving them again.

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
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$site = $app->sites->getPrimarySite();
$siteId = $site->id;
$app->sites->setCurrentSite($siteId);
$app->projectConfig->writeYamlAutomatically = false;
$admin = \craft\elements\User::find()->admin()->one();
$app->getUser()->setIdentity($admin);

$keywords = static fn(int $id, ?int $inSiteId = null): string => implode(' | ', (new Query())->select('keywords')->from(Table::SEARCHINDEX)->where(['elementId' => $id, 'siteId' => $inSiteId ?? $siteId])->column());
$normalize = static fn(string $text): string => Search::normalizeKeywords($text, [], true, $site->language);
$lastJobId = static fn(): int => (int)(new Query())->from(Table::QUEUE)->max('[[id]]');

// The search index jobs queued since a given job, as Craft's queue would run them
$jobsSince = static function(int $since): array {
    $jobs = array_map(static fn($job) => unserialize(is_resource($job) ? stream_get_contents($job) : $job), (new Query())->select('job')->from(Table::QUEUE)->where(['>', 'id', $since])->orderBy(['id' => SORT_ASC])->column());

    return array_values(array_filter($jobs, static fn($job) => $job instanceof UpdateSearchIndex));
};
$runJobs = static function(array $jobs) use ($app): void {
    foreach ($jobs as $job) {
        $job->execute($app->queue);
    }
};
$queuedIds = static function(array $jobs, string $elementType): array {
    $ids = [];

    foreach ($jobs as $job) {
        if ($job->elementType === $elementType && !$job->queued) {
            array_push($ids, ...(array)$job->elementId);
        }
    }

    sort($ids);

    return $ids;
};
$dateUpdated = static fn(array $ids): array => (new Query())->select(['dateUpdated', 'id'])->from(Table::ELEMENTS)->where(['id' => $ids])->indexBy('id')->column();

$transaction = $app->db->beginTransaction();

try {
    $since = $lastJobId();
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Spring Gala', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('2031-03-10 10:00'), 'endDate' => new DateTime('2031-03-10 12:00')]);
    $save($session);
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'General', 'price' => 25, 'capacity' => 20]);
    $save($ticketType);
    $event->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->one();
    $purchased = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $session->id, 'ticketId' => $ticket->id, 'ticketTypeId' => $ticketType->id, 'checkedIn' => false]);
    $save($purchased);

    // A purchased ticket whose ticket has gone still carries its event
    $orphan = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $session->id, 'ticketTypeId' => $ticketType->id, 'checkedIn' => false]);
    $save($orphan);
    $runJobs($jobsSince($since));

    $check(str_contains($keywords($ticket->id), 'spring gala') && str_contains($keywords($ticket->id), 'general'), 'The ticket starts indexed by its event and ticket type: ' . $keywords($ticket->id));
    $check(str_contains($keywords($purchased->id), 'spring gala') && str_contains($keywords($purchased->id), 'general'), 'The purchased ticket starts indexed by its event and ticket: ' . $keywords($purchased->id));
    $oldDate = $normalize(Ticket::find()->id($ticket->id)->one()->getSession()->title);
    $check(str_contains($keywords($ticket->id), $oldDate), "The ticket starts indexed by its session “{$oldDate}”.");

    $ids = [$ticket->id, $purchased->id, $orphan->id];
    $before = $dateUpdated($ids);
    sleep(1);

    // Renaming the event
    $since = $lastJobId();
    $event = Event::find()->id($event->id)->status(null)->one();
    $event->title = 'Harbour Cruise';
    $save($event);
    $jobs = $jobsSince($since);
    $check($queuedIds($jobs, Ticket::class) === [$ticket->id], 'Renaming the event queues a search update for its ticket: ' . json_encode($queuedIds($jobs, Ticket::class)));
    $check($queuedIds($jobs, PurchasedTicket::class) === [$purchased->id, $orphan->id], 'Renaming the event queues a search update for its purchased tickets: ' . json_encode($queuedIds($jobs, PurchasedTicket::class)));
    $runJobs($jobs);

    foreach (['ticket' => $ticket->id, 'purchased ticket' => $purchased->id, 'purchased ticket without its ticket' => $orphan->id] as $label => $id) {
        $check(str_contains($keywords($id), 'harbour cruise') && !str_contains($keywords($id), 'spring gala'), "The $label is found by the event’s new title, not its old one: " . $keywords($id));
    }

    // Renaming the ticket type
    $since = $lastJobId();
    $ticketType = TicketType::find()->id($ticketType->id)->status(null)->one();
    $ticketType->title = 'Balcony';
    $save($ticketType);
    $jobs = $jobsSince($since);
    $check($queuedIds($jobs, Ticket::class) === [$ticket->id] && $queuedIds($jobs, PurchasedTicket::class) === [$purchased->id], 'Renaming the ticket type queues a search update for its ticket and purchased ticket: ' . json_encode([$queuedIds($jobs, Ticket::class), $queuedIds($jobs, PurchasedTicket::class)]));
    $runJobs($jobs);
    $check(str_contains($keywords($ticket->id), 'balcony') && !str_contains($keywords($ticket->id), 'general'), 'The ticket is found by the ticket type’s new title: ' . $keywords($ticket->id));
    $check(str_contains($keywords($purchased->id), 'balcony') && !str_contains($keywords($purchased->id), 'general'), 'The purchased ticket is found by the ticket type’s new title: ' . $keywords($purchased->id));

    // Rescheduling the session
    $since = $lastJobId();
    $session = Session::find()->id($session->id)->status(null)->one();
    $session->startDate = new DateTime('2031-04-21 10:00');
    $session->endDate = new DateTime('2031-04-21 12:00');
    $save($session);
    $jobs = $jobsSince($since);
    $check($queuedIds($jobs, Ticket::class) === [$ticket->id] && $queuedIds($jobs, PurchasedTicket::class) === [$purchased->id], 'Rescheduling the session queues a search update for its ticket and purchased ticket: ' . json_encode([$queuedIds($jobs, Ticket::class), $queuedIds($jobs, PurchasedTicket::class)]));
    $runJobs($jobs);
    $newDate = $normalize(Ticket::find()->id($ticket->id)->one()->getSession()->title);
    $check($newDate !== $oldDate, 'The session’s title changes with its date.');

    foreach (['ticket' => $ticket->id, 'purchased ticket' => $purchased->id] as $label => $id) {
        $check(str_contains($keywords($id), $newDate) && !str_contains($keywords($id), $oldDate), "The $label is found by the session’s new date “{$newDate}”, not “{$oldDate}”: " . $keywords($id));
    }

    // Nothing was saved again to get there
    $check($dateUpdated($ids) === $before, 'The tickets and purchased tickets weren’t saved again: ' . json_encode([$before, $dateUpdated($ids)]));

    // Saves that change nothing in a ticket's name, and drafts, queue nothing
    $since = $lastJobId();
    $save(Event::find()->id($event->id)->status(null)->one());
    $save(Session::find()->id($session->id)->status(null)->one());
    $save(TicketType::find()->id($ticketType->id)->status(null)->one());
    $draft = $app->getDrafts()->createDraft(Event::find()->id($event->id)->status(null)->one(), $admin->id, null, null, [], true);
    $draft->title = 'Harbour Cruise (draft)';
    $save($draft);
    $jobs = $jobsSince($since);
    $check($queuedIds($jobs, Ticket::class) === [] && $queuedIds($jobs, PurchasedTicket::class) === [], 'Saving without a rename, or saving a draft, queues no ticket search updates: ' . json_encode([$queuedIds($jobs, Ticket::class), $queuedIds($jobs, PurchasedTicket::class)]));

    // Applying a draft that renames the event
    $since = $lastJobId();
    $app->getDrafts()->applyDraft($draft);
    $jobs = $jobsSince($since);
    $check($queuedIds($jobs, Ticket::class) === [$ticket->id] && $queuedIds($jobs, PurchasedTicket::class) === [$purchased->id, $orphan->id], 'Applying a draft that renames the event queues a search update: ' . json_encode([$queuedIds($jobs, Ticket::class), $queuedIds($jobs, PurchasedTicket::class)]));
    $runJobs($jobs);
    $check(str_contains($keywords($purchased->id), 'harbour cruise draft'), 'The purchased ticket is found by the applied title: ' . $keywords($purchased->id));

    // Only attributes are indexed again, as the tickets' custom fields haven't changed
    $check($jobs && array_filter($jobs, static fn($job) => $job->fieldHandles !== []) === [], 'The search updates leave custom field keywords alone.');

    // An event whose type isn't enabled for the primary site is edited in another site, which the control panel makes
    // the current site. Its tickets and purchased tickets aren't localized and are kept in the primary site, so
    // renaming the event or its ticket type there still has to find them.
    $otherSite = array_values(array_filter($app->sites->getAllSites(), static fn($s) => !$s->primary))[0] ?? null;
    $check($otherSite !== null, 'A second site is required.');
    $otherType = new EventType(['name' => 'Second site only', 'handle' => 'ticketSearchSecondSite']);
    $otherType->setSiteSettings([$otherSite->id => new EventTypeSite(['siteId' => $otherSite->id, 'hasUrls' => false])]);
    $check(Events::$plugin->getEventTypes()->saveEventType($otherType), 'An event type for the second site only can be saved.');
    $app->sites->setCurrentSite($otherSite);
    $otherEvent = new Event(['typeId' => $otherType->id, 'siteId' => $otherSite->id, 'title' => 'Winter Market', 'postDate' => new DateTime('-1 day')]);
    $save($otherEvent);
    $otherSession = new Session(['primaryOwner' => $otherEvent, 'owner' => $otherEvent, 'siteId' => $otherSite->id, 'startDate' => new DateTime('2031-06-01 10:00'), 'endDate' => new DateTime('2031-06-01 12:00')]);
    $save($otherSession);
    $otherTicketType = new TicketType(['primaryOwner' => $otherEvent, 'owner' => $otherEvent, 'siteId' => $otherSite->id, 'title' => 'Stall', 'price' => 5, 'capacity' => 10]);
    $save($otherTicketType);
    Event::find()->id($otherEvent->id)->siteId($otherSite->id)->status(null)->one()->updateTickets();
    $otherTicket = Ticket::find()->eventId($otherEvent->id)->siteId('*')->status(null)->one();
    $ticketSites = (new Query())->select('siteId')->from(Table::ELEMENTS_SITES)->where(['elementId' => $otherTicket?->id])->column();
    $check($otherTicket && array_map('intval', $ticketSites) === [$siteId], 'The second site’s event has a ticket, kept in the primary site: ' . json_encode($ticketSites));
    $otherPurchased = new PurchasedTicket(['eventId' => $otherEvent->id, 'sessionId' => $otherSession->id, 'ticketId' => $otherTicket->id, 'ticketTypeId' => $otherTicketType->id, 'checkedIn' => false]);
    $save($otherPurchased);
    $runJobs($jobsSince($since));

    $since = $lastJobId();
    $otherEvent = Event::find()->id($otherEvent->id)->siteId($otherSite->id)->status(null)->one();
    $otherEvent->title = 'Summer Market';
    $save($otherEvent);
    $jobs = $jobsSince($since);
    $check($queuedIds($jobs, Ticket::class) === [$otherTicket->id] && $queuedIds($jobs, PurchasedTicket::class) === [$otherPurchased->id], 'Renaming an event of a type only on the second site queues a search update for its ticket and purchased ticket: ' . json_encode([$queuedIds($jobs, Ticket::class), $queuedIds($jobs, PurchasedTicket::class)]));
    $runJobs($jobs);

    foreach (['ticket' => $otherTicket->id, 'purchased ticket' => $otherPurchased->id] as $label => $id) {
        $check(str_contains($keywords($id), 'summer market') && !str_contains($keywords($id), 'winter market'), "The second site’s $label is found by the event’s new title: " . $keywords($id));
    }

    $since = $lastJobId();
    $otherTicketType = TicketType::find()->id($otherTicketType->id)->siteId($otherSite->id)->status(null)->one();
    $otherTicketType->title = 'Pitch';
    $save($otherTicketType);
    $jobs = $jobsSince($since);
    $check($queuedIds($jobs, Ticket::class) === [$otherTicket->id] && $queuedIds($jobs, PurchasedTicket::class) === [$otherPurchased->id], 'Renaming a ticket type of the second site’s event queues a search update for its ticket and purchased ticket: ' . json_encode([$queuedIds($jobs, Ticket::class), $queuedIds($jobs, PurchasedTicket::class)]));
    $app->sites->setCurrentSite($siteId);
} finally {
    $transaction->rollBack();
}

echo "Passed $checks ticket search rename checks on PHP " . PHP_VERSION . ".\n";
