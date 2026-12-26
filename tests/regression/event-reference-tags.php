<?php

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;

// Reference tags find an event by its ID, its slug, or its event type and slug, as they do for entries.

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
    $event = $create('Reference tags ' . strtolower(craft\helpers\StringHelper::randomString(8)), '2040-01-15 10:00', '2040-01-15 12:00');
    $refs = [$event->id, $event->slug, "$type->handle/$event->slug"];
    $check($event->getRef() === "$type->handle/$event->slug", 'An event’s reference is its event type and slug: ' . $event->getRef());

    foreach ($refs as $ref) {
        $check($app->elements->parseRefs("{event:$ref:title}", $siteId) === $event->title, "{event:$ref:title} is the event’s title.");
        $check($app->elements->parseRefs("<a href=\"{event:$ref:slug||none}\">", $siteId) === "<a href=\"$event->slug\">", "{event:$ref} works in an attribute, without its fallback.");
    }

    $all = implode(' ', array_map(static fn($ref) => "{event:$ref:id}", $refs));
    $check($app->elements->parseRefs($all, $siteId) === implode(' ', array_fill(0, 3, $event->id)), 'All three forms work together.');
    $check($app->elements->parseRefs("{event:not-$type->handle/$event->slug:title||none} {event:$event->slug-missing:title||none}", $siteId) === 'none none', 'Another event type, or a slug that doesn’t exist, uses the fallback.');
    $check($event->toArray()['ref'] === $event->getRef(), 'An event’s array has its reference.');
    $check((new Event())->getRef() === null && (new Event(['typeId' => PHP_INT_MAX, 'slug' => 'a']))->getRef() === null, 'An event without a valid event type has no reference.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks event reference tag checks on PHP " . PHP_VERSION . ".\n";
