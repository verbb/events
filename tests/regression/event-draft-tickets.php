<?php

use craft\db\Table;
use craft\elements\User;
use craft\helpers\Db;
use verbb\events\Events;
use verbb\events\elements\Event;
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

    echo "Passed $checks event draft ticket checks on PHP " . PHP_VERSION . ".\n";
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}
