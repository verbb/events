<?php

use craft\db\Query;
use craft\db\Table;
use craft\helpers\Db;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\Events;
use verbb\events\migrations\m261209_000002_link_upgraded_purchased_tickets;

// Before 3.5.0, the Events 2 upgrade left purchases for events that weren't live without a ticket. The migration links them, and
// adds them to their ticket type's capacity so the same seats stay on sale. That capacity applies to each session, but the
// purchases only count against their own, so it can't go up for an event that's since been given more sessions.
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
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'The connected database must match the explicitly named disposable database.');
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException($element::class . ': ' . json_encode($element->getErrors()));
    }
};
$siteId = $app->sites->getPrimarySite()->id;
$type = null;

foreach (Events::$plugin->getEventTypes()->getAllEventTypes() as $eventType) {
    if (in_array($siteId, array_map('intval', $eventType->getSiteIds()), true)) {
        $type = $eventType;
        break;
    }
}

$check($type !== null, 'An event type enabled on the primary site is required.');
$transaction = $app->db->beginTransaction();

try {
    $legacyId = 9000000;
    // An event as the old upgrade left it, then the sessions staff have added since. They set the capacity to 5 a session.
    $create = static function(string $title, array $sessions = [], ?int $capacity = 5, array $purchases = [[], []]) use ($type, $siteId, $save, &$legacyId): array {
        $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-60 days')]);
        $save($event);
        $ids = [];

        foreach ([[], ...$sessions] as $i => $values) {
            $session = new Session($values + ['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime("+$i days 10:00"), 'endDate' => new DateTime("+$i days 12:00")]);
            $save($session);
            $ids[] = $session->id;
        }

        $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Place', 'price' => 10, 'capacity' => $capacity]);
        $save($ticketType);
        Db::update('{{%events_ticket_types}}', ['legacyTicketId' => (string)++$legacyId, 'legacyTicketTypeId' => '1'], ['id' => $ticketType->id]);
        $purchaseIds = [];

        foreach ($purchases as $values) {
            $purchased = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $ids[0], 'checkedIn' => false]);
            $save($purchased);
            Db::update('{{%events_purchased_tickets}}', $values + ['ticketId' => null, 'ticketTypeId' => $ticketType->id, 'legacyTicketId' => (string)$legacyId], ['id' => $purchased->id]);
            $purchaseIds[] = $purchased->id;
        }

        // Saving the event with its new sessions gives them tickets
        foreach (array_slice($ids, 1) as $id) {
            $save(new Ticket(['eventId' => $event->id, 'sessionId' => $id, 'typeId' => $ticketType->id]));
        }

        return ['sessions' => $ids, 'type' => $ticketType->id, 'purchases' => $purchaseIds];
    };
    $capacity = static fn(array $event): ?string => (new Query())->select(['capacity'])->from('{{%events_ticket_types}}')->where(['id' => $event['type']])->scalar();
    // As a new request would see them
    $seats = static function(array $event) use ($app): array {
        Events::$plugin->set('purchasedTickets', ['class' => Events::$plugin->getPurchasedTickets()::class]);
        $app->elements->invalidateAllCaches();

        return array_map(static fn($id) => Ticket::find()->sessionId($id)->status(null)->one()?->getRemainingSeats(), $event['sessions']);
    };
    $warnings = static fn(): string => implode("\n", array_filter(array_map(static fn($message) => is_string($message[0]) ? $message[0] : '', Craft::getLogger()->messages), static fn($text) => str_starts_with($text, 'Linked upgraded')));

    $one = $create('One session');
    $two = $create('Two sessions', [[]]);
    $disabled = $create('A disabled session', [['enabled' => false]]);
    $trashed = $create('A session in the trash', [[]]);
    $check($app->elements->deleteElementById($trashed['sessions'][1]), 'The fixture session is trashed.');
    $unlimited = $create('No capacity', [[]], null);
    $cancelled = $create('Only a cancelled purchase', [[]], 5, [['reservationStatus' => PurchasedTicket::RESERVATION_STATUS_CANCELLED]]);
    $check($seats($two) === [null, 5], 'The added session has all its seats to start with: ' . json_encode($seats($two)));

    Craft::getLogger()->messages = [];
    $check((new m261209_000002_link_upgraded_purchased_tickets())->safeUp(), 'The migration runs.');

    foreach ([$one, $two, $disabled, $trashed, $unlimited, $cancelled] as $event) {
        $ticketId = Ticket::find()->sessionId($event['sessions'][0])->status(null)->one()?->id;
        $linked = (new Query())->select(['ticketId'])->from('{{%events_purchased_tickets}}')->where(['id' => $event['purchases']])->column();
        $check($ticketId && array_unique(array_map('intval', $linked)) === [$ticketId], 'The purchases are linked to a ticket for their session: ' . json_encode([$ticketId, $linked]));
    }

    $check($capacity($one) == 7 && $seats($one) === [5], 'With one session, the capacity goes up and the same seats stay on sale: ' . json_encode([$capacity($one), $seats($one)]));
    $check($capacity($two) == 5 && $seats($two) === [3, 5], 'With a second session, the capacity stays as it is and the added session isn’t oversold: ' . json_encode([$capacity($two), $seats($two)]));
    $check($capacity($disabled) == 5, 'A disabled session counts, as it can be enabled: ' . $capacity($disabled));
    $check($capacity($trashed) == 7, 'A session in the trash doesn’t count: ' . $capacity($trashed));
    $check($capacity($unlimited) === null && $capacity($cancelled) == 5, 'An unlimited capacity, and one with only cancelled purchases, stay as they are.');

    preg_match_all('/capacity of ticket type (\d+)/', $warnings(), $matches);
    $logged = array_map('intval', $matches[1]);
    sort($logged);
    $check($logged === [$two['type'], $disabled['type']], 'Only the ticket types that needed a decision are logged: ' . $warnings());

    // A second run changes nothing.
    $state = static fn(): array => array_map(static fn($table) => (new Query())->from($table)->orderBy('id')->all(), ['{{%events_purchased_tickets}}', '{{%events_ticket_types}}', '{{%events_tickets}}']);
    $after = $state();
    $check((new m261209_000002_link_upgraded_purchased_tickets())->safeUp() && $state() == $after, 'Running it again changes nothing.');

    echo "Passed $checks upgraded purchased ticket capacity checks on PHP " . PHP_VERSION . ".\n";
} finally {
    $transaction->rollBack();
}
