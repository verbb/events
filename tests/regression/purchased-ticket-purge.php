<?php

use craft\db\Query;
use craft\db\Table;
use craft\elements\db\ElementQuery;
use craft\events\PopulateElementEvent;
use craft\helpers\Db;
use craft\services\Gc;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\elements\db\PurchasedTicketQuery;
use yii\base\Event as YiiEvent;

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
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$service = Events::$plugin->getPurchasedTickets();
$settings = Events::$plugin->getSettings();
$previousRetention = $settings->purchasedTicketTrashRetentionDays;

// Counts purchased ticket elements created from query results, to show which trashed rows a purge loads.
$loaded = 0;
$countLoaded = static function(PopulateElementEvent $event) use (&$loaded): void {
    if ($event->element instanceof PurchasedTicket) {
        $loaded++;
    }
};

// An event with one ticket and purchases trashed the given number of days ago (null keeps a purchase active).
$fixture = static function(string $title, array $ages) use ($app, $type, $siteId, $save): array {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+1 month'), 'endDate' => new DateTime('+1 month +2 hours')]);
    $save($session);
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Standard', 'price' => 0, 'capacity' => null]);
    $save($ticketType);
    $event->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->siteId($siteId)->one();
    $ids = [];

    foreach ($ages as $key => $age) {
        $purchase = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $session->id, 'ticketId' => $ticket->id, 'ticketTypeId' => $ticketType->id]);
        $save($purchase);
        $ids[$key] = $purchase->id;

        if ($age !== null) {
            if (!$app->elements->deleteElement($purchase)) {
                throw new RuntimeException('Fixture trash failed.');
            }

            $app->db->createCommand()->update(Table::ELEMENTS, ['dateDeleted' => Db::prepareDateForDb(new DateTime($age))], ['id' => $purchase->id])->execute();
        }
    }

    return [$event, $ids];
};
$exists = static fn(int $id): bool => (new Query())->from(Table::ELEMENTS)->where(['id' => $id])->exists();
$trashed = static fn(int $id): bool => (new Query())->from(Table::ELEMENTS)->where(['id' => $id])->andWhere(['not', ['dateDeleted' => null]])->exists();

$transaction = $app->db->beginTransaction();
YiiEvent::on(PurchasedTicketQuery::class, ElementQuery::EVENT_AFTER_POPULATE_ELEMENT, $countLoaded);

try {
    $ages = [
        'oldest' => '-90 days',
        'old' => '-40 days',
        'edge' => '-30 days -1 minute',
        'recent' => '-30 days +1 hour',
        'new' => '-5 days',
        'today' => '-1 minute',
        'active' => null,
    ];
    [$event, $ids] = $fixture('Purge regression', $ages);
    [$other, $otherIds] = $fixture('Purge regression other event', ['old' => '-40 days', 'new' => '-5 days', 'active' => null]);
    $old = [$ids['oldest'], $ids['old'], $ids['edge']];

    // A dry run lists exactly the purchases trashed before the cut-off, oldest first, and counts the rest as skipped.
    $loaded = 0;
    $result = $service->purgeTrashedPurchasedTickets(['dryRun' => true, 'eventId' => $event->id, 'olderThanDays' => 30]);
    $check($result['purchasedTicketIds'] === $old, 'A dry run must list the purchases trashed before the retention cut-off, oldest first: ' . json_encode($result));
    $check($result['purged'] === 0 && $result['skipped'] === 3, 'A dry run must purge nothing and count newer trash as skipped: ' . json_encode($result));
    $check(!array_filter([...$old, $ids['recent'], $ids['new'], $ids['today']], static fn($id) => !$trashed($id)), 'A dry run must leave every purchase in the trash.');
    $check($loaded <= count($old), "A retention purge must not load trash it keeps (loaded $loaded purchased tickets for " . count($old) . ' old enough to purge).');

    // A real purge hard-deletes only those, scoped to the event.
    $loaded = 0;
    $result = $service->purgeTrashedPurchasedTickets(['eventId' => $event->id, 'olderThanDays' => 30]);
    $check($result['purchasedTicketIds'] === $old && $result['purged'] === 3 && $result['skipped'] === 3, 'A retention purge must delete exactly the old trash: ' . json_encode($result));
    $check(!array_filter($old, $exists), 'Purged purchases must be hard-deleted.');
    $check($trashed($ids['recent']) && $trashed($ids['new']) && $trashed($ids['today']), 'Newer trash must stay in the trash.');
    $check($exists($ids['active']) && !$trashed($ids['active']), 'Active purchases must be untouched.');
    $check($trashed($otherIds['old']) && $trashed($otherIds['new']), 'An event filter must leave other events’ trash alone.');
    $check($loaded <= count($old), "A retention purge must not load trash it keeps (loaded $loaded purchased tickets for " . count($old) . ' old enough to purge).');

    // Garbage collection purges with the retention setting across all events.
    $settings->purchasedTicketTrashRetentionDays = 30;
    $loaded = 0;
    $app->getGc()->trigger(Gc::EVENT_RUN);
    $check(!$exists($otherIds['old']) && $trashed($otherIds['new']), 'Garbage collection must purge only trash older than the retention period.');
    $check($trashed($ids['recent']) && $trashed($ids['new']) && $trashed($ids['today']), 'Garbage collection must keep newer trash.');
    $check($loaded <= 1, "Garbage collection must not load trash it keeps (loaded $loaded purchased tickets for 1 old enough to purge).");

    // A zero or missing retention purges the whole (filtered) trash, as the console command does by default.
    $result = $service->purgeTrashedPurchasedTickets(['dryRun' => true, 'eventId' => $event->id, 'olderThanDays' => 0]);
    $check($result['purchasedTicketIds'] === [$ids['recent'], $ids['new'], $ids['today']] && $result['skipped'] === 0, 'A zero retention must list all trash: ' . json_encode($result));
    $result = $service->purgeTrashedPurchasedTickets(['eventId' => $event->id]);
    $check($result['purged'] === 3 && $result['skipped'] === 0 && !$exists($ids['recent']) && !$exists($ids['new']) && !$exists($ids['today']), 'Purging without a retention must delete all of the event’s trash: ' . json_encode($result));
    $check($exists($ids['active']) && $trashed($otherIds['new']), 'Purging one event must leave active purchases and other events alone.');
} finally {
    YiiEvent::off(PurchasedTicketQuery::class, ElementQuery::EVENT_AFTER_POPULATE_ELEMENT, $countLoaded);
    $settings->purchasedTicketTrashRetentionDays = $previousRetention;

    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks purchased ticket purge checks on PHP " . PHP_VERSION . ".\n";
