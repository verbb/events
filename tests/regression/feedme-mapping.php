<?php

use craft\feedme\models\FeedModel;
use craft\web\View;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\TicketType;

// The Feed Me mapping screen for Events renders while ticket types exist, and only offers what an Events 3 import can
// save. Event dates live on sessions and tickets are generated from sessions and ticket types, so the Events 2 fields
// (Start Date, End Date, All Day, Ticket Type, Price, Quantity) aren't offered. A feed saved without an event type still
// renders there and in the Feeds index, which shows every feed's event type. Needs Feed Me installed.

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
$_SERVER['REQUEST_URI'] = '/' . (getenv('VERBB_TEST_CP_TRIGGER') ?: 'admin') . '/feed-me/feeds/map/1';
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
$check($app->plugins->isPluginEnabled('feed-me'), 'Feed Me must be installed and enabled.');
$check(TicketType::find()->status(null)->exists(), 'At least one ticket type is required, as the mapping screen failed only then.');
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');

// The feed as Feed Me's first two screens leave it. It isn't saved.
$feed = new FeedModel([
    'name' => 'Mapping regression',
    'feedType' => 'json',
    'primaryElement' => 'events',
    'elementType' => Event::class,
    'elementGroup' => [Event::class => (string)$type->id],
    'siteId' => $app->sites->getPrimarySite()->id,
    'duplicateHandle' => ['add', 'update'],
]);
$element = $feed->getElement();
$check($element !== null, 'Feed Me resolves the Events element type.');

// Feed Me's `_map.html` passes the feed nodes as select options.
$feedData = [
    ['label' => 'Don’t import', 'value' => 'noimport'],
    ['label' => 'Use default value', 'value' => 'usedefault'],
    ['label' => '<title>', 'value' => 'title'],
    ['label' => '<capacity>', 'value' => 'capacity'],
];
$app->view->setTemplateMode(View::TEMPLATE_MODE_CP);

try {
    $html = $app->view->renderTemplate($element->getMappingTemplate(), ['feed' => $feed, 'feedData' => $feedData]);
} catch (Throwable $e) {
    throw new RuntimeException('The mapping screen renders: ' . $e->getMessage());
}

$check(true, 'The mapping screen renders with ticket types present.');

foreach (['title', 'slug', 'capacity', 'enabled', 'id'] as $handle) {
    $check(str_contains($html, "fieldMapping[$handle]"), "The mapping offers `$handle`.");
}

foreach (['startDate', 'endDate', 'allDay', 'ticket-typeId', 'ticket-price', 'ticket-quantity'] as $handle) {
    $check(!str_contains($html, "fieldMapping[$handle]"), "The mapping no longer offers `$handle`, which Events 3 can’t import.");
}

$check(str_contains($html, 'fieldUnique[title]'), 'Title can still be used as a unique identifier.');

// Feed Me's Feeds index includes the column template for every feed, so one that fails takes the whole list with it.
$column = static fn(FeedModel $feed): string => trim($app->view->renderTemplate($element->getColumnTemplate(), ['feed' => $feed, 'elementType' => $feed->elementType]));
$check($column($feed) === $type->name, 'The Feeds index shows the feed’s event type.');

// Feed Me stores the default “None” as a blank string. The other cases are a feed with nothing stored for Events and one
// whose event type has since been deleted.
foreach (['“None”' => [Event::class => ''], 'nothing stored' => [], 'a deleted event type' => [Event::class => '999999']] as $label => $elementGroup) {
    $feed->elementGroup = $elementGroup;

    try {
        $check($column($feed) === '', "The Feeds index shows no event type for a feed with $label.");
        $html = $app->view->renderTemplate($element->getMappingTemplate(), ['feed' => $feed, 'feedData' => $feedData]);
    } catch (Throwable $e) {
        throw new RuntimeException("The Feeds index and mapping screen render for a feed with $label: " . $e->getMessage());
    }

    $check(str_contains($html, 'fieldMapping[title]'), "The mapping screen offers the standard fields for a feed with $label.");
}

echo "Passed $checks Feed Me mapping checks on PHP " . PHP_VERSION . ".\n";
