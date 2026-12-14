<?php

use craft\fieldlayoutelements\CustomField;
use craft\fields\PlainText;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\GqlSchema;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// A purchased ticket's custom fields come from its ticket type's field layout (the attendee fields filled from line
// item options), so its concrete GraphQL type must offer and resolve them. Event fields stay on the type for existing
// queries.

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
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$app->user->setIdentity(null);
$app->request->setIsCpRequest(false);
// Project config changes stay in memory: this script never ends a request, and the database rows roll back.
$app->projectConfig->writeYamlAutomatically = false;
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$transaction = $app->db->beginTransaction();

try {
    // An event field and a ticket type (attendee) field, each in its own layout on the event type.
    $layouts = [];

    foreach (['fieldLayoutId' => [Event::class, 'regressionVenue', 'eventFieldLayout'], 'ticketTypeFieldLayoutId' => [TicketType::class, 'regressionAttendee', 'ticketFieldLayout']] as $column => [$elementType, $handle, $behavior]) {
        $field = new PlainText(['name' => $handle, 'handle' => $handle . StringHelper::randomString(6)]);
        $check($app->fields->saveField($field), "Save the $handle fixture field.");
        $layout = new FieldLayout(['type' => $elementType]);
        $layout->setTabs([new FieldLayoutTab(['layout' => $layout, 'name' => 'Content', 'elements' => [new CustomField($field)]])]);
        $check($app->fields->saveLayout($layout), "Save the $handle fixture layout.");
        $type->$column = $layout->id;
        $type->getBehavior($behavior)->setFieldLayout($layout);
        $app->db->createCommand()->update('{{%events_event_types}}', [$column => $layout->id], ['id' => $type->id])->execute();
        $layouts[$handle] = $field->handle;
    }

    $venue = $layouts['regressionVenue'];
    $attendee = $layouts['regressionAttendee'];

    $event = new Event(['title' => 'GraphQL fields fixture', 'typeId' => $type->id, 'siteId' => $siteId, 'postDate' => new DateTime('-1 day')]);
    $event->setFieldValue($venue, 'Town Hall');
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+1 day'), 'endDate' => new DateTime('+1 day +1 hour')]);
    $save($session);
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Standard', 'price' => 25, 'capacity' => 20]);
    $save($ticketType);
    $event->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->siteId($siteId)->one();
    $check($ticket !== null, 'Ticket generation succeeds.');

    // As checkout does, the attendee value comes across from the line item options.
    $purchase = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $session->id, 'ticketTypeId' => $ticketType->id, 'ticketId' => $ticket->id]);
    $purchase->setFieldValue($attendee, 'Sam');
    $save($purchase);
    $check(PurchasedTicket::find()->id($purchase->id)->one()->getFieldValue($attendee) === 'Sam', 'The purchased ticket stores the attendee value.');

    $schema = new GqlSchema(['name' => 'Purchased ticket fields', 'uid' => StringHelper::UUID(), 'isPublic' => true, 'scope' => [
        'sites.' . $app->sites->getSiteById($siteId)->uid . ':read',
        'eventsEventTypes.' . $type->uid . ':read',
        'eventsPurchasedTickets.' . $type->uid . ':read',
    ]]);
    $app->gql->flushCaches();
    $app->gql->setActiveSchema($schema);
    $typeName = $type->handle . '_PurchasedTicket';

    $result = $app->gql->executeQuery($schema, "query(\$id:[QueryArgument]) { eventsPurchasedTickets(id:\$id) { id ... on $typeName { $attendee } } }", ['id' => [$purchase->id]], null, true);
    $check(empty($result['errors']), 'The purchased ticket type offers the ticket type field: ' . json_encode(array_map(static fn($error) => $error['message'], $result['errors'] ?? [])));
    $check(($result['data']['eventsPurchasedTickets'][0][$attendee] ?? null) === 'Sam', 'The attendee value resolves: ' . json_encode($result['data'] ?? null));

    // Queries written against the old schema keep validating.
    $result = $app->gql->executeQuery($schema, "query(\$id:[QueryArgument]) { eventsPurchasedTickets(id:\$id) { id ... on $typeName { $venue } } }", ['id' => [$purchase->id]], null, true);
    $check(empty($result['errors']), 'Existing queries for event fields on the purchased ticket type still validate: ' . json_encode(array_map(static fn($error) => $error['message'], $result['errors'] ?? [])));
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks GraphQL purchased ticket field checks on PHP " . PHP_VERSION . ".\n";
