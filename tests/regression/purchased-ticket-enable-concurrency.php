<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\events\ModelEvent;
use craft\helpers\StringHelper;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use yii\base\Event as YiiEvent;

// Enabling a disabled purchased ticket on its CP edit page must hold the event's capacity lock until
// the ticket is saved, so a checkout can't take the same last seat between the check and the write.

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

$wait = static function(string $file, float $seconds = 20): void {
    $deadline = microtime(true) + $seconds;

    while (!is_file($file)) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException("Timed out waiting for $file.");
        }

        usleep(20000);
    }
};

// Worker: enable purchased ticket <id> through the CP controller, pausing after the capacity check until told to go.
if (($argv[1] ?? null) === '--enable') {
    [$id, $barrier] = [(int)$argv[2], $argv[3]];
    $app->getUser()->setIdentity(User::find()->admin()->one());
    // The plugin picks its console controllers when PHP runs from the command line, so point it at the web ones.
    Events::$plugin->controllerNamespace = 'verbb\\events\\controllers';
    YiiEvent::on(PurchasedTicket::class, PurchasedTicket::EVENT_BEFORE_SAVE, static function(ModelEvent $event) use ($id, $barrier, $wait): void {
        if ($event->sender->id === $id && $event->isValid) {
            file_put_contents($barrier . '.checked', 'checked');
            $wait($barrier . '.go');
        }
    });
    $app->request->setBodyParams([$app->request->csrfParam => $app->request->getCsrfToken(), 'id' => $id, 'enabled' => '1']);
    $app->runAction('events/purchased-tickets/save');
    echo json_encode(['enabled' => (bool)(new Query())->select(['enabled'])->from(Table::ELEMENTS)->where(['id' => $id])->scalar()]), "\n";
    exit;
}

// Worker: complete order <id>, which allocates its tickets under the event lock.
if (($argv[1] ?? null) === '--allocate') {
    $order = Commerce::getInstance()->getOrders()->getOrderById((int)$argv[2]);
    file_put_contents($argv[3] . '.allocating', 'allocating');
    $order->markAsComplete();
    echo json_encode(['tickets' => (int)PurchasedTicket::find()->orderId($order->id)->status(null)->count()]), "\n";
    exit;
}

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
$cart = static function(Ticket $ticket) use ($siteId, $save): Order {
    $order = new Order(['number' => StringHelper::randomString(32), 'orderSiteId' => $siteId, 'storeId' => Commerce::getInstance()->getStores()->getCurrentStore()->id, 'email' => 'enable-race-' . StringHelper::randomString(8) . '@example.test']);
    $save($order);
    $order->addLineItem(Commerce::getInstance()->getLineItems()->create($order, ['purchasableId' => $ticket->id, 'qty' => 1, 'options' => []]));
    $save($order);

    return $order;
};
$worker = static function(array $args): array {
    $process = proc_open([PHP_BINARY, __FILE__, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]);

    return [$process, $pipes];
};
$finish = static function(array $worker): array {
    [$process, $pipes] = $worker;
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);

    return [$code, $output, $error];
};

// These fixtures must be committed so the workers' connections can see them.
$app->getUser()->setIdentity(User::find()->admin()->one());
$barrier = tempnam(sys_get_temp_dir(), 'events-enable-');
unlink($barrier);
$event = null;
$orders = [];
$running = [];

try {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Enable purchased ticket race']);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+92 days 10:00'), 'endDate' => new DateTime('+92 days 12:00')]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Solo', 'price' => 0, 'capacity' => 1]));
    $event->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->status(null)->one();

    // Order A takes the only seat, then its purchased ticket is disabled, which frees the seat.
    $orders[] = $orderA = $cart($ticket);
    $check($orderA->markAsComplete(), 'Order A completes.');
    $purchase = PurchasedTicket::find()->orderId($orderA->id)->status(null)->one();
    $purchase->enabled = false;
    $save($purchase);
    $check(Ticket::find()->id($ticket->id)->status(null)->one()->getStock() === 1, 'The disabled purchased ticket frees the seat.');
    $orders[] = $orderB = $cart(Ticket::find()->id($ticket->id)->status(null)->one());

    // Staff enable the purchased ticket. The worker pauses after the capacity check passed (one seat free).
    $running['enable'] = $worker(['--enable', (string)$purchase->id, $barrier]);
    $wait($barrier . '.checked');

    // Meanwhile order B is completed and tries to take the same seat.
    $running['allocate'] = $worker(['--allocate', (string)$orderB->id, $barrier]);
    $wait($barrier . '.allocating');
    usleep(2500000);
    $status = proc_get_status($running['allocate'][0]);
    $allocationWaited = $status['running'];
    file_put_contents($barrier . '.go', 'go');

    [$code, $output, $error] = $finish($running['enable']);
    unset($running['enable']);
    $check($code === 0, 'The enable worker runs: ' . $output . $error);
    $enabled = json_decode(trim($output), true, 512, JSON_THROW_ON_ERROR)['enabled'];
    [$code, $output, $error] = $finish($running['allocate']);
    unset($running['allocate']);
    // proc_get_status() takes the exit code of a process that had already finished, so proc_close() then returns -1
    $code = $allocationWaited ? $code : $status['exitcode'];
    $check($code === 0, 'The allocation worker runs: ' . $output . $error);
    $allocated = json_decode(trim($output), true, 512, JSON_THROW_ON_ERROR)['tickets'];

    $seats = Events::$plugin->getPurchasedTickets()->getPurchasedSeatsCountForEvent($event->id);
    $check($enabled && $seats <= 1, 'Enabling and a checkout at the same time don’t oversell the last seat: ' . json_encode(['enabled' => $enabled, 'orderBTickets' => $allocated, 'seats' => $seats, 'checkoutWaitedForTheLock' => $allocationWaited]));
    $check($allocationWaited && $allocated === 0, 'The checkout waits for the enable to commit, then finds no seat.');
} finally {
    foreach ($running as $worker) {
        proc_terminate($worker[0]);
        proc_close($worker[0]);
    }

    if ($event) {
        foreach (PurchasedTicket::find()->eventId($event->id)->status(null)->all() as $purchase) {
            $app->elements->deleteElement($purchase, true);
        }
    }

    foreach ($orders as $order) {
        $app->elements->deleteElement($order, true);
    }

    if ($event) {
        $app->elements->deleteElement($event, true);
    }

    foreach (glob($barrier . '.*') as $file) {
        unlink($file);
    }
}

echo "Passed $checks purchased ticket enable concurrency checks on PHP " . PHP_VERSION . ".\n";
