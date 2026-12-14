<?php

use craft\db\Table;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;

// Eager-loaded `event.tickets` must come back in the same session, then ticket type, order as lazy-loaded tickets,
// including after sessions and ticket types are reordered.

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
$order = static fn(iterable $tickets) => array_values(array_map(static fn($ticket) => (int)$ticket->id, is_array($tickets) ? $tickets : iterator_to_array($tickets)));
$transaction = $app->db->beginTransaction();

try {
    $events = [];

    // Two events, so the eager-loading map holds more than one source.
    foreach ([1, 2] as $n) {
        $event = new Event(['title' => "Eager ticket order fixture $n", 'typeId' => $type->id, 'siteId' => $siteId, 'postDate' => new DateTime('-1 day')]);
        $save($event);
        $sessions = $types = [];

        foreach ([1, 2] as $i) {
            $sessions[$i] = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime("+$i days"), 'endDate' => new DateTime("+$i days +1 hour")]);
            $save($sessions[$i]);
            $types[$i] = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => "Type $i", 'price' => 10, 'capacity' => 10]);
            $save($types[$i]);
        }

        $event->updateTickets();

        // Reverse the session and ticket type order after the tickets exist, as reordering them in the CP does.
        foreach ([$sessions, $types] as $elements) {
            $app->db->createCommand()->update(Table::ELEMENTS_OWNERS, ['sortOrder' => 2], ['elementId' => $elements[1]->id, 'ownerId' => $event->id])->execute();
            $app->db->createCommand()->update(Table::ELEMENTS_OWNERS, ['sortOrder' => 1], ['elementId' => $elements[2]->id, 'ownerId' => $event->id])->execute();
        }

        $events[] = $event;
    }

    $ids = array_map(static fn($event) => $event->id, $events);
    $eagerEvents = Event::find()->id($ids)->siteId($siteId)->status(null)->with(['tickets'])->orderBy(['elements.id' => SORT_ASC])->all();
    $check(count($eagerEvents) === 2, 'Both events load.');

    foreach ($eagerEvents as $eagerEvent) {
        $lazyEvent = Event::find()->id($eagerEvent->id)->siteId($siteId)->status(null)->one();
        $lazy = $order($lazyEvent->getTickets(true));
        $eager = $order($eagerEvent->getTickets(true));
        $check(count($lazy) === 4, 'Each event has four tickets.');

        $first = $lazyEvent->getTickets(true)->first();
        $check($first->getSession()->startDate > $lazyEvent->getTickets(true)->last()->getSession()->startDate && $first->getType()->title === 'Type 2', 'Lazy loading follows the reordered sessions and ticket types.');
        $check($eager === $lazy, "Eager-loaded tickets for event $eagerEvent->id follow the lazy order: eager " . json_encode($eager) . ', lazy ' . json_encode($lazy));
    }
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks eager-loaded ticket order checks on PHP " . PHP_VERSION . ".\n";
