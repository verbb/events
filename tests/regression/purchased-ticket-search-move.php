<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\helpers\StringHelper;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// A purchased ticket is searched by its event, ticket and order. Moving it to another ticket or order on its edit page
// must update those keywords, while saves that move nothing must not queue a search update.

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
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ACCEPT'] = 'application/json';
$_SERVER['REQUEST_URI'] = '/' . (getenv('VERBB_TEST_CP_TRIGGER') ?: 'admin') . '/actions/events/purchased-tickets/save';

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
$siteId = $app->sites->getPrimarySite()->id;
$load = static fn(int $id): PurchasedTicket => PurchasedTicket::find()->id($id)->status(null)->one();

// Runs the purchased ticket's pending search job, if one was queued, and returns whether there was one.
$index = static function(int $id) use ($app): bool {
    $pending = (new Query())->from(Table::SEARCHINDEXQUEUE)->where(['elementId' => $id, 'reserved' => false])->exists();

    foreach ((new Query())->select('siteId')->from(Table::ELEMENTS_SITES)->where(['elementId' => $id])->column() as $indexSiteId) {
        $app->search->indexElementIfQueued($id, (int)$indexSiteId, PurchasedTicket::class);
    }

    return $pending;
};
$keywords = static fn(int $id): array => array_map('trim', (new Query())->select(['attribute', 'keywords'])->from(Table::SEARCHINDEX)->where(['elementId' => $id, 'siteId' => $siteId, 'attribute' => ['event', 'ticket', 'order']])->pairs());

// The CP edit page's Save, through the controller. The plugin picks its console controllers when PHP runs from the
// command line, so point it at the web ones.
Events::$plugin->controllerNamespace = 'verbb\\events\\controllers';
$cpSave = static function(int $id, Ticket $ticket, Order $order) use ($app): void {
    $app->controller = null;
    $app->request->setQueryParams([]);
    $app->request->setBodyParams([
        $app->request->csrfParam => $app->request->getCsrfToken(),
        'id' => $id,
        'enabled' => '1',
        'ticketId' => [$ticket->id],
        'orderId' => [$order->id],
    ]);
    $app->runAction('events/purchased-tickets/save');
};

// Craft queues search updates for web requests, and runs them straight away on the command line.
$app->request->setIsConsoleRequest(false);

$transaction = $app->db->beginTransaction();

try {
    $app->getUser()->setIdentity(User::find()->admin()->one());
    $tickets = [];

    foreach (['Spring Gala' => 'Dinner Seat', 'Harbour Cruise' => 'Deck Pass'] as $title => $ticketTitle) {
        $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-1 day')]);
        $save($event);
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+80 days 10:00'), 'endDate' => new DateTime('+80 days 12:00')]));
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => $ticketTitle, 'price' => 10, 'capacity' => 20]));
        $event->updateTickets();
        $tickets[$title] = Ticket::find()->eventId($event->id)->one();
    }

    $order = static function(string $reference) use ($siteId, $save): Order {
        $order = new Order(['number' => StringHelper::randomString(32), 'orderSiteId' => $siteId, 'storeId' => Commerce::getInstance()->getStores()->getCurrentStore()->id, 'email' => 'buyer@example.test', 'reference' => $reference]);
        $save($order);

        return $order;
    };
    $first = $order('alphaorder');
    $second = $order('betaorder');
    $ticket = $tickets['Spring Gala'];
    $purchased = new PurchasedTicket(['eventId' => $ticket->eventId, 'sessionId' => $ticket->sessionId, 'ticketId' => $ticket->id, 'ticketTypeId' => $ticket->typeId, 'orderId' => $first->id, 'checkedIn' => false]);
    $save($purchased);
    $id = $purchased->id;
    $index($id);
    $words = $keywords($id);
    $check($words['event'] === 'spring gala' && str_contains($words['ticket'], 'dinner seat') && $words['order'] === 'alphaorder', 'A new purchased ticket is indexed: ' . json_encode($words));

    // Saves that move nothing
    $cpSave($id, $tickets['Spring Gala'], $first);
    $check(!$index($id), 'Saving without moving the ticket doesn’t queue a search update.');
    $check(Events::$plugin->getPurchasedTickets()->checkInPurchasedTicket($load($id)) && !$index($id), 'Checking in doesn’t queue a search update.');

    // Another event's ticket
    $cpSave($id, $tickets['Harbour Cruise'], $first);
    $check($load($id)->eventId === $tickets['Harbour Cruise']->eventId, 'The ticket is moved to the other event.');
    $check($index($id), 'Moving the ticket queues a search update.');
    $words = $keywords($id);
    $check($words['event'] === 'harbour cruise' && str_contains($words['ticket'], 'deck pass'), 'A moved ticket is indexed under its new event and ticket: ' . json_encode($words));
    $check($words['order'] === 'alphaorder', 'Its order keywords are unchanged.');

    // Another order
    $cpSave($id, $tickets['Harbour Cruise'], $second);
    $index($id);
    $words = $keywords($id);
    $check($words['order'] === 'betaorder', 'A ticket moved to another order is indexed under that order: ' . json_encode($words));
    $check($words['event'] === 'harbour cruise', 'Its event keywords are unchanged.');

    // A script that moves the ticket by ID, with the index updated straight away
    $purchased = $load($id);
    $purchased->getEvent();
    $purchased->getTicket();
    $purchased->ticketId = $ticket->id;
    $purchased->eventId = $ticket->eventId;
    $purchased->sessionId = $ticket->sessionId;
    $purchased->ticketTypeId = $ticket->typeId;
    $purchased->updateSearchIndexImmediately = true;
    $save($purchased);
    $words = $keywords($id);
    $check($words['event'] === 'spring gala' && str_contains($words['ticket'], 'dinner seat'), 'A ticket moved by ID is indexed under its new event and ticket: ' . json_encode($words));
} finally {
    $transaction->rollBack();
}

echo "Passed $checks purchased ticket search checks on PHP " . PHP_VERSION . ".\n";
