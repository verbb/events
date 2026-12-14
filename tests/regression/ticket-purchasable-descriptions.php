<?php

use craft\db\Query;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// Commerce stores each ticket's description in `commerce_purchasables`, and the control panel's order editor lists and
// searches purchasables by it. Ticket titles come from their event, session and ticket type, so the stored description
// must follow changes to those as well as to the event type's Ticket Title Format.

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
// Project config changes stay in memory: this script never ends a request, and the database rows roll back.
$app->projectConfig->writeYamlAutomatically = false;
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);

$stored = static fn(int $ticketId) => (new Query())->from('{{%commerce_purchasables}}')->select('description')->where(['id' => $ticketId])->scalar();
$live = static fn(int $ticketId) => Ticket::find()->id($ticketId)->status(null)->one()->getDescription();
$transaction = $app->db->beginTransaction();

try {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Workshop', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('2030-01-10 10:00'), 'endDate' => new DateTime('2030-01-10 12:00')]);
    $save($session);
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 30, 'capacity' => 10]);
    $save($ticketType);
    $event->updateTickets();
    $ticketId = (int)(Ticket::find()->eventId($event->id)->status(null)->ids()[0] ?? 0);
    $check($ticketId > 0, 'The fixture event generates a ticket.');
    $check($stored($ticketId) === $live($ticketId), 'A new ticket’s stored description matches its title.');

    // Renaming the ticket type.
    $ticketType = TicketType::find()->id($ticketType->id)->status(null)->one();
    $ticketType->title = 'Adult (Early bird)';
    $save($ticketType);
    $check(str_starts_with($stored($ticketId), 'Adult (Early bird)') && $stored($ticketId) === $live($ticketId), 'Renaming the ticket type updates the stored description.');

    // Moving the session, which changes its date-based title.
    $session = Session::find()->id($session->id)->status(null)->one();
    $before = $stored($ticketId);
    $session->startDate = new DateTime('2030-01-12 10:00');
    $session->endDate = new DateTime('2030-01-12 12:00');
    $save($session);
    $check($stored($ticketId) !== $before && $stored($ticketId) === $live($ticketId), 'Moving the session updates the stored description.');

    // Changing the event type's Ticket Title Format, here to one that includes the event title.
    $eventType = Events::$plugin->getEventTypes()->getEventTypeById($type->id);
    $eventType->ticketTitleFormat = '{event.title}: {type.title} - {session.title}';
    $check(Events::$plugin->getEventTypes()->saveEventType($eventType), 'The event type can be saved.');
    $check(str_starts_with($stored($ticketId), 'Workshop: Adult (Early bird)') && $stored($ticketId) === $live($ticketId), 'Changing the Ticket Title Format updates the stored description.');

    // Renaming the event, which the format above now uses.
    $event = Event::find()->id($event->id)->status(null)->one();
    $event->title = 'Pottery workshop';
    $save($event);
    $check(str_starts_with($stored($ticketId), 'Pottery workshop: ') && $stored($ticketId) === $live($ticketId), 'Renaming the event updates the stored description when the format uses it.');

    // A draft change doesn't touch the live ticket until it's applied.
    $before = $stored($ticketId);
    $draft = $app->drafts->createDraft($event, $app->users->getUserById(1)?->id ?? null);
    $draft->title = 'Draft title';
    $save($draft);
    $check($stored($ticketId) === $before, 'Saving an event draft leaves the stored description alone.');

    // A ticket whose session is in the trash keeps its last description.
    $app->elements->deleteElement(Session::find()->id($session->id)->status(null)->one());
    $before = $stored($ticketId);
    $event = Event::find()->id($event->id)->status(null)->one();
    $event->title = 'Renamed again';
    $save($event);
    $check($stored($ticketId) === $before, 'A ticket without a live session keeps its stored description.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks ticket purchasable description checks on PHP " . PHP_VERSION . ".\n";
