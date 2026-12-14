<?php

use craft\elements\conditions\StatusConditionRule;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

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
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$app->projectConfig->writeYamlAutomatically = false;

$transaction = $app->db->beginTransaction();

try {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Purchased ticket status regression', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+1 month'), 'endDate' => new DateTime('+1 month +2 hours')]);
    $save($session);
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Standard', 'price' => 25, 'capacity' => 20]);
    $save($ticketType);
    $event->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->status(null)->one();
    $check($ticket !== null, 'Ticket generation must succeed.');

    // One purchased ticket for each combination of enabled and reservation status.
    $ids = [];

    foreach (['active', 'activeDisabled', 'cancelled', 'cancelledDisabled'] as $key) {
        $purchase = new PurchasedTicket([
            'eventId' => $event->id,
            'sessionId' => $session->id,
            'ticketTypeId' => $ticketType->id,
            'ticketId' => $ticket->id,
            'enabled' => !str_ends_with($key, 'Disabled'),
            'reservationStatus' => str_starts_with($key, 'cancelled') ? PurchasedTicket::RESERVATION_STATUS_CANCELLED : PurchasedTicket::RESERVATION_STATUS_ACTIVE,
        ]);
        $save($purchase);
        $ids[$key] = (int)$purchase->id;
    }

    $query = static fn() => PurchasedTicket::find()->id(array_values($ids))->orderBy(['elements.id' => SORT_ASC]);
    $found = static fn($query) => array_map('intval', $query->ids());
    $expected = static fn(string ...$keys) => array_map(static fn($key) => $ids[$key], $keys);

    // The reservation statuses offered by the CP status menu and condition builder must match the rows that show them.
    foreach ([PurchasedTicket::RESERVATION_STATUS_ACTIVE, PurchasedTicket::RESERVATION_STATUS_CANCELLED] as $status) {
        $check(isset(PurchasedTicket::statuses()[$status]), "The “{$status}” status is offered.");
        $rows = $query()->status($status)->all();
        $check($rows !== [], "The “{$status}” status must match purchased tickets.");

        foreach ($rows as $row) {
            $check($row->getStatus() === $status, "Purchased ticket {$row->id} matched “{$status}” but shows “{$row->getStatus()}”.");
        }
    }

    $check($found($query()->status('active')) === $expected('active'), 'The “active” status must match enabled, uncancelled purchased tickets.');
    $check($found($query()->status('cancelled')) === $expected('cancelled', 'cancelledDisabled'), 'The “cancelled” status must match every cancelled purchased ticket.');
    $check($found($query()->status(['active', 'cancelled'])) === $expected('active', 'cancelled', 'cancelledDisabled'), 'Statuses must combine.');
    $check((int)$query()->status('active')->count() === 1, 'Counting by the “active” status must work.');

    // Craft's own statuses keep their documented meaning.
    $check($found($query()) === $expected('active', 'cancelled'), 'The default status still matches enabled purchased tickets.');
    $check($found($query()->status('enabled')) === $expected('active', 'cancelled'), 'The “enabled” status is unchanged.');
    $check($found($query()->status('disabled')) === $expected('activeDisabled', 'cancelledDisabled'), 'The “disabled” status is unchanged.');
    $check($found($query()->status(null)) === array_values($ids), 'No status matches every purchased ticket.');
    $check($found($query()->reservationStatus('cancelled')->status(null)) === $expected('cancelled', 'cancelledDisabled'), 'The reservation status parameter is unchanged.');

    // The condition builder's status rule applies the same statuses.
    $condition = PurchasedTicket::createCondition();
    $rule = $condition->createConditionRule(['type' => StatusConditionRule::class, 'values' => ['cancelled']]);
    $condition->addConditionRule($rule);
    $conditioned = $query();
    $condition->modifyQuery($conditioned);
    $check($found($conditioned) === $expected('cancelled', 'cancelledDisabled'), 'The status condition rule must match cancelled purchased tickets.');
} finally {
    $transaction->rollBack();
}

echo "Purchased ticket status regression checks passed: $checks\n";
