<?php

use craft\elements\User;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;
use verbb\events\Events;

// An event draft shares the live event's sessions and ticket types, and saving one changes the live event. Their sidebars say so.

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
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$notices = [Session::class => 'Saving this session changes the live event straight away.', TicketType::class => 'Saving this ticket type changes the live event straight away.'];
$transaction = $app->db->beginTransaction();

try {
    $admin = User::find()->admin()->one();
    $app->getUser()->setIdentity($admin);
    $new = static fn(string $class, Event $event, array $config = []) => new $class(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, ...($class === Session::class ? ['startDate' => new DateTime('+1 month 10:00'), 'endDate' => new DateTime('+1 month 12:00')] : ['title' => 'Adult', 'price' => 10]), ...$config]);
    $newEvent = static function() use ($type, $siteId, $save, $new): Event {
        $save($event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Live notice', 'postDate' => new DateTime('-1 day')]));
        $save($new(Session::class, $event));
        $save($new(TicketType::class, $event));

        return $event;
    };
    $load = static fn(string $class, Event $owner) => $class::find()->ownerId($owner->id)->siteId($siteId)->status(null)->drafts(null)->orderBy(['elements.id' => SORT_ASC])->all();
    $event = $newEvent();
    $drafts = ['named' => $app->drafts->createDraft($event, $admin->id, 'Named'), 'autosaved' => $app->drafts->createDraft($event, $admin->id, null, null, [], true)];

    foreach ($notices as $class => $notice) {
        $has = static fn($element, bool $static = false): bool => str_contains($element->getSidebarHtml($static), $notice);
        $check(!$has($load($class, $event)[0]), "$notice Not on the live event.");

        foreach ($drafts as $name => $draft) {
            $shared = $load($class, $draft)[0];
            $check($shared->getPrimaryOwnerId() === $event->id && $has($shared), "$notice In a draft ($name).");
            $check(!$has($shared, true), "$notice Not when it can only be viewed ($name).");
            $save($new($class, $draft));
            $added = $load($class, $draft)[1];
            $check($added->getPrimaryOwnerId() === $draft->id && !$has($added), "$notice Not for one added in the draft ($name).");
        }
    }

    // It's true: saving one from a draft changes the live event
    $shared = $load(TicketType::class, $drafts['named'])[0];
    $shared->price = 42;
    $save($shared);
    $check((float)$load(TicketType::class, $event)[0]->price === 42.0, 'Saving a ticket type from a draft changes the live event.');

    // An event that hasn't been published has nothing live to change
    $unpublished = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Unpublished']);
    $check($app->drafts->saveElementAsDraft($unpublished, $admin->id), 'An unpublished event is saved.');

    foreach ($notices as $class => $notice) {
        $save($new($class, $unpublished));
        $check(!str_contains($load($class, $unpublished)[0]->getSidebarHtml(false), $notice), "$notice Not for an unpublished event.");
    }
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks live event notice checks on PHP " . PHP_VERSION . ".\n";
