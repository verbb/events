<?php

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;

// The Events index Capacity column must show "Unlimited" when any ticket type that applies is unlimited (blank
// capacity), matching the Remaining column, and the total otherwise.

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
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$capacityLabel = static fn(Event $event) => Event::find()->id($event->id)->siteId($event->siteId)->status(null)->one()->getAttributeHtml('eventCapacitySummary');
$remainingLabel = static fn(Event $event) => Event::find()->id($event->id)->siteId($event->siteId)->status(null)->one()->getAttributeHtml('remainingSeats');
$make = static function(array $capacities, int $sessions) use ($type, $siteId, $save): Event {
    $event = new Event(['title' => 'Capacity summary fixture', 'typeId' => $type->id, 'siteId' => $siteId, 'postDate' => new DateTime('-1 day')]);
    $save($event);

    for ($i = 0; $i < $sessions; $i++) {
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime("+1 day +$i hours"), 'endDate' => new DateTime('+1 day +' . ($i + 1) . ' hours')]));
    }

    foreach ($capacities as $i => $capacity) {
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => "Type $i", 'price' => 10, 'capacity' => $capacity]));
    }

    $event->updateTickets();

    return $event;
};
$transaction = $app->db->beginTransaction();

try {
    $mixed = $make([100, null], 1);
    $check($remainingLabel($mixed) === "\u{2014}", 'Remaining shows no total for an unlimited ticket type.');
    $check($capacityLabel($mixed) === 'Unlimited', 'Capacity is Unlimited when one ticket type is unlimited: ' . $capacityLabel($mixed));

    $mixedTwoSessions = $make([null, 40], 2);
    $check($capacityLabel($mixedTwoSessions) === 'Unlimited', 'Capacity is Unlimited across sessions when a ticket type is unlimited, whatever its order: ' . $capacityLabel($mixedTwoSessions));

    $limited = $make([100, 50], 2);
    $check($capacityLabel($limited) === '300', 'Capacity totals limited ticket types for each session: ' . $capacityLabel($limited));

    $unlimited = $make([null], 1);
    $check($capacityLabel($unlimited) === 'Unlimited', 'Capacity is Unlimited when every ticket type is unlimited.');

    $noSessions = $make([100, null], 0);
    $check($capacityLabel($noSessions) === 'Unlimited', 'Without sessions, an unlimited ticket type also makes Capacity Unlimited: ' . $capacityLabel($noSessions));

    $noSessionsLimited = $make([100, 25], 0);
    $check($capacityLabel($noSessionsLimited) === '125', 'Without sessions, limited ticket types are totalled.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks event capacity summary checks on PHP " . PHP_VERSION . ".\n";
