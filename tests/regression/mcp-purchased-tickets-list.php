<?php

use craft\commerce\elements\db\OrderQuery;
use craft\commerce\elements\Order;
use craft\commerce\Plugin as Commerce;
use craft\elements\db\AddressQuery;
use craft\elements\db\ElementQuery;
use craft\elements\db\UserQuery;
use craft\elements\User;
use craft\helpers\Db;
use craft\mcp\elements\ElementAdapterRegistry;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\integrations\mcp\TicketMcpTools;
use yii\base\Event as YiiEvent;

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

if (!class_exists(ElementAdapterRegistry::class)) {
    echo json_encode(['skipped' => 'Craft’s MCP server needs Craft 5.12 or later.']), "\n";
    return;
}

$save = static function($element, bool $validate = true) use ($app): void {
    if (!$app->elements->saveElement($element, $validate)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$admin = User::find()->admin()->status(null)->one();
$check($admin !== null, 'An admin user is required.');
$app->user->setIdentity($admin);
$transaction = $app->db->beginTransaction();

try {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'MCP list regression', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+1 month'), 'endDate' => new DateTime('+1 month +2 hours')]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Standard', 'price' => 25, 'capacity' => 100]));
    $event->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->status(null)->one();

    $customer = static function(string $name, ?string $fullName) use ($save): User {
        $user = new User(['username' => uniqid("$name-"), 'email' => uniqid("$name-") . '@example.test', 'fullName' => $fullName]);
        $save($user, false);

        return $user;
    };
    $order = static function(User $user, ?string $billing, ?string $shipping, string $reference) use ($save): Order {
        $address = static fn(string $name) => ['fullName' => $name, 'countryCode' => 'AU', 'addressLine1' => '1 Main St', 'locality' => 'Melbourne', 'postalCode' => '3000', 'administrativeArea' => 'VIC'];
        $order = new Order(['number' => Commerce::getInstance()->getCarts()->generateCartNumber(), 'reference' => $reference, 'customer' => $user]);

        // An empty string is an address without a name.
        if ($billing !== null) {
            $order->setBillingAddress($address($billing));
        }

        if ($shipping !== null) {
            $order->setShippingAddress($address($shipping));
        }

        $save($order, false);

        return $order;
    };
    $purchase = static function(?Order $order, array $attributes = []) use ($event, $ticket, $save): PurchasedTicket {
        $purchasedTicket = new PurchasedTicket($attributes + [
            'eventId' => $event->id, 'sessionId' => $ticket->sessionId, 'ticketTypeId' => $ticket->typeId,
            'ticketId' => $ticket->id, 'orderId' => $order?->id, 'checkedIn' => false,
        ]);
        $save($purchasedTicket);

        return $purchasedTicket;
    };

    $member = $customer('member', 'Mem Ber');
    $guest = $customer('guest', null);
    $suspended = $customer('suspended', 'Sus Pended');
    Db::update('{{%users}}', ['suspended' => true], ['id' => $suspended->id]);
    $disabled = $customer('disabled', 'Dis Abled');

    $group = $order($member, 'Group Billing', 'Group Shipping', 'mcp-group');
    $billing = $order($guest, 'Guest Billing', null, 'mcp-billing');
    $shipping = $order($guest, null, 'Guest Shipping', 'mcp-shipping');
    $both = $order($guest, 'Both Billing', 'Both Shipping', 'mcp-both');
    $unnamed = $order($guest, '', 'Unnamed Shipping', 'mcp-unnamed');
    $bare = $order($guest, null, null, 'mcp-bare');
    $blocked = $order($suspended, null, null, 'mcp-suspended');
    $inactive = $order($disabled, null, null, 'mcp-disabled');
    Db::update('{{%elements}}', ['enabled' => false], ['id' => $disabled->id]);

    // Commerce ignores an address that belongs to another order.
    $foreign = $order($guest, null, 'Own Shipping', 'mcp-foreign');
    Db::update('{{%commerce_orders}}', ['billingAddressId' => $billing->billingAddressId], ['id' => $foreign->id]);
    $trashed = $order($member, 'Trashed Billing', null, 'mcp-trashed');

    $cases = [
        'first ticket of a group' => [$purchase($group), 'mcp-group', $member->email, 'Mem Ber'],
        'second ticket of a group' => [$purchase($group), 'mcp-group', $member->email, 'Mem Ber'],
        'cancelled ticket of a group' => [$purchase($group, ['reservationStatus' => PurchasedTicket::RESERVATION_STATUS_CANCELLED, 'cancelledAt' => new DateTime()]), 'mcp-group', $member->email, 'Mem Ber'],
        'guest with a billing address' => [$purchase($billing), 'mcp-billing', $guest->email, 'Guest Billing'],
        'guest with a shipping address' => [$purchase($shipping), 'mcp-shipping', $guest->email, 'Guest Shipping'],
        'guest with both addresses' => [$purchase($both), 'mcp-both', $guest->email, 'Both Billing'],
        'guest with an unnamed billing address' => [$purchase($unnamed), 'mcp-unnamed', $guest->email, null],
        'guest without addresses' => [$purchase($bare), 'mcp-bare', $guest->email, null],
        'suspended customer' => [$purchase($blocked), 'mcp-suspended', $suspended->email, 'Sus Pended'],
        'disabled customer' => [$purchase($inactive), 'mcp-disabled', $disabled->email, 'Dis Abled'],
        'order with another order’s billing address' => [$purchase($foreign), 'mcp-foreign', $guest->email, 'Own Shipping'],
        'trashed order' => [$purchase($trashed), null, null, null],
        'ticket without an order' => [$purchase(null), null, null, null],
    ];
    $check($app->elements->deleteElement($trashed), 'The trashed order fixture must be deleted.');

    $tools = $app->get('mcp')->getCapabilityContainer()->get(TicketMcpTools::class);
    $tools->listPurchasedTickets(eventId: $event->id);
    $queries = [];
    YiiEvent::on(ElementQuery::class, ElementQuery::EVENT_BEFORE_PREPARE, static function($event) use (&$queries): void {
        $queries[$event->sender::class] = ($queries[$event->sender::class] ?? 0) + 1;
    });
    $result = $tools->listPurchasedTickets(eventId: $event->id);
    $counts = $queries;
    $rows = array_column($result['purchasedTickets'], null, 'id');
    $check($result['count'] === count($cases) && count($rows) === count($cases), 'The list must return every purchased ticket of the event.');

    foreach ($cases as $label => [$purchasedTicket, $reference, $email, $name]) {
        $row = $rows[$purchasedTicket->id];
        $check(($row['order']['reference'] ?? null) === $reference && ($row['order']['email'] ?? null) === $email, "The $label must list its order: " . json_encode($row['order']));
        $check($row['customer'] === ['name' => $name, 'email' => $email], "The $label must list its customer: " . json_encode($row['customer']));
        $single = $tools->listPurchasedTickets(uid: $purchasedTicket->uid);
        $check($single['purchasedTickets'] === [$row], "Looking up the $label on its own must return the same row.");
    }

    $page = $tools->listPurchasedTickets(eventId: $event->id, limit: 5, offset: 5);
    $check($page['purchasedTickets'] === array_slice($result['purchasedTickets'], 5, 5) && $page['nextOffset'] === 10, 'A later page must return the same rows as the full list.');
    $check($tools->checkIn(uid: $cases['guest with both addresses'][0]->uid)['purchasedTicket']['customer'] === ['name' => 'Both Billing', 'email' => $guest->email], 'Checking in must still return the customer.');

    // The trashed order, the disabled customer and the other order’s address are still looked up on their own.
    foreach ([OrderQuery::class => 3, UserQuery::class => 2, AddressQuery::class => 2] as $class => $limit) {
        $check(($counts[$class] ?? 0) <= $limit, "The list must load its {$class} rows for the whole page, not for each ticket; ran " . ($counts[$class] ?? 0) . ' queries.');
    }
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks MCP purchased ticket list checks on PHP " . PHP_VERSION . ".\n";
