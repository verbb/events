<?php

use craft\elements\User;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;

// The Events index Capacity and Remaining columns must describe the same ticket types when one is disabled. The index
// eager-loads ticket types for these columns, and the result must match the same cells rendered without eager loading.
// The Sessions and Ticket Types columns must show chips for what the event has, and not change those figures.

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

// An event with no event capacity and one session with no capacity, with an enabled and a disabled ticket type.
$make = static function(?int $disabledCapacity) use ($type, $siteId, $save): Event {
    $event = new Event(['title' => 'Capacity columns fixture', 'typeId' => $type->id, 'siteId' => $siteId, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+1 day'), 'endDate' => new DateTime('+1 day +2 hours')]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 10, 'capacity' => 10]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'VIP', 'price' => 50, 'capacity' => $disabledCapacity, 'enabled' => false]));
    $event->updateTickets();

    return $event;
};

// The index row, loaded with the eager loading the index applies for its columns.
$indexRow = static function(Event $event, array $columns): Event {
    $query = Event::find()->id($event->id)->siteId($event->siteId)->status(null);

    foreach ($columns as $column) {
        Event::prepElementQueryForTableAttribute($query, $column);
    }

    return $query->one();
};
$lazyRow = static fn(Event $event): Event => Event::find()->id($event->id)->siteId($event->siteId)->status(null)->one();
$cells = static fn(Event $row): array => [
    'capacity' => $row->getAttributeHtml('eventCapacitySummary'),
    'remaining' => $row->getAttributeHtml('remainingSeats'),
];
$defaultColumns = ['eventCapacitySummary', 'purchasedSeats', 'remainingSeats'];
$transaction = $app->db->beginTransaction();

try {
    $event = $make(5);
    $check((int)TicketType::find()->eventId($event->id)->status(null)->count() === 2 && (int)TicketType::find()->eventId($event->id)->count() === 1, 'The fixture has one enabled and one disabled ticket type.');

    $index = $cells($indexRow($event, $defaultColumns));
    $check($index['capacity'] === $index['remaining'], 'The index’s Capacity and Remaining columns count the same ticket types: ' . json_encode($index));
    $check($index === $cells($lazyRow($event)), 'The index cells match the same cells without eager loading: ' . json_encode([$index, $cells($lazyRow($event))]));
    $check($index === ['capacity' => '15', 'remaining' => '15'], 'Capacity and Remaining both include the disabled ticket type, as outside the index: ' . json_encode($index));

    // With the Ticket Types column shown too (both columns eager-load ticket types), the capacity cells are the same.
    // `getTicketTypes()` without disabled ones is as with its own eager loading alone.
    $row = $indexRow($event, array_merge(['ticketTypes'], $defaultColumns));
    $check($cells($row) === $index, 'Adding the Ticket Types column doesn’t change the capacity cells: ' . json_encode($cells($row)));
    $ticketTypesOnly = $indexRow($event, ['ticketTypes']);
    $titles = static fn(Event $row): array => array_values(array_map(static fn(TicketType $ticketType) => $ticketType->title, $row->getTicketTypes()->all()));
    $check($titles($row) === ['Adult'] && $titles($ticketTypesOnly) === ['Adult'], '`getTicketTypes()` still leaves out the disabled ticket type: ' . json_encode($titles($row)));

    // A disabled ticket type with no capacity: the index cells still match the cells outside the index.
    $unlimited = $make(null);
    $index = $cells($indexRow($unlimited, $defaultColumns));
    $check($index === $cells($lazyRow($unlimited)), 'With a disabled unlimited ticket type, the index cells match the cells without eager loading: ' . json_encode([$index, $cells($lazyRow($unlimited))]));

    // The Sessions column loads the event's sessions, which Capacity and Remaining add up. They count disabled ones, so
    // the figures are the same with the column shown.
    $admin = User::find()->admin()->status(null)->one();
    $check($admin !== null, 'An admin user is required.');
    $app->getUser()->setIdentity($admin);
    $chips = static function(Event $row, string $column): array {
        preg_match_all('/\sdata-id="(\d+)"/', stripslashes(html_entity_decode($row->getAttributeHtml($column))), $matches);

        return array_map('intval', $matches[1]);
    };

    foreach ([[true, false], [false, false]] as $enabled) {
        $event = new Event(['title' => 'Sessions column fixture', 'typeId' => $type->id, 'siteId' => $siteId, 'postDate' => new DateTime('-1 day')]);
        $save($event);
        $sessionIds = $ticketTypeIds = [];

        foreach ($enabled as $i => $on) {
            $save($session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+' . ($i + 1) . ' days'), 'endDate' => new DateTime('+' . ($i + 1) . ' days +2 hours'), 'enabled' => $on]));
            $sessionIds[] = $session->id;
            $save($ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => "Type $i", 'price' => 10, 'capacity' => 10, 'enabled' => $on]));
            $ticketTypeIds[] = $ticketType->id;
        }

        $event->updateTickets();
        $label = count(array_filter($enabled)) . ' of 2 sessions enabled: ';
        $expected = ['capacity' => '40', 'remaining' => '40'];
        $check($cells($indexRow($event, $defaultColumns)) === $expected, $label . 'Capacity and Remaining include disabled sessions.');

        foreach ([['sessions', ...$defaultColumns], [...$defaultColumns, 'sessions', 'ticketTypes']] as $columns) {
            $row = $indexRow($event, $columns);
            $check($cells($row) === $expected, $label . 'the Sessions column doesn’t change Capacity and Remaining: ' . json_encode($cells($row)));
            $check($row->getSessions()->count() === count(array_filter($enabled)), $label . '`getSessions()` still leaves out disabled sessions.');
        }

        foreach (['sessions' => $sessionIds, 'ticketTypes' => $ticketTypeIds] as $column => $ids) {
            $check($chips($indexRow($event, [$column]), $column) === $ids, $label . "the $column column shows a chip for each, in order: " . json_encode($indexRow($event, [$column])->getAttributeHtml($column)));
            $check($chips($lazyRow($event), $column) === $ids, $label . "the $column column is the same without eager loading.");
            $check($chips($indexRow($event, [$column, ...$defaultColumns]), $column) === $ids, $label . "the $column column is the same with the capacity columns.");
        }
    }

    $empty = new Event(['title' => 'Empty fixture', 'typeId' => $type->id, 'siteId' => $siteId, 'postDate' => new DateTime('-1 day')]);
    $save($empty);

    foreach (['sessions', 'ticketTypes'] as $column) {
        $check($indexRow($empty, [$column])->getAttributeHtml($column) === '', "The $column column is blank for an event without any.");
    }

    // Chips are only shown for what the user can view, as with the fields on the event's edit page.
    $app->getUser()->setIdentity(null);
    $check($lazyRow($event)->getAttributeHtml('sessions') === '', 'Sessions the user can’t view aren’t listed.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks event capacity column checks on PHP " . PHP_VERSION . ".\n";
