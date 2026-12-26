<?php

use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\events\InvalidateElementCachesEvent;
use craft\events\PopulateElementsEvent;
use craft\queue\jobs\UpdateSearchIndex;
use craft\services\Elements;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\elements\db\SessionQuery;

// Session titles are rendered from the Session Title Format and the session's shared dates. Every site the session is
// on must get the current title, not only the site it was saved in. Needs a second site the event type is enabled
// for (`seed/second-site.php`).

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
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$otherSiteId = null;

foreach (array_keys($type->getSiteSettings()) as $id) {
    if ((int)$id !== $siteId) {
        $otherSiteId = (int)$id;
        break;
    }
}

$check($otherSiteId !== null, 'A second site enabled for the event type is required (run seed/second-site.php).');
$storedTitle = static fn(int $id, int $site) => (new Query())->select(['title'])->from(Table::ELEMENTS_SITES)->where(['elementId' => $id, 'siteId' => $site])->scalar();
$transaction = $app->db->beginTransaction();

try {
    $check(Events::$plugin->getEventTypes()->getEventTypeById($type->id) === $type, 'The event type instance is shared.');
    $type->sessionTitleFormat = 'Session {startDate|date("Y-m-d H:i")}';
    $type->ticketTitleFormat = '{type.title} - {session.title}';
    $event = new Event(['title' => 'Multi-site session title fixture', 'typeId' => $type->id, 'siteId' => $siteId, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('2027-01-01 09:00'), 'endDate' => new DateTime('2027-01-01 17:00')]);
    $save($session);
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 25, 'capacity' => 20]);
    $save($ticketType);
    $event->updateTickets();

    $expected = static fn(Session $session) => 'Session ' . (clone $session->startDate)->setTimezone(new DateTimeZone($app->getTimeZone()))->format('Y-m-d H:i');
    $check($storedTitle($session->id, $otherSiteId) !== false, 'The session is on the second site.');
    $check($storedTitle($session->id, $otherSiteId) === $expected($session), 'A new session gets its title on the second site: ' . $storedTitle($session->id, $otherSiteId));

    // Move the session from the first site.
    $session = Session::find()->id($session->id)->siteId($siteId)->status(null)->one();
    $session->startDate = new DateTime('2027-02-02 10:00');
    $session->endDate = new DateTime('2027-02-02 12:00');
    $save($session);
    $check($storedTitle($session->id, $siteId) === $expected($session), 'The saved site has the new title.');
    $check($storedTitle($session->id, $otherSiteId) === $expected($session), 'The second site has the new title too: ' . $storedTitle($session->id, $otherSiteId));

    $otherSession = Session::find()->id($session->id)->siteId($otherSiteId)->status(null)->one();
    $check($otherSession->title === $expected($session), 'The session loads with the new title on the second site.');
    $otherTicket = Ticket::find()->eventId($event->id)->siteId($otherSiteId)->status(null)->one();
    $check($otherTicket !== null && str_ends_with($otherTicket->title, $expected($session)), 'The second site’s ticket title follows: ' . ($otherTicket?->title ?? 'none'));

    // A Session Title Format change resaves sessions once each (`siteId` `*`, `unique`), which must reach every site.
    $type->sessionTitleFormat = 'Starts {startDate|date("Y-m-d")}';
    $app->elements->resaveElements(Session::find()->id($session->id)->siteId('*')->unique()->status(null), false, true);
    $check($storedTitle($session->id, $siteId) === 'Starts 2027-02-02', 'The resave renders the new format.');
    $check($storedTitle($session->id, $otherSiteId) === 'Starts 2027-02-02', 'The resave renders the new format on the second site: ' . $storedTitle($session->id, $otherSiteId));

    // Each site's titles use that site's event.
    $otherEvent = Event::find()->id($event->id)->siteId($otherSiteId)->status(null)->one();
    $otherEvent->title = 'Second site title';
    $save($otherEvent);
    $type->sessionTitleFormat = '{event.title} {startDate|date("Y-m-d")}';
    $event = Event::find()->id($event->id)->siteId($siteId)->status(null)->one();
    $added = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('2027-03-03 10:00'), 'endDate' => new DateTime('2027-03-03 12:00')]);
    $save($added);
    $check($storedTitle($added->id, $siteId) === 'Multi-site session title fixture 2027-03-03', 'The saved site uses its own event title.');
    $check($storedTitle($added->id, $otherSiteId) === 'Second site title 2027-03-03', 'A new session uses the second site’s event title there: ' . $storedTitle($added->id, $otherSiteId));

    // The same for a session added in a draft, once the draft is applied.
    $userId = User::find()->admin()->one()->id;
    $draft = $app->drafts->createDraft($event, $userId);
    $drafted = new Session(['primaryOwner' => $draft, 'owner' => $draft, 'siteId' => $siteId, 'startDate' => new DateTime('2027-04-04 10:00'), 'endDate' => new DateTime('2027-04-04 12:00')]);
    $save($drafted);
    $draft = Event::find()->id($draft->id)->drafts(null)->siteId($siteId)->status(null)->one();
    $draft->title = 'Retitled';
    $draft->setDirtyAttributes(['allSessions']);
    $save($draft);
    $app->drafts->applyDraft($draft);
    $titles = static fn(int $site): array => Session::find()->eventId($event->id)->siteId($site)->status(null)->orderBy(['events_sessions.startDate' => SORT_ASC])->collect()->map(static fn(Session $session) => $session->title)->all();
    $check(in_array('Second site title 2027-04-04', $titles($otherSiteId), true), 'A session added in a draft uses the second site’s event title there: ' . json_encode($titles($otherSiteId)));

    // A draft retitled on the first site. Saving it from the second site leaves live sessions on the first site alone, and
    // applying it from there, with sessions marked as changed, gives them the new event title.
    $event = Event::find()->id($event->id)->siteId($siteId)->status(null)->one();
    $draft = $app->drafts->createDraft($event, $userId);
    $draft->title = 'Retitled again';
    $save($draft);
    $draft = Event::find()->id($draft->id)->drafts(null)->siteId($otherSiteId)->status(null)->one();
    $draft->setDirtyAttributes(['sessions', 'allSessions']);
    $save($draft);
    $check($storedTitle($added->id, $siteId) === 'Retitled 2027-03-03', 'Saving a draft from the second site keeps live titles on the first: ' . $storedTitle($added->id, $siteId));
    $draft->applyingDraft = true;
    $draft->setDirtyAttributes(['sessions', 'allSessions']);
    $save($draft);
    $draft->applyingDraft = false;
    $app->drafts->applyDraft($draft);
    $check($storedTitle($added->id, $siteId) === 'Retitled again 2027-03-03', 'Applying from the second site uses the draft’s title on the first: ' . $storedTitle($added->id, $siteId));
    $check($storedTitle($added->id, $otherSiteId) === 'Second site title 2027-03-03', 'The second site keeps its own event title: ' . $storedTitle($added->id, $otherSiteId));

    // Renaming the event updates its sessions' titles, without anything on the sessions being changed.
    $dateUpdated = static fn() => (new Query())->select(['dateUpdated'])->from(Table::ELEMENTS)->where(['id' => $added->id])->scalar();
    $app->db->createCommand()->update(Table::ELEMENTS, ['dateUpdated' => '2026-01-01 00:00:00'], ['id' => $added->id])->execute();
    $lastJobId = (int)(new Query())->from(Table::QUEUE)->max('[[id]]');
    $event = Event::find()->id($event->id)->siteId($siteId)->status(null)->one();
    $event->title = 'Renamed';
    $clears = [];
    $app->elements->on(Elements::EVENT_INVALIDATE_CACHES, static function(InvalidateElementCachesEvent $clearEvent) use (&$clears, $session, $added): void {
        if ($ids = array_intersect([$session->id, $added->id], array_map(static fn(string $tag): int => (int)substr($tag, 9), $clearEvent->tags))) {
            $clears[] = $ids;
        }
    });
    $save($event);
    // Everything here is in one transaction, so the caches are only cleared when it ends
    $check($clears === [], 'The sessions’ caches aren’t cleared until the event’s transaction is over.');
    $renamedIds = [$session->id, $added->id];
    $check($storedTitle($added->id, $siteId) === 'Renamed 2027-03-03', 'Renaming the event updates its session titles: ' . $storedTitle($added->id, $siteId));
    $check($storedTitle($added->id, $otherSiteId) === 'Second site title 2027-03-03', 'Renaming it on one site leaves the other site’s titles: ' . $storedTitle($added->id, $otherSiteId));
    $check($dateUpdated() === '2026-01-01 00:00:00', 'Renaming the event doesn’t save its sessions.');
    $ticket = Ticket::find()->eventId($event->id)->sessionId($session->id)->status(null)->one();
    $check((new Query())->select(['description'])->from('{{%commerce_purchasables}}')->where(['id' => $ticket->id])->scalar() === 'Adult - Renamed 2027-02-02', 'Commerce’s ticket name follows the session’s new title.');
    $indexed = [];
    foreach ((new Query())->select(['job'])->from(Table::QUEUE)->where(['>', 'id', $lastJobId])->column() as $job) {
        $job = $app->getQueue()->serializer->unserialize(is_resource($job) ? stream_get_contents($job) : $job);
        if ($job instanceof UpdateSearchIndex && $job->elementType === Session::class) {
            array_push($indexed, ...(array)$job->elementId);
        }
    }
    $check(in_array($added->id, $indexed, true), 'The renamed sessions are indexed again for search.');

    $otherEvent = Event::find()->id($event->id)->siteId($otherSiteId)->status(null)->one();
    $otherEvent->title = 'Umbenannt';
    $save($otherEvent);
    $check($storedTitle($added->id, $otherSiteId) === 'Umbenannt 2027-03-03' && $storedTitle($added->id, $siteId) === 'Renamed 2027-03-03', 'Renaming it on the second site updates the titles there: ' . $storedTitle($added->id, $otherSiteId));

    // A draft that only changes the event's title
    $event = Event::find()->id($event->id)->siteId($siteId)->status(null)->one();
    $draft = $app->drafts->createDraft($event, $userId);
    $draft->title = 'Renamed in a draft';
    $save($draft);
    $check($storedTitle($added->id, $siteId) === 'Renamed 2027-03-03', 'Renaming the event in a draft leaves live session titles alone.');
    $app->drafts->applyDraft($draft);
    $check($storedTitle($added->id, $siteId) === 'Renamed in a draft 2027-03-03', 'Applying the draft updates the session titles: ' . $storedTitle($added->id, $siteId));

    // Saving the event without changing anything the titles use doesn't write them again.
    $app->db->enableLogging = true;
    Craft::getLogger()->flushInterval = PHP_INT_MAX;
    $titleWrites = static fn(): int => count(array_filter(Craft::getLogger()->messages, static fn(array $message): bool => is_string($message[0]) && preg_match('/^UPDATE \S*elements_sites\S* SET \S*title\S*=/', $message[0]) && preg_match("/elementId\S*=(?:$session->id|$added->id)\b/", $message[0])));
    $written = $titleWrites();
    $save(Event::find()->id($event->id)->siteId($siteId)->status(null)->one());
    $check($titleWrites() === $written, 'Saving the event unchanged writes no session titles.');
    $event = Event::find()->id($event->id)->siteId($siteId)->status(null)->one();
    $event->title = 'Renamed for logging';
    $save($event);
    $check($titleWrites() > $written, 'The check above would notice a title being written.');

    // Someone moves a session once the save has loaded it. Their title is newer, so it's kept.
    $isMoved = false;
    yii\base\Event::on(SessionQuery::class, SessionQuery::EVENT_AFTER_POPULATE_ELEMENTS, static function(PopulateElementsEvent $populateEvent) use (&$isMoved, $app, $added, $siteId): void {
        foreach ($populateEvent->elements as $element) {
            if (!$isMoved && $element instanceof Session && $element->id === $added->id && $element->siteId === $siteId && in_array('_updateSessionTitles', array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)) {
                $isMoved = true;
                $app->db->createCommand()->update(Table::ELEMENTS_SITES, ['title' => 'Moved meanwhile'], ['elementId' => $added->id, 'siteId' => $siteId])->execute();
            }
        }
    });
    $event = Event::find()->id($event->id)->siteId($siteId)->status(null)->one();
    $event->title = 'Renamed meanwhile';
    $save($event);
    $check($isMoved && $storedTitle($added->id, $siteId) === 'Moved meanwhile', 'A title saved while the event is being saved is kept: ' . $storedTitle($added->id, $siteId));
    $check($storedTitle($session->id, $siteId) === 'Renamed meanwhile 2027-02-02', 'The event’s other sessions are updated: ' . $storedTitle($session->id, $siteId));

    // Each site writes dates its own way
    $type->sessionTitleFormat = '{event.title} {startDate|date("short")}';
    $event = Event::find()->id($event->id)->siteId($siteId)->status(null)->one();
    $event->title = 'Renamed with a short date';
    $save($event);

    foreach ([$siteId, $otherSiteId] as $id) {
        $date = $app->getI18n()->getLocaleById($app->sites->getSiteById($id)->language)->getFormatter()->asDate(new DateTime('2027-02-02'), 'short');
        $check(str_ends_with($storedTitle($session->id, $id), " $date"), "Site $id has its own date format: " . $storedTitle($session->id, $id));
    }

    // A format that can't be rendered, such as one with a field that's been removed, leaves the titles alone.
    $title = $storedTitle($session->id, $siteId);
    $type->sessionTitleFormat = '{event.title} {removedField}';
    $event = Event::find()->id($event->id)->siteId($siteId)->status(null)->one();
    $event->title = 'Renamed with a broken format';
    try {
        $save($event);
        $error = null;
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
    $check($error === null, "The event can be saved when its session titles can’t be rendered: $error");
    $check($storedTitle($session->id, $siteId) === $title, 'The session keeps its title: ' . $storedTitle($session->id, $siteId));

    // A format without anything from the event leaves stored titles alone.
    $type->sessionTitleFormat = 'Starts {startDate|date("Y-m-d")}';
    $event = Event::find()->id($event->id)->siteId($siteId)->status(null)->one();
    $event->title = 'Renamed once more';
    $save($event);
    $check($storedTitle($session->id, $siteId) === $title, 'Renaming the event leaves titles alone when their format doesn’t use it.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

$check(($clears[0] ?? []) === $renamedIds, 'Renaming the event clears the caches of all its sessions at once: ' . json_encode($clears));

echo "Passed $checks multi-site session title checks on PHP " . PHP_VERSION . ".\n";
