<?php

use craft\db\Query;
use craft\db\Table;
use craft\models\Site;
use craft\queue\jobs\UpdateSearchIndex;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\Events;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// Tickets and purchased tickets aren't localized, but their event, session and ticket type are. The control panel and the
// queue use the primary site, where an event type might not be enabled, so those are loaded from a site they're on.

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

$siteA = $app->sites->getPrimarySite();
$siteB = null;

foreach ($app->sites->getAllSites() as $site) {
    if (!$site->primary) {
        $siteB = $site;
        break;
    }
}

if (!$siteB) {
    echo json_encode(['skipped' => 'A second site is required.']), "\n";
    return;
}

$app->projectConfig->writeYamlAutomatically = false;
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$service = Events::$plugin->getEventTypes();
$newType = static function(string $name, array $sites) use ($service, $check): EventType {
    $handle = 'otherSite' . $name . random_int(1000, 9999);
    $eventType = new EventType(['name' => $handle, 'handle' => $handle, 'ticketTitleFormat' => '{event.title} {type.title}', 'purchasedTicketTitleFormat' => '{event.title} / {ticketType.title}']);
    $eventType->setSiteSettings(array_combine(array_column($sites, 'id'), array_map(static fn($site) => new EventTypeSite(['siteId' => $site->id, 'hasUrls' => false]), $sites)));
    $check($service->saveEventType($eventType), "The $name event type can be saved.");

    return $service->getEventTypeByHandle($handle);
};
// Creates an event with one ticket, sold once, and returns the IDs of the event, ticket and purchased ticket.
$newEvent = static function(string $title, EventType $eventType, $site) use ($save, $check): array {
    $event = new Event(['title' => $title, 'typeId' => $eventType->id, 'siteId' => $site->id, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $site->id, 'startDate' => new DateTime('+1 month 10:00'), 'endDate' => new DateTime('+1 month 12:00')]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $site->id, 'title' => 'Adult', 'price' => 25, 'capacity' => 20]));
    Event::find()->id($event->id)->siteId($site->id)->status(null)->one()->updateTickets();
    $ticketIds = Ticket::find()->eventId($event->id)->status(null)->ids();
    $check(count($ticketIds) === 1, "The $title event has one ticket.");
    $row = (new Query())->from('{{%events_tickets}}')->where(['id' => $ticketIds[0]])->one();
    $purchased = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $row['sessionId'], 'ticketTypeId' => $row['typeId'], 'ticketId' => $ticketIds[0], 'checkedIn' => false]);
    $save($purchased);

    return [(int)$event->id, (int)$ticketIds[0], (int)$purchased->id];
};
$sites = static fn($element): array => [$element?->getEvent()?->siteId, $element?->getSession()?->siteId, ($element instanceof Ticket ? $element->getType() : $element?->getTicketType())?->siteId];
$keywords = static function(int $id, string $elementType) use ($app): string {
    (new UpdateSearchIndex(['elementType' => $elementType, 'elementId' => $id, 'fieldHandles' => []]))->execute($app->queue);

    return implode('|', (new Query())->select(['keywords'])->from(Table::SEARCHINDEX)->where(['elementId' => $id])->column());
};
// How many queries a query's results take, once anything Craft remembers for the request has been loaded.
$app->db->enableProfiling = true;
$logger = Yii::getLogger();
$logger->flushInterval = PHP_INT_MAX;
$countQueries = static function(callable $query) use ($logger): int {
    $query()->all();
    $logger->messages = [];
    $query()->all();

    return count($logger->getProfiling(['yii\db\Command::query']));
};
$transaction = $app->db->beginTransaction();

try {
    $bothType = $newType('Both', [$siteA, $siteB]);
    $onlyBType = $newType('OnlyB', [$siteB]);
    [$bothId, $bothTicket, $bothPurchased] = $newEvent('Both', $bothType, $siteA);
    [$onlyBId, $onlyBTicket, $onlyBPurchased] = $newEvent('Second only', $onlyBType, $siteB);
    $event = Event::find()->id($bothId)->siteId($siteB->id)->one();
    $event->title = 'Both on second';
    $save($event);

    // From the primary site, through a query and one at a time.
    $app->sites->setCurrentSite($siteA);
    $lists = [
        'A list' => static fn(string $class, array $ids) => $class::find()->id($ids)->status(null)->indexBy('id')->all(),
        'A batch' => static fn(string $class, array $ids) => array_column(iterator_to_array($class::find()->id($ids)->status(null)->each()), null, 'id'),
        'A single lookup' => static fn(string $class, array $ids) => array_combine($ids, array_map(static fn(int $id) => $app->elements->getElementById($id, $class), $ids)),
        'A new object' => static fn(string $class, array $ids) => array_combine($ids, array_map(static function(int $id) use ($class) {
            $row = (new Query())->from($class === Ticket::class ? '{{%events_tickets}}' : '{{%events_purchased_tickets}}')->where(['id' => $id])->one();

            return new $class($class === Ticket::class ? ['id' => $id, 'eventId' => (int)$row['eventId'], 'sessionId' => (int)$row['sessionId'], 'typeId' => (int)$row['typeId']] : ['eventId' => (int)$row['eventId'], 'sessionId' => (int)$row['sessionId'], 'ticketTypeId' => (int)$row['ticketTypeId'], 'ticketId' => (int)$row['ticketId']]);
        }, $ids)),
    ];

    foreach ($lists as $label => $list) {
        $purchased = $list(PurchasedTicket::class, [$bothPurchased, $onlyBPurchased]);
        $check($purchased[$onlyBPurchased]->title === 'Second only / Adult' && $sites($purchased[$onlyBPurchased]) === [$siteB->id, $siteB->id, $siteB->id], "$label names a purchased ticket after its event on the second site: " . json_encode([$purchased[$onlyBPurchased]->title, $sites($purchased[$onlyBPurchased])]));
        $check($purchased[$onlyBPurchased]->getTicket()?->title === 'Second only Adult', "$label has the purchased ticket’s ticket: " . json_encode($purchased[$onlyBPurchased]->getTicket()?->title));
        $check($purchased[$bothPurchased]->title === 'Both / Adult' && $sites($purchased[$bothPurchased]) === [$siteA->id, $siteA->id, $siteA->id], "$label keeps an event that’s on the current site there: " . json_encode($purchased[$bothPurchased]->title));
        $tickets = $list(Ticket::class, [$bothTicket, $onlyBTicket]);
        $check($tickets[$onlyBTicket]->title === 'Second only Adult' && $tickets[$onlyBTicket]->getStatus() === Ticket::STATUS_ENABLED && $sites($tickets[$onlyBTicket]) === [$siteB->id, $siteB->id, $siteB->id], "$label names a ticket after its event on the second site: " . json_encode([$tickets[$onlyBTicket]->title, $tickets[$onlyBTicket]->getStatus()]));
        $check($tickets[$bothTicket]->title === 'Both Adult' && $sites($tickets[$bothTicket]) === [$siteA->id, $siteA->id, $siteA->id], "$label keeps a ticket for the current site there: " . json_encode($tickets[$bothTicket]->title));
    }

    // Each site still uses its own content first.
    $app->sites->setCurrentSite($siteB);
    $purchased = PurchasedTicket::find()->id([$bothPurchased, $onlyBPurchased])->status(null)->indexBy('id')->all();
    $check($purchased[$bothPurchased]->title === 'Both on second / Adult' && $purchased[$onlyBPurchased]->title === 'Second only / Adult', 'The second site uses its own titles: ' . json_encode(array_column($purchased, 'title')));
    $check(Ticket::find()->id($onlyBTicket)->one()->getIsAvailable(), 'The second site’s ticket is on sale there.');
    $app->sites->setCurrentSite($siteA);

    // It's named on the primary site, but only sold on its own.
    $check(!Ticket::find()->id($onlyBTicket)->one()->getIsAvailable(), 'It isn’t on sale on the primary site.');
    $check(Ticket::find()->id($bothTicket)->one()->getIsAvailable(), 'A ticket for both sites is on sale on the primary site.');
    $app->request->setIsCpRequest(true);
    $check(!Ticket::find()->id($onlyBTicket)->one()->getIsAvailable(), 'The control panel, which is on the primary site, can’t sell it either.');
    $app->request->setIsCpRequest(false);

    // Availability is for the site the visitor is on, where a cart looks the ticket up by its ID. `hasEvent` can load the event
    // from the site its criteria match on instead.
    $setSites = static function(string $class, int $id, bool $onA) use ($save, $siteA, $siteB): void {
        $element = $class::find()->id($id)->siteId($siteA->id)->status(null)->one();
        $element->setEnabledForSite([$siteA->id => $onA, $siteB->id => true]);
        $save($element);
    };
    $available = static function(int $ticketId, ?string $title = null) use ($app, $siteB): array {
        $found = Ticket::find()->id($ticketId)->hasEvent(array_filter(['siteId' => $siteB->id, 'title' => $title]))->one();

        return [$found?->getIsAvailable(), $app->elements->getElementById($ticketId, Ticket::class)->getIsAvailable()];
    };
    [$offId, $offTicket] = $newEvent('Off here', $bothType, $siteA);
    $setSites(Event::class, $offId, false);
    $check($available($offTicket) === [false, false], 'A ticket isn’t on sale where its event is disabled, wherever `hasEvent` finds it: ' . json_encode($available($offTicket)));
    $check($available($bothTicket, 'Both on second') === [true, true], 'A ticket is on sale where its event is live, even if `hasEvent` only matches the event on another site: ' . json_encode($available($bothTicket, 'Both on second')));
    $sessionId = Session::find()->ownerId($bothId)->ids()[0];
    $setSites(Session::class, $sessionId, false);
    $check($available($bothTicket, 'Both on second') === [false, false], 'A ticket isn’t on sale where its session is disabled: ' . json_encode($available($bothTicket, 'Both on second')));
    $setSites(Session::class, $sessionId, true);

    // Enabling an event type for a site copies its events there through the queue, so they aren't on it at first.
    $lateType = $newType('Late', [$siteB]);
    [$lateId, $lateTicket] = $newEvent('Late', $lateType, $siteB);
    $lateType->setSiteSettings($lateType->getSiteSettings() + [$siteA->id => new EventTypeSite(['siteId' => $siteA->id, 'hasUrls' => false, 'enabledByDefault' => false])]);
    $check($service->saveEventType($lateType) && isset($service->getEventTypeById($lateType->id)->getSiteSettings()[$siteA->id]), 'The event type can be enabled for the primary site.');
    $check(!Event::find()->id($lateId)->siteId($siteA->id)->status(null)->exists() && !Ticket::find()->id($lateTicket)->one()->getIsAvailable(), 'A ticket isn’t on sale on a site its event hasn’t been copied to.');
    $app->sites->setCurrentSite($siteB);
    $check(Ticket::find()->id($lateTicket)->one()->getIsAvailable(), 'It’s still on sale on the event’s own site.');
    $app->sites->setCurrentSite($siteA);

    // The queue updates search indexes from the primary site.
    foreach (['purchased ticket' => [$onlyBPurchased, PurchasedTicket::class], 'ticket' => [$onlyBTicket, Ticket::class]] as $label => [$id, $class]) {
        $words = $keywords($id, $class);
        $check(str_contains($words, 'second only') && str_contains($words, 'adult') && !preg_match("/ticket \d/", $words), "The $label is indexed by its event and ticket: $words");
    }

    // The Purchased Tickets index lists the events and sessions of every site.
    $sources = array_filter(PurchasedTicket::sources('index'), static fn(array $source) => isset($source['key']));
    $source = $sources["eventType:$onlyBType->uid:event:$onlyBId"] ?? null;
    $check(($source['label'] ?? null) === 'Second only' && count($source['nested'] ?? []) === 1, 'The sidebar lists the second site’s event and its session: ' . json_encode($source));
    $source = $sources["eventType:$bothType->uid:event:$bothId"] ?? null;
    $check(($source['label'] ?? null) === 'Both' && count($source['nested'] ?? []) === 1, 'An event on both sites is listed once, with the current site’s title: ' . json_encode($source));

    // Looking on other sites only takes queries when something isn't on the current one.
    $one = $countQueries(static fn() => PurchasedTicket::find()->id($bothPurchased)->status(null));
    [, , $secondPurchased] = $newEvent('Both again', $bothType, $siteA);
    $check($countQueries(static fn() => PurchasedTicket::find()->id([$bothPurchased, $secondPurchased])->status(null)) === $one, 'Purchased tickets for the current site take the same number of queries for any number.');
    $other = $countQueries(static fn() => PurchasedTicket::find()->id($onlyBPurchased)->status(null));
    [$laterId, , $laterPurchased] = $newEvent('Second again', $onlyBType, $siteB);
    $many = $countQueries(static fn() => PurchasedTicket::find()->id([$bothPurchased, $onlyBPurchased, $laterPurchased])->status(null));
    $check($other === $one + 3 && $many === $other, "Other sites take one more for each kind of element, however many there are: $one, $other, $many");

    // Every part comes from the same site when there's more than one to choose from.
    $siteC = new Site(['groupId' => $siteB->groupId, 'name' => 'Third site', 'handle' => 'otherSiteThird', 'language' => 'fr-FR', 'hasUrls' => false]);
    $check($app->sites->saveSite($siteC), 'A third site can be saved: ' . json_encode($siteC->getErrors()));
    [$threeId, , $threePurchased] = $newEvent('Later sites', $newType('LaterSites', [$siteB, $siteC]), $siteB);
    $check($sites(PurchasedTicket::find()->id($threePurchased)->status(null)->one()) === [$siteB->id, $siteB->id, $siteB->id], 'The first of the event’s sites is used.');

    // A preview of an event that isn't on the current site shows its draft in the live event's place.
    $event = Event::find()->id($threeId)->siteId($siteB->id)->one();
    $draft = $app->drafts->createDraft($event, null, null, null, ['title' => 'Later sites edited']);
    $draft = Event::find()->draftId($draft->draftId)->siteId($siteB->id)->status(null)->one();
    $app->elements->setPlaceholderElement($draft);
    $check(PurchasedTicket::find()->id($threePurchased)->status(null)->one()->title === 'Later sites edited / Adult', 'A purchased ticket is named after the draft being previewed on its own site.');
    $ticket = Ticket::find()->eventId($threeId)->one();
    $check($ticket?->getEvent() === $draft && !$ticket->getIsAvailable(), 'So is its ticket, which can’t be bought.');

    // Nothing brings back an event in the trash.
    $check($app->elements->deleteElement(Event::find()->id($laterId)->siteId($siteB->id)->one()), 'Trash an event.');
    $purchased = PurchasedTicket::find()->id($laterPurchased)->status(null)->one();
    $check($purchased->getEvent() === null && $purchased->getSession() === null, 'A trashed event isn’t loaded.');
    $logger->messages = [];
    $purchased->getEvent();
    $check(count($logger->getProfiling(['yii\db\Command::query'])) === 1, 'Looking for a parent that’s in the trash takes one query.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks other site parent checks on PHP " . PHP_VERSION . ".\n";
