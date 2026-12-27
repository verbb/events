<?php

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;

// A blank capacity means no limit, and 0 means none available. The `capacity` param has to tell them apart.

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
    $save($event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Capacities', 'postDate' => new DateTime('-1 day')]));
    $ids = [];

    foreach ([null, 0, 10, 100] as $i => $capacity) {
        $save($session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime("2040-01-1$i 10:00"), 'endDate' => new DateTime("2040-01-1$i 12:00"), 'capacity' => $capacity]));
        $save($ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => "Type $i", 'price' => 10, 'capacity' => $capacity]));
        $ids[Session::class][$session->id] = $ids[TicketType::class][$ticketType->id] = $capacity;
    }

    $save($priceEvent = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Prices', 'postDate' => new DateTime('-1 day')]));
    $prices = [];

    // Only a live ticket type needs a price
    foreach ([null, 0, 9.5, 100] as $i => $price) {
        $save($ticketType = new TicketType(['primaryOwner' => $priceEvent, 'owner' => $priceEvent, 'siteId' => $siteId, 'title' => "Price $i", 'price' => $price, 'enabled' => $price !== null]));
        $prices[$ticketType->id] = $price;
    }

    $cases = [
        [null, [null, 0, 10, 100]],
        [':empty:', [null]],
        [':notempty:', [0, 10, 100]],
        ['not :empty:', [0, 10, 100]],
        [0, [0]],
        ['0', [0]],
        [10, [10]],
        ['>= 10', [10, 100]],
        ['< 10', [0]],
        ['not 10', [0, 100]],
        [[0, 100], [0, 100]],
        ['10, 100', [10, 100]],
        [[':empty:', 10], [null, 10]],
        [['and', '> 0', '< 100'], [10]],
        [['not', 0, 10], [100]],
    ];

    // Values that aren't plain numbers only work on MySQL. They keep working there, rather than being refused.
    if (!$app->db->getIsPgsql()) {
        array_push($cases, ['*', [0, 10, 100]], ['1*', [10, 100]], ['10 seats', [10]], [[':empty:', '10+'], [null, 10]]);
    }

    foreach ($ids as $class => $capacities) {
        foreach ($cases as [$value, $expected]) {
            $query = static fn() => $class::find()->eventId($event->id)->siteId($siteId)->status(null)->capacity($value);
            $actual = array_map(static fn(int $id) => $capacities[$id], $query()->orderBy(['elements.id' => SORT_ASC])->ids());
            $check($actual === $expected && (int)$query()->count() === count($expected), $class::pluralDisplayName() . ' with a capacity of ' . json_encode($value) . ' are the ones with ' . json_encode($expected) . ', not ' . json_encode($actual));
        }
    }

    $priceCases = [
        [':empty:', [null]],
        [':notempty:', [0, 9.5, 100]],
        ['not :empty:', [0, 9.5, 100]],
        [0, [0]],
        [9.5, [9.5]],
        ['9.5', [9.5]],
        ['< 20', [0, 9.5]],
        ['not 0', [9.5, 100]],
        [['and', '>= 9.5', '<= 50'], [9.5]],
        [[':empty:', 100], [null, 100]],
    ];

    foreach ($priceCases as [$value, $expected]) {
        $query = static fn() => TicketType::find()->id(array_keys($prices))->siteId($siteId)->status(null)->price($value);
        $actual = array_map(static fn(int $id) => $prices[$id], $query()->orderBy(['elements.id' => SORT_ASC])->ids());
        $check($actual === $expected && (int)$query()->count() === count($expected), 'Ticket types with a price of ' . json_encode($value) . ' are the ones with ' . json_encode($expected) . ', not ' . json_encode($actual));
    }
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks capacity param checks on PHP " . PHP_VERSION . ".\n";
