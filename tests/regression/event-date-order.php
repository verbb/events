<?php

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;

// Events can be ordered by their session dates and other columns together. The query that applies the limit and offset has to use
// the columns in the same order as the query that sorts its results, or a page holds the wrong events in the right order.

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
    // Title order and both date orders all disagree
    $ids = [
        $create('Yak', '2040-01-15 10:00', '2040-06-01 12:00')->id,
        $create('Zebra', '2040-02-01 10:00', '2040-02-01 12:00')->id,
        $create('Mango', '2040-03-01 10:00', '2040-03-01 12:00')->id,
        $create('Apple', '2040-04-01 10:00', '2040-04-01 12:00')->id,
        // Starts with Apple, to need the second column
        $create('Banana', '2040-04-01 10:00', '2040-04-02 12:00')->id,
    ];
    $orders = [
        'startDate asc' => null,
        'startDate asc, title asc' => ['Yak', 'Zebra', 'Mango', 'Apple', 'Banana'],
        'startDate asc, title desc' => ['Yak', 'Zebra', 'Mango', 'Banana', 'Apple'],
        'startDate desc, title asc' => ['Apple', 'Banana', 'Mango', 'Zebra', 'Yak'],
        'title asc, startDate asc' => ['Apple', 'Banana', 'Mango', 'Yak', 'Zebra'],
        'endDate asc, startDate asc' => ['Zebra', 'Mango', 'Apple', 'Banana', 'Yak'],
        'startDate asc, endDate desc' => ['Yak', 'Zebra', 'Mango', 'Banana', 'Apple'],
        'endDate desc, title asc' => ['Yak', 'Banana', 'Apple', 'Mango', 'Zebra'],
    ];

    foreach ($orders as $order => $expected) {
        // As a string, and as the array of columns the control panel builds from the sort and the ones before it
        $columns = [];

        foreach (explode(', ', $order) as $part) {
            [$column, $direction] = explode(' ', $part);
            $columns[$column] = $direction === 'asc' ? SORT_ASC : SORT_DESC;
        }

        foreach (['string' => $order, 'array' => $columns] as $form => $orderBy) {
            $query = static fn() => Event::find()->id($ids)->siteId($siteId)->status(null)->orderBy($orderBy);
            $titles = static fn($query): array => array_map(static fn(Event $event) => $event->title, $query->all());
            $all = $titles($query());
            $check($expected === null || $all === $expected, "Without a limit, $order ($form) is in order: " . json_encode($all));

            // Without a second column, the order of events that start together is up to the database
            foreach ($expected === null ? [1, 2, 3] : [1, 2, 3, 4] as $limit) {
                $check($titles($query()->limit($limit)) === array_slice($all, 0, $limit), "$order ($form) has the first $limit: " . json_encode($titles($query()->limit($limit))));
            }

            if ($expected !== null) {
                $check([...$titles($query()->limit(2)), ...$titles($query()->limit(2)->offset(2)), ...$titles($query()->limit(2)->offset(4))] === $all, "Pages of two in $order ($form) add up to the whole list.");
                $check($query()->one()->title === $all[0] && $query()->inReverse()->one()->title === end($all), "one() in $order ($form) is the first event, and the last in reverse.");
                $check(array_map(static fn(int $id) => Event::find()->id($id)->siteId($siteId)->status(null)->one()->title, $query()->limit(3)->ids()) === array_slice($all, 0, 3), "ids() in $order ($form) has the first three.");
            }
        }
    }
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks event date order checks on PHP " . PHP_VERSION . ".\n";
