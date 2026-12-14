<?php

use craft\db\Table;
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
$ints = static fn(array $ids): array => array_map('intval', $ids);

$transaction = $app->db->beginTransaction();

try {
    // Two sessions and two ticket types, so four tickets.
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Ticket query slices', 'postDate' => new DateTime('-1 day')]);
    $save($event);

    foreach ([1, 2] as $month) {
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime("+$month month"), 'endDate' => new DateTime("+$month month +2 hours")]));
    }

    foreach (['A', 'B'] as $title) {
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => $title, 'price' => 0, 'capacity' => 10]));
    }

    $event->updateTickets();
    $query = static fn() => Ticket::find()->eventId($event->id)->status(null);
    $check(count($query()->all()) === 4, 'Two sessions and two ticket types generate four tickets.');

    // Reorder the sessions and ticket types (as the CP's reorder does) so the newest ticket sorts first. Its row is
    // the one a database is least likely to return first without an ORDER BY.
    $newest = Ticket::find()->id(max($ints($query()->ids())))->status(null)->one();
    $reorder = static function(int $firstId, array $ids) use ($event): void {
        $sortOrder = 1;

        foreach ($ids as $id) {
            Db::update(Table::ELEMENTS_OWNERS, ['sortOrder' => $id === $firstId ? 0 : $sortOrder++], ['elementId' => $id, 'ownerId' => $event->id]);
        }
    };
    $reorder((int)$newest->sessionId, $ints(Session::find()->ownerId($event->id)->status(null)->ids()));
    $reorder((int)$newest->typeId, $ints(TicketType::find()->ownerId($event->id)->status(null)->ids()));
    Events::$plugin->getPurchasedTickets()->clearCountCaches();

    $all = $ints($query()->ids());
    $check(count($all) === 4 && $all[0] === (int)$newest->id, 'The fixture’s session and ticket type order puts the newest ticket first: ' . implode(',', $all));
    $check($ints(array_map(static fn($ticket) => $ticket->id, $query()->all())) === $all, 'Elements and IDs come back in the same order.');

    // Limited queries take the first rows of that order.
    $check((int)$query()->one()?->id === $all[0], 'one() must return the first ticket in session and ticket type order, not ' . $query()->one()?->id . '.');
    $check($ints($query()->limit(1)->ids()) === [$all[0]], 'limit(1) must return the first ticket.');
    $check((int)$query()->asArray()->one()['id'] === $all[0], 'asArray()->one() must return the first ticket.');
    $check($ints($query()->limit(2)->ids()) === array_slice($all, 0, 2), 'limit(2) must return the first two tickets.');
    $check($ints($query()->limit(2)->offset(2)->ids()) === array_slice($all, 2, 2), 'The second page must return the last two tickets.');
    $check($ints($query()->offset(1)->ids()) === array_slice($all, 1), 'offset(1) must skip the first ticket.');
    $check((int)$query()->sessionId($newest->sessionId)->one()?->id === $all[0], 'one() within a session must return that session’s first ticket.');
    $check((int)$query()->count() === 4 && $query()->exists(), 'Counting and existence are unchanged.');

    // Ticket types with equal sort orders still page without repeating or skipping a ticket.
    Db::update(Table::ELEMENTS_OWNERS, ['sortOrder' => 1], ['elementId' => $ints(TicketType::find()->ownerId($event->id)->status(null)->ids()), 'ownerId' => $event->id]);
    $all = $ints($query()->ids());
    $pages = [];

    foreach ([0, 1, 2, 3] as $offset) {
        $pages = array_merge($pages, $ints($query()->limit(1)->offset($offset)->ids()));
    }

    $check($pages === $all, 'Paging one ticket at a time with tied sort orders must return every ticket once, in order: ' . implode(',', $pages) . ' vs ' . implode(',', $all));
} finally {
    $transaction->rollBack();
}

echo "Ticket query slice regression checks passed: $checks\n";
