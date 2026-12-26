<?php

use craft\db\Table;
use craft\elements\User;
use craft\helpers\Db;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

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
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'An explicitly named disposable database is required.');
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0];
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$admin = User::find()->admin()->status(null)->one();
$check($admin !== null, 'An admin user is required.');
$app->projectConfig->writeYamlAutomatically = false;
$ids = static fn($tickets): array => array_map(static fn(Ticket $ticket) => $ticket->id, array_values($tickets->all()));

$transaction = $app->db->beginTransaction();

try {
    // A live event with one session, two ticket types and its tickets generated.
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Draft tickets regression', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+2 months'), 'endDate' => new DateTime('+2 months +2 hours')]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Standard', 'price' => 25]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'VIP', 'price' => 60]));
    $event = Event::find()->id($event->id)->siteId($siteId)->status(null)->one();
    $event->updateTickets();
    $event = Event::find()->id($event->id)->siteId($siteId)->one();
    $check($event !== null && $event->getStatus() === Event::STATUS_LIVE, 'The fixture event is live.');
    $liveTickets = $event->getTickets();
    $check(count($liveTickets) === 2 && $event->getIsAvailable(), 'The live event lists its two tickets and is available.');

    $prices = static fn($tickets): array => array_map(static fn(Ticket $ticket) => $ticket->getPrice(), array_values($tickets->all()));
    $standard = TicketType::find()->ownerId($event->id)->title('Standard')->siteId($siteId)->one();
    $vip = TicketType::find()->ownerId($event->id)->title('VIP')->siteId($siteId)->one();
    $vipTicketIds = array_values(array_filter($ids($liveTickets), static fn($id) => Ticket::find()->id($id)->one()->typeId === $vip->id));

    foreach (['draft' => false, 'provisional draft' => true] as $label => $provisional) {
        $draft = $app->drafts->createDraft($event, $admin->id, null, null, ['title' => 'Draft tickets regression (edited)'], $provisional);
        $draft = Event::find()->draftId($draft->draftId)->provisionalDrafts($provisional)->siteId($siteId)->status(null)->one();
        $check($draft !== null && $draft->getIsDraft() && $draft->title === 'Draft tickets regression (edited)', "The $label exists with its own title.");

        // What a preview of the draft renders. The draft shares the live session and ticket types, so it lists their
        // tickets with prices, bound to the draft so nothing can be bought from it (as the ticket-availability suite pins).
        $check($ids($draft->getTickets()) === $ids($liveTickets), "A $label lists the tickets of the sessions and ticket types it shares (got " . count($draft->getTickets()) . ').');
        $check($prices($draft->getTickets()) === [25.0, 60.0], "A $label shows the tickets’ prices.");
        $check(array_filter($draft->getTickets()->all(), static fn(Ticket $ticket) => $ticket->getEvent() !== $draft) === [], "A {$label}’s tickets belong to the $label.");
        $check(!$draft->getIsAvailable() && count($draft->getAvailableTickets()) === 0, "Nothing can be bought from a $label.");

        // Edit the Standard ticket type's price in the draft, as the CP does: a derivative owned by the draft
        // replaces the shared one. Its tickets aren't generated until the draft is applied, so they aren't listed
        // with the live price.
        $edited = $app->elements->duplicateElement($standard, ['canonicalId' => $standard->id, 'primaryOwner' => $draft, 'owner' => $draft]);
        Db::delete(Table::ELEMENTS_OWNERS, ['elementId' => $standard->id, 'ownerId' => $draft->id]);
        $edited->price = 30;
        $save($edited);
        $draft = Event::find()->id($draft->id)->drafts(null)->provisionalDrafts($provisional)->siteId($siteId)->status(null)->one();
        $typeIds = array_map(static fn(TicketType $ticketType) => $ticketType->id, array_values($draft->getTicketTypes(true)->all()));
        $check(in_array($edited->id, $typeIds) && !in_array($standard->id, $typeIds), "The $label has its own edited Standard ticket type.");
        $check($ids($draft->getTickets()) === $vipTicketIds && $prices($draft->getTickets()) === [60.0], "A $label doesn’t show its edited ticket type’s tickets with the live price (got " . json_encode($prices($draft->getTickets())) . ').');

        // A session added in the draft has no tickets yet, so nothing is listed for it either.
        $save(new Session(['primaryOwner' => $draft, 'owner' => $draft, 'siteId' => $siteId, 'startDate' => new DateTime('+3 months'), 'endDate' => new DateTime('+3 months +2 hours')]));
        $draft = Event::find()->id($draft->id)->drafts(null)->provisionalDrafts($provisional)->siteId($siteId)->status(null)->one();
        $check(count($draft->getSessions(true)) === 2 && $ids($draft->getTickets()) === $vipTicketIds, "A $label lists nothing for a session it added.");
    }

    // The live event's tickets are unaffected by its drafts.
    $event = Event::find()->id($event->id)->siteId($siteId)->one();
    $check($ids($event->getTickets()) === $ids($liveTickets) && $prices($event->getTickets()) === [25.0, 60.0], 'The live event still lists its own tickets with their prices.');
    $check($event->getIsAvailable() && $event->getTickets()->first()->getEvent()->id === $event->id, 'The live event is still available.');

    // An event that has never been published has no tickets to show.
    $new = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Unpublished draft regression']);
    $check($app->drafts->saveElementAsDraft($new, $admin->id, markAsSaved: false), 'An unpublished event draft can be saved.');
    $new = Event::find()->draftId($new->draftId)->siteId($siteId)->status(null)->one();
    $check(count($new->getTickets(true)) === 0 && !$new->getIsAvailable(), 'An unpublished event draft has no tickets.');

    // Craft's Preview shows a draft in place of the live event, so anything that looks up the live event gets the draft.
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Preview tickets regression', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+2 months'), 'endDate' => new DateTime('+2 months +2 hours')]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Standard', 'price' => 25]));
    $event = Event::find()->id($event->id)->siteId($siteId)->status(null)->one();
    $event->updateTickets();
    $event = Event::find()->id($event->id)->siteId($siteId)->one();
    $ticket = $event->getTickets()->first();
    $purchased = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $ticket->sessionId, 'ticketTypeId' => $ticket->typeId, 'ticketId' => $ticket->id, 'checkedIn' => false]);
    $save($purchased);
    $previews = ['an unchanged event' => Event::find()->id($event->id)->siteId($siteId)->one()];

    foreach (['a draft' => false, 'a provisional draft' => true] as $label => $provisional) {
        $draft = $app->drafts->createDraft($event, $admin->id, null, null, ['title' => 'Preview tickets regression (edited)'], $provisional);
        $previews[$label] = Event::find()->draftId($draft->draftId)->provisionalDrafts($provisional)->siteId($siteId)->status(null)->one();
    }

    foreach ($previews as $label => $preview) {
        $app->elements->setPlaceholderElement($preview);

        // A list that eager-loads tickets gets the same object as the page, so it mustn't empty the page's own list
        foreach (['before', 'after'] as $order) {
            $listed = Event::find()->id($event->id)->siteId($siteId)->with(['tickets'])->one();
            $check($listed === $preview && $ids($listed->getTickets()) === [$ticket->id] && $listed->getTickets()->first()->getEvent() === $preview, "An eager-loaded list in a preview of $label has its tickets, $order the event’s own list: " . json_encode($ids($listed->getTickets())));
            $check($ids($preview->getTickets()) === [$ticket->id], "The event’s own list in a preview of $label still has its tickets.");
        }

        $check(Event::find()->id($event->id)->siteId($siteId)->one() === $preview, "A preview of $label takes the live event’s place.");
        $check($ids($preview->getTickets()) === [$ticket->id] && $prices($preview->getTickets()) === [25.0], "A preview of $label lists its tickets with their prices: " . json_encode([$ids($preview->getTickets()), $prices($preview->getTickets())]));
        $queries = [
            'its ID' => Ticket::find()->eventId($event->id),
            'its ID, in any status' => Ticket::find()->eventId($event->id)->status(null),
            '`hasEvent`' => Ticket::find()->hasEvent(['id' => $event->id]),
            'the session' => Ticket::find()->sessionId($ticket->sessionId),
        ];

        foreach ($queries as $criteria => $query) {
            $found = $query->siteId($siteId)->all();
            $check(count($found) === 1 && $found[0]->title === $ticket->title && $found[0]->getStatus() === Ticket::STATUS_ENABLED && $found[0]->getEvent() === $preview, "A template that queries by $criteria in a preview of $label gets the ticket: " . json_encode(array_map(static fn(Ticket $item) => [$item->title, $item->getStatus()], $found)));
        }

        $check($ids($preview->getSessions()->first()->getTickets()) === [$ticket->id], "The sessions in a preview of $label list their tickets.");
        $found = PurchasedTicket::find()->id($purchased->id)->status(null)->one();
        $check($found->getEvent() === $preview && $found->title !== null, "A purchased ticket keeps its event in a preview of $label.");
        $check($preview->getIsAvailable() === !$preview->getIsDraft(), "Tickets can’t be bought in a preview of $label if it’s a draft.");
    }

    // A revision's preview does the same. `event.getTickets()` lists none for a revision, as it isn't what's on sale.
    $revision = Event::find()->revisionId(Event::find()->id($app->revisions->createRevision($event, $admin->id, 'Preview', force: true))->revisions()->siteId($siteId)->status(null)->one()->revisionId)->revisions()->siteId($siteId)->status(null)->one();
    $app->elements->setPlaceholderElement($revision);
    $found = Ticket::find()->eventId($event->id)->siteId($siteId)->all();
    $check(count($found) === 1 && $found[0]->title === $ticket->title && $found[0]->getEvent() === $revision, 'A ticket queried in a preview of a revision keeps its name: ' . json_encode(array_column($found, 'title')));
    $check(!$found[0]->getIsAvailable() && count($revision->getTickets()) === 0, 'Nothing can be bought in a preview of a revision.');

    echo "Passed $checks event draft ticket checks on PHP " . PHP_VERSION . ".\n";
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}
