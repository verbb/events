<?php

use craft\commerce\elements\Order;
use craft\elements\User;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// An empty list of IDs on ticket and purchased ticket queries (for example the IDs of a query that matched nothing)
// matches nothing, as session and ticket type owner params do. Needs a disposable application with an event type.
// Fixtures roll back.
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
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Ticket empty array', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+3 months'), 'endDate' => new DateTime('+3 months +2 hours')]));
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'General', 'price' => 10, 'capacity' => 5]);
    $save($ticketType);
    $event->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->status(null)->one();
    $require($ticket !== null, 'The fixture must generate a ticket.');
    $customer = User::find()->admin(true)->one();
    $order = new Order(['customer' => $customer]);
    $save($order);
    $save(new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $ticket->sessionId, 'ticketTypeId' => $ticket->typeId, 'ticketId' => $ticket->id, 'orderId' => $order->id, 'checkedIn' => false]));
    $order->isCompleted = true;
    $app->db->createCommand()->update('{{%commerce_orders}}', ['isCompleted' => true], ['id' => $order->id])->execute();

    $suites = [
        'ticket' => [static fn() => Ticket::find()->status(null), ['eventId', 'event', 'sessionId', 'session', 'typeId', 'type']],
        'purchased ticket' => [static fn() => PurchasedTicket::find()->status(null), ['eventId', 'event', 'eventTypeId', 'sessionId', 'session', 'ticketId', 'ticket', 'ticketTypeId', 'ticketType', 'orderId', 'lineItemId', 'customerId']],
    ];

    foreach ($suites as $label => [$find, $params]) {
        $all = count($find()->ids());
        $require($all > 0, "There must be {$label}s to filter.");

        foreach ($params as $param) {
            $check($find()->$param([])->ids() === [], "$label $param([]) must match nothing.");
            $check((int)$find()->$param([])->count() === 0, "$label $param([]) count must be 0.");
            $check($find()->$param([])->one() === null && !$find()->$param([])->exists(), "$label $param([]) one()/exists() must find nothing.");
            // Unset and null still mean "no filter".
            $check(count($find()->$param(null)->ids()) === $all, "$label $param(null) must not filter.");
        }

        $check(count($find()->ids()) === $all, "An unfiltered $label query is unchanged.");
        $check(count($find()->eventId($event->id)->ids()) === 1 && count($find()->eventId([$event->id])->ids()) === 1, "$label eventId(id) still filters.");
    }

    // Other values keep filtering as before.
    $check(count(PurchasedTicket::find()->status(null)->ticketTypeId($ticketType->id)->ids()) === 1 && count(PurchasedTicket::find()->status(null)->orderId([$order->id])->ids()) === 1, 'Purchased ticket ID params still filter.');
    $check(count(PurchasedTicket::find()->status(null)->customerId($customer->id)->eventId($event->id)->ids()) === 1, 'customerId still filters.');
    $check(count(Ticket::find()->status(null)->sessionId([$ticket->sessionId])->typeId($ticket->typeId)->ids()) === 1, 'Ticket ID params still filter.');

    // The template pattern from the report: feed the IDs of an event query that matched nothing into the next query.
    $output = $app->view->renderString("{% set ids = craft.events.events().slug('ticket-empty-array-no-such-event').ids() %}{{ ids|length }}|{{ craft.events.tickets().eventId(ids).status(null).ids()|length }}|{{ craft.events.purchasedTickets().eventId(ids).status(null).ids()|length }}");
    $check($output === '0|0|0', 'Twig ticket and purchased ticket queries fed an empty ID list must return nothing: ' . $output);
} finally {
    $transaction->rollBack();
}

foreach ($failures as $failure) {
    echo "FAIL $failure\n";
}

if ($failures) {
    echo count($failures) . " of $checks ticket empty array checks failed on PHP " . PHP_VERSION . ".\n";
    exit(1);
}

echo "Passed $checks ticket empty array checks on PHP " . PHP_VERSION . ".\n";
