<?php

use craft\elements\Entry;
use craft\feedme\Plugin as FeedMe;
use craft\feedme\events\FeedProcessEvent;
use craft\feedme\services\Process;
use craft\fields\Entries as EntriesField;
use verbb\events\Events;
use verbb\events\elements\Event;

// Events registers class-level Feed Me process handlers to prepare ticket data for Event feeds. They must leave other
// feeds alone, including ones that map a custom field with the handle `tickets`. Needs Feed Me installed.

$appPath = getenv('VERBB_TEST_APP');
$database = getenv('VERBB_TEST_DISPOSABLE_DATABASE');

if (!$appPath || !$database) {
    throw new RuntimeException('Set VERBB_TEST_APP and VERBB_TEST_DISPOSABLE_DATABASE to a disposable, populated Craft installation.');
}

require $appPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

$checks = 0;
$check = static function(bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'An explicitly named disposable database is required.');
$check($app->plugins->isPluginEnabled('feed-me'), 'Feed Me must be installed and enabled.');

// Feed Me creates every registered element integration, which registers their process handlers.
$check(isset(FeedMe::$plugin->getElements()->getRegisteredElements()[Event::class]), 'Feed Me registers the Events element integration.');
$process = FeedMe::$plugin->getProcess();

// Runs both process steps Events hooks into, as Feed Me does for each feed item, and returns the event.
$step = static function(array $feed, $element) use ($process): FeedProcessEvent {
    // Feed Me's own handlers for other element types read these.
    $feed += ['duplicateHandle' => ['add', 'update'], 'siteId' => null, 'elementGroup' => []];
    $event = new FeedProcessEvent(['feed' => $feed, 'feedData' => ['tickets' => 'Related entry', 'title' => 'Item'], 'element' => $element]);
    $process->trigger(Process::EVENT_STEP_BEFORE_PARSE_CONTENT, $event);
    $event->contentData = [];
    $process->trigger(Process::EVENT_STEP_BEFORE_ELEMENT_SAVE, $event);

    return $event;
};

// An Entries feed that maps a custom field with the handle `tickets`, in the format Feed Me's mapping screen saves.
$entriesMapping = [
    'title' => ['attribute' => 'true', 'node' => 'title', 'default' => ''],
    'tickets' => ['field' => EntriesField::class, 'node' => 'tickets', 'default' => '', 'options' => ['match' => 'title']],
    'ticket-note' => ['attribute' => 'true', 'node' => 'title', 'default' => ''],
];

try {
    $event = $step(['elementType' => Entry::class, 'fieldMapping' => $entriesMapping], new Entry());
} catch (Throwable $e) {
    throw new RuntimeException('An Entries feed mapping a `tickets` field is processed: ' . $e->getMessage());
}

$check(true, 'An Entries feed mapping a `tickets` field is processed without an error.');
$check($event->feed['fieldMapping'] === $entriesMapping, 'The Entries feed’s mapping is left as it is: ' . json_encode($event->feed['fieldMapping']));
$check($event->contentData === [], 'Nothing is added to the Entries feed’s content.');

// Event feeds still have their `ticket-*` mapping grouped and parsed.
$eventFeed = ['elementType' => Event::class, 'fieldMapping' => [
    'title' => ['attribute' => 'true', 'node' => 'title', 'default' => ''],
    'ticket-price' => ['attribute' => 'true', 'node' => 'usedefault', 'default' => '25'],
]];
$event = $step($eventFeed, new Event(['typeId' => Events::$plugin->getEventTypes()->getAllEventTypes()[0]->id]));
$check(!isset($event->feed['fieldMapping']['ticket-price']) && isset($event->feed['fieldMapping']['tickets']['price']), 'An Event feed’s ticket mapping is still grouped under `tickets`.');
$check(($event->contentData['tickets'][0]['price'] ?? null) === '25', 'An Event feed’s ticket data is still parsed: ' . json_encode($event->contentData));

echo "Passed $checks Feed Me non-Event feed checks on PHP " . PHP_VERSION . ".\n";
