<?php

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// An event query can be passed to `hasEvent` and still be used to get its events, before or after.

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
$transaction = $app->db->beginTransaction();

try {
    $create = static function(string $title, string $start, string $end) use ($save, $siteId, $type): Event {
        $save($event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-1 day')]));
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime($start), 'endDate' => new DateTime($end)]));

        return $event;
    };
    foreach (['Alpha', 'Beta', 'Gamma'] as $title) {
        $event = $create($title, '2040-01-15 10:00', '2040-01-15 12:00');
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'General', 'price' => 10, 'capacity' => 5]));
        $event->updateTickets();
        $ids[] = $event->id;
    }

    foreach ([Session::class, TicketType::class, Ticket::class] as $class) {
        $name = $class::pluralLowerDisplayName();
        $parents = Event::find()->id($ids)->siteId($siteId)->orderBy('title asc')->limit(2);
        $criteria = $parents->getCriteria();
        $before = [$parents->limit, $parents->select, $parents->where, $parents->orderBy];
        $children = $class::find()->hasEvent($parents)->siteId($siteId);
        $count = count($children->all());

        // The limit has never applied to the children
        $check($count === 3 && (int)$children->count() === 3 && count($children->all()) === 3, "hasEvent finds the $name of every matching event, each time it’s used: $count");
        $check($count === count($class::find()->hasEvent(['id' => $ids, 'siteId' => $siteId])->siteId($siteId)->all()), "An event query finds the same $name as its criteria.");
        $check([$parents->limit, $parents->select, $parents->where, $parents->orderBy] === $before && $parents->getCriteria() == $criteria, "Finding $name leaves the event query as it was.");
        $check(array_map(static fn(Event $event) => $event->title, $parents->all()) === ['Alpha', 'Beta'], "The event query has its two events after finding $name.");
        $check($parents->one()->title === 'Alpha' && $parents->ids() === [$ids[0], $ids[1]], "one() and ids() work after finding $name.");
        $check(count($class::find()->hasEvent($parents)->siteId($siteId)->all()) === 3, "A query that has been used finds the same $name.");
    }
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks hasEvent query reuse checks on PHP " . PHP_VERSION . ".\n";
