<?php

use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use verbb\events\Events;
use verbb\events\controllers\EventsController;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// An event type's per-site Default Status is loaded, kept on later saves and used for new events.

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
$sites = $app->sites->getAllSites();
$check(count($sites) >= 2, 'Two sites are required.');
[$siteA, $siteB] = $sites;
$admin = User::find()->admin()->status(null)->one();
$check($admin !== null, 'An admin user is required.');
$app->user->setIdentity($admin);
$app->sites->setCurrentSite($siteA);
// Project config changes stay in memory: this script never ends a request, and the database rows roll back.
$app->projectConfig->writeYamlAutomatically = false;

$service = Events::$plugin->getEventTypes();
$stored = static fn(int $typeId) => array_map('intval', (new Query())->from('{{%events_event_types_sites}}')->where(['eventTypeId' => $typeId])->select(['enabledByDefault', 'siteId'])->indexBy('siteId')->column());
$loaded = static function(int $typeId) use ($service): array {
    $settings = [];

    foreach ($service->getEventTypeSites($typeId) as $siteSettings) {
        $settings[$siteSettings->siteId] = $siteSettings->enabledByDefault;
    }

    return $settings;
};
$siteStatus = static fn(int $elementId) => array_map('intval', (new Query())->from(Table::ELEMENTS_SITES)->where(['elementId' => $elementId])->select(['enabled', 'siteId'])->indexBy('siteId')->column());
$newType = static function(string $handle, array $defaults) use ($service, $check): EventType {
    $eventType = new EventType(['name' => "Default status $handle", 'handle' => $handle]);
    $siteSettings = [];

    foreach ($defaults as $siteId => $default) {
        $siteSettings[$siteId] = new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false, 'enabledByDefault' => $default]);
    }

    $eventType->setSiteSettings($siteSettings);
    $check($service->saveEventType($eventType), "Event type $handle can be saved.");

    return $service->getEventTypeByHandle($handle);
};
$elementStatus = static fn(int $elementId) => (int)(new Query())->from(Table::ELEMENTS)->where(['id' => $elementId])->select('enabled')->scalar();
// Runs the control panel's create action for an event type on the first site and returns the new draft.
$cpCreate = static function(EventType $type) use ($app, $siteA, $check): Event {
    // The action runs in-process, so there's no CSRF token to send.
    $app->request->enableCsrfValidation = false;
    $app->request->setBodyParams(['siteId' => $siteA->id]);
    $response = (new EventsController('events', Events::$plugin))->runAction('create', ['eventType' => $type->handle]);
    $check($response !== null && $response->getStatusCode() === 302, "The control panel’s create action creates a $type->handle event.");
    $draft = Event::find()->typeId($type->id)->drafts()->site('*')->unique()->status(null)->one();
    $check($draft !== null, "The created $type->handle event exists as a draft.");

    return $draft;
};
$transaction = $app->db->beginTransaction();

try {
    // Default Status on for the first site and off for the second.
    $type = $newType('defaultStatusMixed' . random_int(1000, 9999), [$siteA->id => true, $siteB->id => false]);
    $check($stored($type->id) === [$siteA->id => 1, $siteB->id => 0], 'The saved Default Status is stored per site.');
    $check($loaded($type->id) === [$siteA->id => true, $siteB->id => false], 'Loaded site settings report the stored Default Status.');
    $check($type->getConfig()['siteSettings'][$siteB->uid]['enabledByDefault'] === false, 'The project config of a loaded event type keeps the stored Default Status.');

    // Saving the event type again without changes keeps the setting.
    $check($service->saveEventType($type), 'The event type can be saved again.');
    $check($stored($type->id) === [$siteA->id => 1, $siteB->id => 0], 'Saving an event type unchanged keeps its Default Status.');

    // A new event saved on the first site is propagated disabled to the second site.
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteA->id, 'title' => 'Default status regression', 'postDate' => new DateTime('-1 day')]);
    $check($app->elements->saveElement($event), 'An event can be saved.');
    $check($siteStatus($event->id) === [$siteA->id => 1, $siteB->id => 0], 'A new event follows each site’s Default Status.');

    // Sessions, ticket types and tickets follow their event's status on each site, not the event type's Default Status.
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteA->id, 'startDate' => new DateTime('+1 day'), 'endDate' => new DateTime('+1 day +1 hour')]);
    $check($app->elements->saveElement($session), 'A session can be saved on the first site.');
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteA->id, 'title' => 'Default status ticket', 'price' => 10, 'capacity' => 10]);
    $check($app->elements->saveElement($ticketType), 'A ticket type can be saved on the first site.');
    $event->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->siteId($siteA->id)->status(null)->one();
    $check($ticket !== null, 'Ticket generation succeeds.');

    foreach (['session' => $session->id, 'ticket type' => $ticketType->id] as $name => $id) {
        $check($siteStatus($id) === [$siteA->id => 1, $siteB->id => 1], "A new $name is enabled on every site: " . json_encode($siteStatus($id)));
    }

    // Tickets aren't localized, so they have one status, which must be enabled.
    $check(!in_array(0, $siteStatus($ticket->id), true), 'A new ticket is enabled: ' . json_encode($siteStatus($ticket->id)));

    $ticketOnB = static fn() => Ticket::find()->id($ticket->id)->siteId($siteB->id)->status(null)->one();
    $eventOnB = Event::find()->id($event->id)->siteId($siteB->id)->status(null)->one();
    $eventOnB->setEnabledForSite(true);
    $check($app->elements->saveElement($eventOnB), 'The event can be enabled on the second site.');
    $check($siteStatus($event->id) === [$siteA->id => 1, $siteB->id => 1], 'The event is enabled on both sites.');

    foreach (['session' => $session->id, 'ticket type' => $ticketType->id] as $name => $id) {
        $check($siteStatus($id)[$siteB->id] === 1, "The $name is enabled on the second site.");
    }

    $check(Session::find()->id($session->id)->siteId($siteB->id)->one() !== null && TicketType::find()->id($ticketType->id)->siteId($siteB->id)->one() !== null, 'The session and ticket type are live on the second site.');
    $check($ticketOnB()->getStatus() === Ticket::STATUS_ENABLED && $ticketOnB()->getIsAvailable(), 'The ticket is available on the second site once the event is enabled there.');

    // Creating an event from the control panel uses the creating site's Default Status as well.
    $draft = $cpCreate($newType('defaultStatusOff' . random_int(1000, 9999), [$siteA->id => false, $siteB->id => false]));
    $check($elementStatus($draft->id) === 1 && $siteStatus($draft->id) === [$siteA->id => 0, $siteB->id => 0], 'An event created in the control panel follows the creating site’s Default Status.');

    // With Default Status on (the default), a new event starts enabled everywhere, as before.
    $draft = $cpCreate($newType('defaultStatusOn' . random_int(1000, 9999), [$siteA->id => true, $siteB->id => true]));
    $check($elementStatus($draft->id) === 1 && $siteStatus($draft->id) === [$siteA->id => 1, $siteB->id => 1], 'An event created in the control panel is enabled everywhere when Default Status is on.');

    // An event type on one site sets the event's own status, as Craft does for single-site sections.
    $draft = $cpCreate($newType('defaultStatusSingle' . random_int(1000, 9999), [$siteA->id => false]));
    $check($elementStatus($draft->id) === 0 && $siteStatus($draft->id) === [$siteA->id => 1], 'A single-site event type’s Default Status sets the new event’s status.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks event type default status checks on PHP " . PHP_VERSION . ".\n";
