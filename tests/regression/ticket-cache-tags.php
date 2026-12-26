<?php

use craft\helpers\StringHelper;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use yii\caching\TagDependency;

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
$cache = $app->getCache();

// Cache a value under a query's tags, the way `{% cache %}` and GraphQL result caching do, and report whether it's still
// there later.
$cacheUnder = static function(array $tags) use ($cache): string {
    $key = 'ticket-cache-tags-' . StringHelper::UUID();
    $cache->set($key, true, 3600, new TagDependency(['tags' => $tags]));
    return $key;
};
$cached = static fn(string $key): bool => $cache->get($key) === true;
$transaction = $app->db->beginTransaction();

try {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Ticket cache tags', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+3 months'), 'endDate' => new DateTime('+3 months +2 hours')]));
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'General', 'price' => 10, 'capacity' => 5]);
    $save($ticketType);
    $event->updateTickets();
    $first = Ticket::find()->eventId($event->id)->siteId($siteId)->one();
    $check($first !== null, 'The fixture must generate a ticket.');

    $eventQueryTags = Ticket::find()->eventId($event->id)->getCacheTags();
    $ownerQuery = Ticket::find();
    $ownerQuery->ownerId = $event->id;
    $ownerQueryTags = $ownerQuery->getCacheTags();
    $typeQueryTags = Ticket::find()->typeId($ticketType->id)->getCacheTags();
    $eventTag = 'element::' . Ticket::class . '::event:' . $event->id;
    $check(in_array($eventTag, $eventQueryTags, true) && in_array($eventTag, $ownerQueryTags, true), 'Event-filtered ticket queries are tagged with the event: ' . json_encode($eventQueryTags));

    // Saving a ticket must invalidate the tag its event-filtered queries use.
    $key = $cacheUnder($eventQueryTags);
    $check($cached($key), 'The cache entry must be stored.');
    $save(Ticket::find()->id($first->id)->siteId($siteId)->one());
    $check(!$cached($key), 'Saving a ticket must invalidate cached eventId() ticket queries for its event.');

    // "Apply ticket updates" for a new session creates a ticket, which must refresh cached eventId()/ownerId() listings.
    $eventKey = $cacheUnder($eventQueryTags);
    $ownerKey = $cacheUnder($ownerQueryTags);
    $otherEventKey = $cacheUnder(Ticket::find()->eventId(PHP_INT_MAX)->getCacheTags());
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+4 months'), 'endDate' => new DateTime('+4 months +2 hours')]));
    $event = Event::find()->id($event->id)->siteId($siteId)->one();
    $event->updateTickets();
    $check((int)Ticket::find()->eventId($event->id)->siteId($siteId)->status(null)->count() === 2, 'Applying ticket updates must create the second ticket.');
    $check(!$cached($eventKey) && !$cached($ownerKey), 'Generating a ticket must invalidate cached eventId() and ownerId() ticket queries.');
    $check($cached($otherEventKey), 'Another event\'s cached ticket queries must survive.');

    // A query that leaves events out matches the tickets of every other event, so it can't be tagged with the ones it names.
    // An ID of 0 isn't used as a condition, so it matches every ticket.
    $excluded = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Ticket cache tags excluded', 'postDate' => new DateTime('-1 day')]);
    $save($excluded);
    $allTicketsTag = 'element::' . Ticket::class . '::*';
    $excludedKeys = [];

    foreach ([['not', $excluded->id], ['NOT', (string)$excluded->id], "not $excluded->id", ["not $excluded->id"], ['or', $excluded->id, "not $excluded->id"], 0, '0'] as $value) {
        foreach (['eventId', 'ownerId'] as $param) {
            $query = Ticket::find();
            $query->$param = $value;
            $label = "$param " . json_encode($value);
            $tags = $query->getCacheTags();
            $check(in_array($allTicketsTag, $tags, true) && !in_array("element::" . Ticket::class . "::event:$excluded->id", $tags, true), "A query with $label is tagged for all tickets: " . json_encode($tags));
            $excludedKeys[$label] = $cacheUnder($tags);
        }
    }

    foreach ([[$event->id, $excluded->id], [(string)$event->id], (string)$event->id] as $value) {
        $tags = Ticket::find()->eventId($value)->getCacheTags();
        $check(in_array($eventTag, $tags, true) && !in_array($allTicketsTag, $tags, true), 'A query for certain events is only tagged with them: ' . json_encode($tags));
    }

    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+5 months'), 'endDate' => new DateTime('+5 months +2 hours')]));
    $event = Event::find()->id($event->id)->siteId($siteId)->one();
    $event->updateTickets();

    foreach ($excludedKeys as $label => $excludedKey) {
        $check(!$cached($excludedKey), "Generating a ticket for another event must invalidate a cached query with $label.");
    }

    // The enable/disable sync writes `elements.enabled` directly, so it must invalidate caches itself.
    $ticketType = TicketType::find()->id($ticketType->id)->siteId($siteId)->one();
    $ticketType->enabled = false;
    $save($ticketType);
    $eventKey2 = $cacheUnder($eventQueryTags);
    $typeKey2 = $cacheUnder($typeQueryTags);
    $event = Event::find()->id($event->id)->siteId($siteId)->one();
    $event->updateTickets();
    $check((int)Ticket::find()->eventId($event->id)->siteId($siteId)->count() === 0, 'The sync must disable the ticket type\'s tickets.');
    $check(!$cached($eventKey2), 'Disabling tickets in the sync must invalidate cached eventId() ticket queries.');
    $check(!$cached($typeKey2), 'Disabling tickets in the sync must invalidate other cached ticket queries too.');
} finally {
    $transaction->rollBack();
}

echo "Ticket cache tag regression checks passed: $checks\n";
