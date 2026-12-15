<?php

use craft\commerce\elements\Order;
use craft\elements\User;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// The purchased ticket `ticketType` param accepts ticket type IDs, as `session`, `ticket` and the ticket query's `type`
// do. It used to look IDs up as handles in a column ticket types no longer have, so any value but a TicketType errored.
// Needs a disposable application with an event type. Fixtures roll back.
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
$failures = [];
$check = static function(bool $condition, string $message) use (&$checks, &$failures): void {
    $checks++;

    if (!$condition) {
        $failures[] = $message;
    }
};
$require = static function(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$require($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'An explicitly named disposable database is required.');
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$require($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$transaction = $app->db->beginTransaction();

try {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Purchased ticket type param', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+3 months'), 'endDate' => new DateTime('+3 months +2 hours')]));
    $general = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'General', 'price' => 10, 'capacity' => 5]);
    $save($general);
    $vip = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'VIP', 'price' => 50, 'capacity' => 5]);
    $save($vip);
    $event->updateTickets();
    $customer = User::find()->admin(true)->one();
    $order = new Order(['customer' => $customer]);
    $save($order);
    $purchased = [];

    foreach ([$general, $vip] as $ticketType) {
        $ticket = Ticket::find()->eventId($event->id)->typeId($ticketType->id)->status(null)->one();
        $require($ticket !== null, 'The fixture must generate a ticket for each ticket type.');
        $purchasedTicket = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $ticket->sessionId, 'ticketTypeId' => $ticketType->id, 'ticketId' => $ticket->id, 'orderId' => $order->id, 'checkedIn' => false]);
        $save($purchasedTicket);
        $purchased[$ticketType->id] = $purchasedTicket->id;
    }

    $ids = static function(callable $build) use ($event): array|string {
        try {
            $ids = $build(PurchasedTicket::find()->eventId($event->id)->status(null))->ids();
            sort($ids);

            return $ids;
        } catch (Throwable $e) {
            return get_class($e) . ': ' . strtok($e->getMessage(), "\n");
        }
    };
    $both = [$purchased[$general->id], $purchased[$vip->id]];
    sort($both);
    $cases = [
        'a TicketType' => [static fn($q) => $q->ticketType($general), [$purchased[$general->id]]],
        'an ID' => [static fn($q) => $q->ticketType($general->id), [$purchased[$general->id]]],
        'an ID string' => [static fn($q) => $q->ticketType((string)$vip->id), [$purchased[$vip->id]]],
        'a list of IDs' => [static fn($q) => $q->ticketType([$general->id, $vip->id]), $both],
        'a negated ID' => [static fn($q) => $q->ticketType('not ' . $general->id), [$purchased[$vip->id]]],
        'an empty list' => [static fn($q) => $q->ticketType([]), []],
        'null' => [static fn($q) => $q->ticketType(null), $both],
        'ticketTypeId, unchanged' => [static fn($q) => $q->ticketTypeId($vip->id), [$purchased[$vip->id]]],
    ];

    foreach ($cases as $label => [$build, $expected]) {
        $actual = $ids($build);
        $check($actual === $expected, "ticketType() with $label must return " . json_encode($expected) . ', got ' . json_encode($actual) . '.');
    }

    try {
        $count = (int)PurchasedTicket::find()->eventId($event->id)->status(null)->ticketType($general->id)->count();
    } catch (Throwable $e) {
        $count = get_class($e) . ': ' . strtok($e->getMessage(), "\n");
    }

    $check($count === 1, 'count() with a ticket type ID must be 1, got ' . json_encode($count) . '.');

    try {
        $output = $app->view->renderString('{{ craft.events.purchasedTickets().eventId(eventId).ticketType(typeId).status(null).ids()|length }}', ['eventId' => $event->id, 'typeId' => $vip->id]);
    } catch (Throwable $e) {
        $output = get_class($e) . ': ' . strtok($e->getMessage(), "\n");
    }

    $check($output === '1', 'Twig ticketType(id) must find one purchased ticket, got ' . $output);
} finally {
    $transaction->rollBack();
}

foreach ($failures as $failure) {
    echo "FAIL $failure\n";
}

if ($failures) {
    echo count($failures) . " of $checks purchased ticket ticketType param checks failed on PHP " . PHP_VERSION . ".\n";
    exit(1);
}

echo "Passed $checks purchased ticket ticketType param checks on PHP " . PHP_VERSION . ".\n";
