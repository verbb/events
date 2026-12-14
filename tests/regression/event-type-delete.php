<?php

use craft\elements\User;
use craft\web\Response;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// An event type with purchased tickets can't be deleted in the control panel, as the purchased tickets would lose their
// event, session, ticket and ticket type.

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
$_SERVER['REQUEST_URI'] = '/' . (getenv('VERBB_TEST_CP_TRIGGER') ?: 'admin') . '/actions/events/event-types/delete';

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
$service = Events::$plugin->getEventTypes();
$siteId = $app->getSites()->getPrimarySite()->id;

// An event type with an event, a session, a ticket type and a ticket.
$build = static function(string $handle) use ($service, $siteId, $save): array {
    $type = new EventType(['name' => ucfirst($handle), 'handle' => $handle]);
    $type->setSiteSettings([$siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false, 'enabledByDefault' => true])]);

    if (!$service->saveEventType($type)) {
        throw new RuntimeException(json_encode($type->getErrors()));
    }

    $type = $service->getEventTypeByHandle($handle);
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Event type delete']);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+90 days 10:00'), 'endDate' => new DateTime('+90 days 12:00')]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 0]));
    $event->updateTickets();

    return [$type, $event, Ticket::find()->eventId($event->id)->status(null)->one()];
};
$delete = static function(int $id) use ($app): Response {
    // Every request here shares one response
    $app->response->setStatusCode(200);
    $app->request->setBodyParams([$app->request->csrfParam => $app->request->getCsrfToken(), 'id' => $id]);

    return $app->runAction('events/event-types/delete');
};
$load = static fn(int $id): PurchasedTicket => PurchasedTicket::find()->id($id)->status(null)->one();

// Keep the fixtures' event types out of the project config files. The plugin picks its console controllers when PHP runs
// from the command line, so point it at the web ones.
$app->getProjectConfig()->writeYamlAutomatically = false;
Events::$plugin->controllerNamespace = 'verbb\\events\\controllers';
$transaction = $app->db->beginTransaction();

try {
    $app->getUser()->setIdentity(User::find()->admin()->one());

    [$sold, $event, $ticket] = $build('deleteSold');
    [$unsold, $unsoldEvent] = $build('deleteUnsold');
    $bought = new PurchasedTicket(['eventId' => $ticket->eventId, 'sessionId' => $ticket->sessionId, 'ticketId' => $ticket->id, 'ticketTypeId' => $ticket->typeId]);
    $save($bought);
    $ids = [$bought->eventId, $bought->sessionId, $bought->ticketId, $bought->ticketTypeId];

    foreach ([
        'active' => static fn() => null,
        'disabled' => static function() use ($load, $bought, $save): void {
            $purchased = $load($bought->id);
            $purchased->enabled = false;
            $save($purchased);
        },
        'cancelled' => static fn() => Events::$plugin->getPurchasedTickets()->cancelPurchasedTicket($load($bought->id)),
        'trashed event' => static fn() => $app->getElements()->deleteElement(Event::find()->id($event->id)->status(null)->one()),
    ] as $state => $change) {
        $change();
        $response = $delete($sold->id);
        $message = $response->data['message'] ?? '';
        $check($response->getStatusCode() === 400 && str_contains($message, '“DeleteSold”') && str_contains($message, 'purchased tickets'), "Deleting is refused with a reason ($state): " . json_encode($response->data));
        $purchased = $load($bought->id);
        $check($service->getEventTypeById($sold->id) !== null && [$purchased->eventId, $purchased->sessionId, $purchased->ticketId, $purchased->ticketTypeId] === $ids, "The event type and the purchased ticket's details are kept ($state).");
    }

    // Another event type's purchased tickets don't matter.
    $response = $delete($unsold->id);
    $check($response->getStatusCode() === 200 && $service->getEventTypeById($unsold->id) === null && !Event::find()->id($unsoldEvent->id)->status(null)->exists(), 'An event type without purchased tickets is deleted with its events: ' . json_encode($response->data));

    // Nor do purchased tickets that have been deleted.
    $app->getElements()->deleteElement($load($bought->id));
    $response = $delete($sold->id);
    $check($response->getStatusCode() === 200 && $service->getEventTypeById($sold->id) === null, 'An event type whose purchased tickets were all deleted can be deleted: ' . json_encode($response->data));
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks event type delete checks on PHP " . PHP_VERSION . ".\n";
