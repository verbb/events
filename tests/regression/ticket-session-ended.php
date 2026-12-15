<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\helpers\StringHelper;
use craft\web\View;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\models\Settings;

// With Stop Sales When Sessions End on (the default for new installs), a ticket stops selling once its session's end
// date has passed. An all-day session sells until the end of its last day. With it off, ended sessions keep selling.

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
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'The connected database must match the explicitly named disposable database.');

$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0];
$siteId = $app->getSites()->getPrimarySite()->id;
$settings = Events::$plugin->getSettings();
// No one is signed in, so this is the system time zone
$tz = new DateTimeZone($app->getTimeZone());
$today = new DateTime('today', $tz);
$commerceAvailable = static function(Ticket $ticket) use ($siteId): bool {
    $order = new Order(['number' => StringHelper::UUID(), 'orderSiteId' => $siteId, 'storeId' => Commerce::getInstance()->getStores()->getCurrentStore()->id]);

    return Commerce::getInstance()->getPurchasables()->isPurchasableAvailable($ticket, $order);
};

$check((new Settings())->stopSalesWhenSessionsEnd === true, 'Stop Sales When Sessions End is on by default, as on a new install.');
$pane = $app->getView()->renderTemplate('events/settings/_panes/tickets', ['settings' => $settings], View::TEMPLATE_MODE_CP);
$check(str_contains($pane, 'Stop Sales When Sessions End') && str_contains($pane, 'name="stopSalesWhenSessionsEnd"'), 'The Tickets settings page has the setting.');
$original = $settings->stopSalesWhenSessionsEnd;
$transaction = $app->db->beginTransaction();

try {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Session ended', 'postDate' => new DateTime('-30 days')]);
    $save($event);
    $sessions = [
        'ended' => ['startDate' => new DateTime('-1 day -2 hours'), 'endDate' => new DateTime('-1 day')],
        'just ended' => ['startDate' => new DateTime('-2 hours'), 'endDate' => new DateTime('-1 minute')],
        'in progress' => ['startDate' => new DateTime('-1 hour'), 'endDate' => new DateTime('+1 hour')],
        'future' => ['startDate' => new DateTime('+30 days'), 'endDate' => new DateTime('+30 days +2 hours')],
        // All-day sessions are stored from midnight to midnight
        'all day today' => ['startDate' => clone $today, 'endDate' => clone $today, 'allDay' => true],
        'all day yesterday' => ['startDate' => (clone $today)->modify('-1 day'), 'endDate' => (clone $today)->modify('-1 day'), 'allDay' => true],
        // Or with the end of the day as the end date
        'all day today to 23:59' => ['startDate' => clone $today, 'endDate' => (clone $today)->setTime(23, 59, 59), 'allDay' => true],
        'all day yesterday to 23:59' => ['startDate' => (clone $today)->modify('-1 day'), 'endDate' => (clone $today)->modify('-1 day')->setTime(23, 59, 59), 'allDay' => true],
        // The control panel can save times on all-day sessions too. They still sell until the end of the day.
        'all day today, 00:00 to 00:01' => ['startDate' => clone $today, 'endDate' => (clone $today)->setTime(0, 1), 'allDay' => true],
        'all day yesterday, 10:00 to 17:00' => ['startDate' => (clone $today)->modify('-1 day')->setTime(10, 0), 'endDate' => (clone $today)->modify('-1 day')->setTime(17, 0), 'allDay' => true],
    ];
    $sessionIds = [];

    foreach ($sessions as $case => $attributes) {
        $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId] + $attributes);
        $save($session);
        $sessionIds[$case] = $session->id;
    }

    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 10, 'capacity' => 20]));
    $event->updateTickets();
    $ticket = static fn(string $case): Ticket => Ticket::find()->sessionId($sessionIds[$case])->status(null)->one();
    $expected = ['ended' => false, 'just ended' => false, 'in progress' => true, 'future' => true, 'all day today' => true, 'all day yesterday' => false, 'all day today to 23:59' => true, 'all day yesterday to 23:59' => false, 'all day today, 00:00 to 00:01' => true, 'all day yesterday, 10:00 to 17:00' => false];

    // On: ended sessions stop selling everywhere availability is checked.
    $settings->stopSalesWhenSessionsEnd = true;

    foreach ($expected as $case => $available) {
        $check($ticket($case)->getIsAvailable() === $available, "$case: ticket availability with the setting on.");
        $check($commerceAvailable($ticket($case)) === $available, "$case: Commerce availability agrees.");
        $check(Session::find()->id($sessionIds[$case])->status(null)->one()->getIsAvailable() === $available, "$case: session availability agrees.");
    }

    // A control panel request uses the signed-in user's time zone. All-day sessions still end with the system's day.
    $app->setTimeZone($tz->getName() === 'Australia/Sydney' ? 'America/Los_Angeles' : 'Australia/Sydney');

    foreach ($expected as $case => $available) {
        $check($ticket($case)->getIsAvailable() === $available, "$case: ticket availability in another time zone (" . $app->getTimeZone() . ').');
    }

    $app->setTimeZone($tz->getName());

    $listed = Event::find()->id($event->id)->one()->getAvailableTickets()->map(fn(Ticket $ticket) => $ticket->sessionId)->all();
    sort($listed);
    $wanted = array_values(array_map(fn($case) => $sessionIds[$case], array_keys(array_filter($expected))));
    sort($wanted);
    $check($listed === $wanted, 'The event lists only tickets of sessions that haven’t ended: ' . json_encode([$listed, $wanted]));

    // An existing cart loses a ticket whose session has ended.
    $order = new Order(['number' => StringHelper::UUID(), 'orderSiteId' => $siteId, 'storeId' => Commerce::getInstance()->getStores()->getCurrentStore()->id]);
    $order->addLineItem(Commerce::getInstance()->getLineItems()->create($order, ['purchasableId' => $ticket('ended')->id, 'qty' => 1]));
    $order->addLineItem(Commerce::getInstance()->getLineItems()->create($order, ['purchasableId' => $ticket('future')->id, 'qty' => 1]));
    $order->validateLineItems();
    $check(array_map(fn($lineItem) => $lineItem->purchasableId, $order->getLineItems()) === [$ticket('future')->id], 'Cart validation removes the ended session’s ticket.');

    // Off: ended sessions keep selling, as before.
    $settings->stopSalesWhenSessionsEnd = false;

    foreach (array_keys($expected) as $case) {
        $check($ticket($case)->getIsAvailable() && $commerceAvailable($ticket($case)), "$case: with the setting off, the ticket stays on sale.");
    }
} finally {
    $settings->stopSalesWhenSessionsEnd = $original;
    $app->setTimeZone($tz->getName());

    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks session ended checks on PHP " . PHP_VERSION . ".\n";
