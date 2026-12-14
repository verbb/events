<?php

use craft\db\Query;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fields\PlainText;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\services\Elements;
use verbb\events\Events;
use verbb\events\controllers\PurchasedTicketsController;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\events\PurchasedTicketEvent;
use verbb\events\records\PurchasedTicket as PurchasedTicketRecord;
use verbb\events\services\PurchasedTickets;
use yii\base\Event as YiiEvent;

// Checking a purchased ticket in or out while it's being cancelled must leave it cancelled. Each overlap runs the two
// operations in separate PHP processes, with the first one paused at a known point.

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
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ACCEPT'] = 'application/json';

require $appPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';
$app->getRequest()->enableCsrfValidation = false;

$waitFor = static function(string $file, float $seconds = 60): void {
    $deadline = microtime(true) + $seconds;

    while (!is_file($file)) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException("Timed out waiting for $file.");
        }

        usleep(20000);
    }
};
$load = static fn(int $id): PurchasedTicket => PurchasedTicket::find()->id($id)->status(null)->one();
$service = Events::$plugin->getPurchasedTickets();
$cpCheckIn = static function(int $id, array $fields = []) use ($app): void {
    $app->getRequest()->setIsCpRequest(true);
    $app->getRequest()->setBodyParams(['id' => $id, 'fields' => $fields]);
    (new PurchasedTicketsController('purchased-tickets', Events::$plugin))->runAction('check-in');
};

// Worker: run one operation on a ticket, pausing once at the given point until the test says go.
if (($argv[1] ?? null) === '--worker') {
    [, , $operation, $id, $barrier, $pause] = $argv;
    $app->user->setIdentity(User::find()->admin()->status(null)->one());
    $held = false;
    $hold = static function() use ($barrier, $waitFor, &$held): void {
        if (!$held) {
            $held = true;
            file_put_contents("$barrier.a-ready", 'ready');
            $waitFor("$barrier.a-go");
        }
    };

    match ($pause) {
        // Where request handlers run, after the ticket was loaded and before it's saved.
        'before-check-in' => YiiEvent::on(PurchasedTickets::class, PurchasedTickets::EVENT_BEFORE_CHECK_IN, $hold),
        'before-check-out' => YiiEvent::on(PurchasedTickets::class, PurchasedTickets::EVENT_BEFORE_CHECK_OUT, $hold),
        'before-validate' => YiiEvent::on(PurchasedTicket::class, PurchasedTicket::EVENT_BEFORE_VALIDATE, $hold),
        // As the save starts.
        'save' => YiiEvent::on(Elements::class, Elements::EVENT_BEFORE_SAVE_ELEMENT, static fn($event) => $event->element instanceof PurchasedTicket && $hold()),
        // Inside the save, with the element's row written and the purchased ticket's still to write.
        'between-rows' => YiiEvent::on(PurchasedTicketRecord::class, PurchasedTicketRecord::EVENT_BEFORE_UPDATE, $hold),
        'none' => null,
    };

    if ($operation === 'cp-check-in') {
        $cpCheckIn((int)$id);
        $result = null;
    } else {
        $purchasedTicket = $load((int)$id);

        if ($operation === 'save') {
            // Change something stored in the purchased ticket's own row, which isn't written otherwise.
            $purchasedTicket->checkedInDate = new DateTime();
        }

        file_put_contents("$barrier.$operation-loaded", 'loaded');
        $result = match ($operation) {
            'check-in' => $service->checkInPurchasedTicket($purchasedTicket),
            'check-out' => $service->checkOutPurchasedTicket($purchasedTicket),
            'save' => $app->elements->saveElement($purchasedTicket),
            'cancel' => $service->cancelPurchasedTicket($purchasedTicket, 'Refunded (worker)'),
        };
    }

    echo json_encode(['result' => $result]), "\n";
    exit;
}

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
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$app->user->setIdentity(User::find()->admin()->status(null)->one());

$row = static fn(int $id): array => (new Query())->select(['reservationStatus', 'checkedIn', 'cancelledReason', 'cancelledAt'])->from('{{%events_purchased_tickets}}')->where(['id' => $id])->one();
$isCancelled = static fn(array $state, string $reason): bool => $state['reservationStatus'] === PurchasedTicket::RESERVATION_STATUS_CANCELLED && $state['cancelledReason'] === $reason && $state['cancelledAt'] !== null && !$state['checkedIn'];

// These fixtures are committed so the worker processes can see them, and removed afterwards.
$event = null;
$workers = [];
$failures = [];
$barrier = tempnam(sys_get_temp_dir(), 'events-check-in-race-');
unlink($barrier);

$start = static function(string $operation, int $id, string $pause = 'none') use (&$workers, $barrier): void {
    $process = proc_open([PHP_BINARY, __FILE__, '--worker', $operation, (string)$id, $barrier, $pause], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

    if (!is_resource($process)) {
        throw new RuntimeException('A worker must start.');
    }

    fclose($pipes[0]);
    $workers[$operation] = [$process, $pipes];
    $file = $pause === 'none' ? "$barrier.$operation-loaded" : "$barrier.a-ready";
    $deadline = microtime(true) + 60;

    while (!is_file($file)) {
        if (!proc_get_status($process)['running'] || microtime(true) > $deadline) {
            proc_terminate($process);
            throw new RuntimeException("The $operation worker didn’t reach its starting point: " . mb_substr(stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]), 0, 400));
        }

        usleep(20000);
    }
};
$release = static fn() => file_put_contents("$barrier.a-go", 'go');
$finish = static function(string $operation) use (&$workers): ?bool {
    [$process, $pipes] = $workers[$operation];
    unset($workers[$operation]);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    if (proc_close($process) !== 0) {
        throw new RuntimeException("The $operation worker failed: " . mb_substr($output . $error, 0, 400));
    }

    return json_decode(trim($output), true, 512, JSON_THROW_ON_ERROR)['result'];
};
$reset = static function() use (&$workers, $barrier): void {
    foreach ($workers as [$process]) {
        proc_terminate($process);
        proc_close($process);
    }

    $workers = [];

    foreach (glob($barrier . '.*') as $file) {
        unlink($file);
    }
};
// Every case runs, so one failure doesn't hide the others.
$case = static function(string $name, callable $run) use (&$failures, $reset): void {
    try {
        $run();
    } catch (Throwable $e) {
        $failures[] = "$name: {$e->getMessage()}";
    } finally {
        $reset();
    }
};

try {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Check-in race', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+2 months'), 'endDate' => new DateTime('+2 months +2 hours')]);
    $save($session);
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Seat', 'price' => 10, 'capacity' => 20]);
    $save($ticketType);
    $event->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->siteId($siteId)->status(null)->one();
    $purchase = static function(bool $checkedIn = false) use ($event, $ticket, $save): int {
        $purchasedTicket = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $ticket->sessionId, 'ticketTypeId' => $ticket->typeId, 'ticketId' => $ticket->id, 'checkedIn' => $checkedIn, 'checkedInDate' => $checkedIn ? new DateTime() : null]);
        $save($purchasedTicket);

        return (int)$purchasedTicket->id;
    };

    // A cancellation commits after the other request loaded the ticket and before it saves.
    foreach ([
        'Check-in, then a cancellation before its save' => ['check-in', 'before-check-in', false],
        'Check-out, then a cancellation before its save' => ['check-out', 'before-check-out', true],
        'Control panel check-in, then a cancellation before its save' => ['cp-check-in', 'before-validate', false],
    ] as $name => [$operation, $pause, $checkedIn]) {
        $case($name, static function() use ($operation, $pause, $checkedIn, $purchase, $start, $release, $finish, $service, $load, $row, $isCancelled, $check): void {
            $id = $purchase($checkedIn);
            $start($operation, $id, $pause);
            $check($service->cancelPurchasedTicket($load($id), 'Refunded (test)'), 'The cancellation succeeds while the other request waits.');
            $release();
            $result = $finish($operation);
            $state = $row($id);
            $check($isCancelled($state, 'Refunded (test)'), 'The ticket must stay cancelled, with its reason, and not be checked in: ' . json_encode($state));
            $check($operation !== 'check-in' || $result === false, 'Checking in a ticket that was cancelled meanwhile fails.');
        });
    }

    // A cancellation starts while the other request is saving. It waits for the save, without a deadlock, then applies.
    foreach ([
        'Check-in saving as a cancellation starts' => ['check-in', 'save', false],
        'Check-in between its two rows as a cancellation starts' => ['check-in', 'between-rows', false],
        'Check-out between its two rows as a cancellation starts' => ['check-out', 'between-rows', true],
        'Ordinary save between its two rows as a cancellation starts' => ['save', 'between-rows', false],
    ] as $name => [$operation, $pause, $checkedIn]) {
        $case($name, static function() use ($operation, $pause, $checkedIn, $purchase, $start, $release, $finish, $row, $isCancelled, $check): void {
            $id = $purchase($checkedIn);
            $start($operation, $id, $pause);
            $start('cancel', $id);
            // Give the cancellation time to reach the rows the other request holds.
            usleep(3000000);
            $release();
            $saved = $finish($operation);
            $cancelled = $finish('cancel');
            $state = $row($id);
            $check($saved === true && $cancelled === true, 'Both requests succeed: ' . json_encode([$saved, $cancelled]));
            $check($isCancelled($state, 'Refunded (worker)'), 'The ticket ends cancelled and checked out: ' . json_encode($state));
        });
    }

    $case('A beforeCheckIn handler that saves the ticket', static function() use ($app, $purchase, $service, $load, $row, $check): void {
        $id = $purchase();
        $after = 0;
        $saveTicket = static fn(PurchasedTicketEvent $event) => $app->elements->saveElement($event->purchasedTicket);
        $countAfter = static function() use (&$after): void {
            $after++;
        };
        YiiEvent::on(PurchasedTickets::class, PurchasedTickets::EVENT_BEFORE_CHECK_IN, $saveTicket);
        YiiEvent::on(PurchasedTickets::class, PurchasedTickets::EVENT_AFTER_CHECK_IN, $countAfter);

        try {
            $result = $service->checkInPurchasedTicket($load($id));
        } finally {
            YiiEvent::off(PurchasedTickets::class, PurchasedTickets::EVENT_BEFORE_CHECK_IN, $saveTicket);
            YiiEvent::off(PurchasedTickets::class, PurchasedTickets::EVENT_AFTER_CHECK_IN, $countAfter);
        }

        $check($result && $after === 1 && $row($id)['checkedIn'], 'The check-in succeeds and reports it once: ' . json_encode([$result, $after, $row($id)]));
    });

    $case('In sequence', static function() use ($purchase, $service, $load, $row, $isCancelled, $cpCheckIn, $check): void {
        $id = $purchase();
        $check($service->checkInPurchasedTicket($load($id)), 'An active ticket checks in.');
        $check(!$service->checkInPurchasedTicket($load($id)), 'A checked-in ticket can’t check in again.');
        $check($service->checkOutPurchasedTicket($load($id)) && !$row($id)['checkedIn'] && $row($id)['reservationStatus'] === PurchasedTicket::RESERVATION_STATUS_ACTIVE, 'A checked-in ticket checks out and stays active.');
        $check($service->checkInPurchasedTicket($load($id)), 'A checked-out ticket checks in again.');
        $check($service->cancelPurchasedTicket($load($id), 'After entry'), 'A checked-in ticket can be cancelled.');
        $check($isCancelled($row($id), 'After entry'), 'Cancelling a checked-in ticket checks it out: ' . json_encode($row($id)));
        $check(!$service->checkInPurchasedTicket($load($id)), 'A cancelled ticket can’t check in.');
        $check(!$service->cancelPurchasedTicket($load($id)), 'A cancelled ticket can’t be cancelled again.');
        $check($service->restorePurchasedTicket($load($id)) && $row($id)['reservationStatus'] === PurchasedTicket::RESERVATION_STATUS_ACTIVE, 'A cancelled ticket can be restored.');
        $cpCheckIn($id);
        $check($row($id)['checkedIn'] && $row($id)['cancelledAt'] === null, 'A restored ticket checks in from the control panel with no cancellation details.');
    });

    $case('Control panel check-in with custom fields', static function() use ($app, $type, $purchase, $load, $row, $cpCheckIn, $check): void {
        $app->projectConfig->writeYamlAutomatically = false;
        $transaction = $app->db->beginTransaction();

        try {
            $field = new PlainText(['name' => 'Check-in note', 'handle' => 'checkInRaceNote', 'charLimit' => 10]);
            $check($app->fields->saveField($field), 'The fixture field saves.');
            $layout = new FieldLayout(['type' => TicketType::class]);
            $layout->setTabs([new FieldLayoutTab(['layout' => $layout, 'name' => 'Content', 'elements' => [new CustomField($field)]])]);
            $check($app->fields->saveLayout($layout), 'The fixture layout saves.');
            $type->ticketTypeFieldLayoutId = $layout->id;
            $type->getBehavior('ticketFieldLayout')->setFieldLayout($layout);
            $app->db->createCommand()->update('{{%events_event_types}}', ['ticketTypeFieldLayoutId' => $layout->id], ['id' => $type->id])->execute();
            $content = static fn(int $id): string => (string)(new Query())->select('content')->from('{{%elements_sites}}')->where(['elementId' => $id])->scalar();

            $id = $purchase();
            $cpCheckIn($id, ['checkInRaceNote' => 'Far too long to save']);
            $returned = $app->getUrlManager()->getRouteParams()['purchasedTicket'] ?? null;
            $check($returned?->hasErrors('checkInRaceNote') && !$returned->checkedIn, 'An invalid field is returned with its error, on a ticket that isn’t checked in.');
            $check(!$row($id)['checkedIn'] && !str_contains($content($id), 'Far too long'), 'A ticket with an invalid field isn’t checked in or saved.');
            $cpCheckIn($id, ['checkInRaceNote' => 'VIP']);
            $check($row($id)['checkedIn'] && str_contains($content($id), 'VIP'), 'Checking in saves the posted fields: ' . json_encode([$row($id), $content($id)]));
        } finally {
            $transaction->rollBack();
        }
    });
} finally {
    $reset();

    if ($event) {
        foreach (PurchasedTicket::find()->eventId($event->id)->status(null)->all() as $purchasedTicket) {
            $app->elements->deleteElement($purchasedTicket, true);
        }

        $app->elements->deleteElement($event, true);
    }
}

if ($failures) {
    throw new RuntimeException(count($failures) . " failed, $checks checks passed.\n- " . implode("\n- ", $failures));
}

echo "Passed $checks check-in and cancellation race checks on PHP " . PHP_VERSION . ".\n";
