<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\db\OrderQuery;
use craft\commerce\elements\Order;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\models\GqlSchema;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use yii\base\Event as YiiEvent;

// A list of purchased tickets loads its orders, customers and addresses together when a name, email or order is first
// needed. The values are the same as for a purchased ticket loaded on its own, and nothing is kept once the list is gone.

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
$save = static function($element, bool $validate = true) use ($app): void {
    if (!$app->elements->saveElement($element, $validate)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$app->config->general->enableGraphqlCaching = false;
$transaction = $app->db->beginTransaction();

try {
    $makeEvent = static function() use ($save, $type, $siteId): Ticket {
        $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Order loading', 'postDate' => new DateTime('-1 day')]);
        $save($event);
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+1 month'), 'endDate' => new DateTime('+1 month +2 hours')]));
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Standard', 'price' => 25]));
        $event->updateTickets();

        return Ticket::find()->eventId($event->id)->status(null)->one();
    };
    $customer = static function(?string $firstName = null, ?string $lastName = null) use ($save): User {
        $id = strtolower(StringHelper::randomString(12));
        $user = new User(['username' => $id, 'email' => "$id@example.test", 'firstName' => $firstName, 'lastName' => $lastName]);
        $save($user, false);

        return $user;
    };
    $order = static function(User $user, ?string $billing = null, ?string $shipping = null) use ($save): Order {
        $order = new Order(['number' => Commerce::getInstance()->getCarts()->generateCartNumber(), 'customer' => $user]);

        foreach (['setBillingAddress' => $billing, 'setShippingAddress' => $shipping] as $method => $name) {
            if ($name !== null) {
                $order->$method(['firstName' => $name, 'lastName' => $name ? 'Address' : '', 'countryCode' => 'AU', 'addressLine1' => '1 Main St', 'locality' => 'Melbourne', 'postalCode' => '3000', 'administrativeArea' => 'VIC']);
            }
        }

        $save($order, false);

        return $order;
    };
    $purchase = static function(Ticket $ticket, ?Order $order) use ($save): PurchasedTicket {
        $purchasedTicket = new PurchasedTicket(['eventId' => $ticket->eventId, 'sessionId' => $ticket->sessionId, 'ticketTypeId' => $ticket->typeId, 'ticketId' => $ticket->id, 'orderId' => $order?->id]);
        $save($purchasedTicket);

        return $purchasedTicket;
    };
    $list = static fn(Ticket $ticket): array => PurchasedTicket::find()->eventId($ticket->eventId)->status(null)->indexBy('id')->all();
    $values = static fn(PurchasedTicket $purchasedTicket): array => [$purchasedTicket->getFirstName(), $purchasedTicket->getLastName(), $purchasedTicket->getEmail(), $purchasedTicket->getOrder()?->id, $purchasedTicket->getCustomer()?->id];

    $orderQueries = 0;
    YiiEvent::on(OrderQuery::class, OrderQuery::EVENT_BEFORE_PREPARE, static function() use (&$orderQueries): void {
        $orderQueries++;
    });
    $app->db->enableProfiling = true;
    $logger = Yii::getLogger();
    $logger->flushInterval = PHP_INT_MAX;
    $statements = static function(callable $run) use ($logger): int {
        $logger->messages = [];
        $run();
        $count = count($logger->getProfiling(['yii\db\Command::query']));
        $logger->messages = [];

        return $count;
    };

    // Each kind of customer and order
    $ticket = $makeEvent();
    $member = $customer('Mem', 'Ber');
    $guest = $customer();
    $suspended = $customer('Sus', 'Pended');
    $disabled = $customer('Dis', 'Abled');
    $deleted = $customer('Del', 'Eted');
    Db::update('{{%users}}', ['suspended' => true], ['id' => $suspended->id]);
    Db::update('{{%elements}}', ['enabled' => false], ['id' => $disabled->id]);
    $group = $order($member, 'Billing');
    $billing = $order($guest, 'Billing', 'Shipping');
    $shipping = $order($guest, null, 'Shipping');
    $unnamed = $order($guest, '', 'Shipping');
    $bare = $order($guest);
    $suspendedOrder = $order($suspended);
    $disabledOrder = $order($disabled);
    $trashed = $order($member);
    $gone = $order($member);
    $customerGone = $order($deleted, 'Billing');
    $foreign = $order($guest, null, 'Own');
    Db::update('{{%commerce_orders}}', ['billingAddressId' => $billing->billingAddressId], ['id' => $foreign->id]);

    $cases = [
        'a named account' => [$purchase($ticket, $group), ['Mem', 'Ber', $member->email, $group->id, $member->id]],
        'a second ticket on the order' => [$purchase($ticket, $group), ['Mem', 'Ber', $member->email, $group->id, $member->id]],
        'a guest with a billing address' => [$purchase($ticket, $billing), ['Billing', 'Address', $guest->email, $billing->id, $guest->id]],
        'a guest with a shipping address' => [$purchase($ticket, $shipping), ['Shipping', 'Address', $guest->email, $shipping->id, $guest->id]],
        'a guest whose billing address has no name' => [$purchase($ticket, $unnamed), ['Shipping', 'Address', $guest->email, $unnamed->id, $guest->id]],
        'a guest without an address' => [$purchase($ticket, $bare), [null, null, $guest->email, $bare->id, $guest->id]],
        'a suspended customer' => [$purchase($ticket, $suspendedOrder), ['Sus', 'Pended', $suspended->email, $suspendedOrder->id, $suspended->id]],
        'a disabled customer' => [$purchase($ticket, $disabledOrder), ['Dis', 'Abled', $disabled->email, $disabledOrder->id, $disabled->id]],
        'an order with another order’s address' => [$purchase($ticket, $foreign), ['Own', 'Address', $guest->email, $foreign->id, $guest->id]],
        'an order in the trash' => [$purchase($ticket, $trashed), [null, null, null, null, null]],
        'a permanently deleted order' => [$purchase($ticket, $gone), [null, null, null, null, null]],
        'a customer in the trash' => [$purchase($ticket, $customerGone), null],
        'no order' => [$purchase($ticket, null), [null, null, null, null, null]],
    ];
    $app->elements->deleteElement($trashed);
    $app->elements->deleteElement($gone, true);
    $app->elements->deleteElement($deleted);

    $purchasedTickets = $list($ticket);
    $check(count($purchasedTickets) === count($cases), 'The list has every purchased ticket.');

    foreach ($cases as $label => [$purchasedTicket, $expected]) {
        $alone = $values(PurchasedTicket::find()->id($purchasedTicket->id)->status(null)->one());
        $listed = $values($purchasedTickets[$purchasedTicket->id]);
        $check($listed === $alone, "The list has the same values for $label as loading it on its own: " . json_encode([$listed, $alone]));

        if ($expected) {
            $check($listed === $expected, "The list has the right values for $label: " . json_encode([$listed, $expected]));
        }
    }

    // The control panel's columns
    $purchasedTickets = $list($ticket);
    [$memberTicket, $guestTicket, $bareTicket] = [$cases['a named account'][0], $cases['a guest with a billing address'][0], $cases['a guest without an address'][0]];
    $check($purchasedTickets[$memberTicket->id]->getAttributeHtml('customer') === $member->email && $purchasedTickets[$memberTicket->id]->getAttributeHtml('customerFullName') === 'Mem Ber', 'The customer columns show an account.');
    $check($purchasedTickets[$guestTicket->id]->getAttributeHtml('customerFirstName') === 'Billing' && $purchasedTickets[$guestTicket->id]->getAttributeHtml('customerFullName') === 'Billing Address', 'The customer columns show a guest’s address.');
    $check($purchasedTickets[$bareTicket->id]->getAttributeHtml('customerLastName') === '[Guest]', 'The customer columns show an unnamed guest.');

    // Lists of different lengths, of named customers and guests
    $fill = static function(Ticket $ticket, int $count) use ($purchase, $order, $customer): void {
        for ($i = 0; $i < $count; $i++) {
            $purchase($ticket, $i % 2 ? $order($customer("First$i", 'Last')) : $order($customer(), "Billing$i"));
        }
    };
    $short = $makeEvent();
    $long = $makeEvent();
    $fill($short, 4);
    $fill($long, 24);
    $names = static fn(array $purchasedTickets): array => array_map($values, array_values($purchasedTickets));
    $names($list($short));
    $shortCount = $statements(fn() => $names($list($short)));
    $longCount = $statements(fn() => $names($list($long)));
    $check($shortCount === $longCount, "Names and emails don’t run statements for each ticket: $longCount for 24 tickets, and $shortCount for 4.");
    $check(array_filter(array_column($names($list($long)), 0)) === array_column($names($list($long)), 0), 'Every ticket in the longer list has a name.');

    $schema = new GqlSchema(['name' => 'Order loading', 'uid' => StringHelper::UUID(), 'scope' => array_merge(
        array_map(fn($site) => "sites.$site->uid:read", $app->sites->getAllSites()),
        ["eventsEventTypes.$type->uid:read", "eventsPurchasedTickets.$type->uid:read"],
    )]);
    $graphql = static function(Ticket $ticket) use ($app, $schema): array {
        $result = $app->gql->executeQuery($schema, "{ eventsPurchasedTickets(eventId: $ticket->eventId) { firstName lastName email } }");

        if (!empty($result['errors'])) {
            throw new RuntimeException(json_encode($result['errors']));
        }

        return array_map('array_values', $result['data']['eventsPurchasedTickets']);
    };
    $graphql($short);
    $shortCount = $statements(fn() => $graphql($short));
    $longCount = $statements(fn() => $graphql($long));
    $check($shortCount === $longCount, "GraphQL doesn’t run statements for each ticket: $longCount for 24 tickets, and $shortCount for 4.");
    $check($graphql($long) === array_map(fn(array $row) => array_slice($row, 0, 3), $names($list($long))), 'GraphQL returns the same names and emails.');

    // Nothing is loaded for a list that doesn't need it
    $orderQueries = 0;
    $titles = array_map(fn(PurchasedTicket $purchasedTicket) => $purchasedTicket->title . $purchasedTicket->getTicketType()->title, $list($long));
    $check(count($titles) === 24 && $orderQueries === 0, 'A list without names doesn’t load orders.');

    // Changes made after the list was loaded
    $purchasedTickets = array_values($list($long));
    [$first, $second, $third, $fourth] = $purchasedTickets;
    $first->getFirstName();
    $second->setOrder($group);
    $check($values($second) === ['Mem', 'Ber', $member->email, $group->id, $member->id], 'A ticket given another order uses that one.');
    $third->setCustomer($member);
    $check($third->getFirstName() === 'Mem' && $third->getEmail() === $member->email, 'A ticket given another customer uses that one.');
    $fourth->orderId = $purchasedTickets[5]->orderId;
    $renamed = $app->users->getUserById($purchasedTickets[5]->getOrder()->getCustomerId());
    $renamed->firstName = 'Renamed';
    $save($renamed, false);
    $save($fourth);
    $check($fourth->getOrder()?->id === $purchasedTickets[5]->orderId && $fourth->getFirstName() === PurchasedTicket::find()->id($fourth->id)->status(null)->one()->getFirstName(), 'A ticket moved to another order in the list looks it up again.');
    Db::update('{{%commerce_orders}}', ['reference' => 'changed-since'], ['id' => $second->orderId]);
    $second->setOrder(null);
    $check($second->getOrder()?->id === $second->orderId && $second->getOrder()->reference === 'changed-since', 'Clearing a ticket’s order looks up its own again.');

    // The next list, as in a queue worker's next job, starts again
    $stale = $list($long);
    $names($stale);
    $reference = WeakReference::create(reset($stale)->getOrder());
    $user = reset($stale)->getOrder()->getCustomer();
    $user->firstName = 'Changed';
    $user->lastName = 'Since';
    $save($user, false);
    $id = array_key_first($stale);
    $fresh = $list($long);
    $check($fresh[$id]->getFirstName() === 'Changed' && $fresh[$id]->getLastName() === 'Since', 'A new list has a name that’s changed since the last one.');
    unset($stale, $fresh, $user);
    gc_collect_cycles();
    $check($reference->get() === null, 'Orders are released along with their list.');

    // Long lists load their orders in parts, and only the parts that are needed
    $large = $makeEvent();
    $buyer = $customer('Bu', 'Yer');

    for ($i = 0; $i < 105; $i++) {
        $purchase($large, $order($buyer));
    }

    $purchasedTickets = array_values($list($large));
    $orderQueries = 0;
    $purchasedTickets[0]->getFirstName();
    $check($orderQueries === 1, 'Reading one name from a long list loads part of it.');
    $check(array_unique(array_column($names($purchasedTickets), 0)) === ['Bu'] && count(array_unique(array_column($names($purchasedTickets), 3))) === 105 && $orderQueries === 2, "Reading every name loads the rest: $orderQueries order queries for 105 orders.");
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks purchased ticket list order checks on PHP " . PHP_VERSION . ".\n";
