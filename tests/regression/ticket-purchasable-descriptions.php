<?php

use craft\db\Query;
use craft\db\Table;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\jobs\UpdateTicketDescriptions;
use yii\log\Logger;

// Commerce stores each ticket's description in `commerce_purchasables`, and the control panel's order editor lists and
// searches purchasables by it. Ticket titles come from their event, session and ticket type, so the stored description
// must follow changes to those as well as to the event type's Ticket Title Format. A changed format affects every ticket
// of the event type, so those are updated in the queue.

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

// Runs the queued description updates in order, including any they queue themselves, and returns how many there were
$lastJobId = static fn(): int => (int)(new Query())->from(Table::QUEUE)->max('[[id]]');
$runUpdates = static function(int $after) use ($app): int {
    $count = 0;

    while ($row = (new Query())->select(['id', 'job'])->from(Table::QUEUE)->where(['>', 'id', $after])->orderBy(['id' => SORT_ASC])->one()) {
        $after = (int)$row['id'];
        $job = $app->queue->serializer->unserialize(is_resource($row['job']) ? stream_get_contents($row['job']) : $row['job']);

        if ($job instanceof UpdateTicketDescriptions) {
            $job->execute($app->queue);
            $count++;
        }
    }

    return $count;
};

// Saves the event type with another Ticket Title Format, and returns the statements that took
$saveFormat = static function(string $format) use ($app, $check, $type): array {
    $eventType = clone Events::$plugin->getEventTypes()->getEventTypeById($type->id);
    $eventType->ticketTitleFormat = $format;
    $logger = Yii::getLogger();
    $logger->flushInterval = PHP_INT_MAX;
    $logger->messages = [];
    $app->db->enableProfiling = $app->db->enableLogging = true;
    $check(Events::$plugin->getEventTypes()->saveEventType($eventType), 'The event type can be saved.');
    $app->db->enableProfiling = $app->db->enableLogging = false;
    $statements = array_filter($logger->messages, static fn($message) => $message[1] === Logger::LEVEL_PROFILE_BEGIN && str_starts_with($message[2], 'yii\db\Command::'));
    $logger->messages = [];

    return array_column($statements, 0);
};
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
    $lastJob = $lastJobId();
    $oneTicket = count($saveFormat('{event.title}: {type.title} - {session.title}'));
    $runUpdates($lastJob);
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

    // Saving the event type takes the same work however many tickets it has.
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Series', 'postDate' => new DateTime('-1 day')]);
    $save($event);

    for ($i = 1; $i <= 4; $i++) {
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime("2030-02-0$i 10:00"), 'endDate' => new DateTime("2030-02-0$i 12:00")]));
    }

    foreach (['Adult', 'Child'] as $title) {
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => $title, 'price' => 30, 'capacity' => 10]));
    }

    $event->updateTickets();
    $ticketIds = Ticket::find()->eventId($event->id)->status(null)->ids();
    $check(count($ticketIds) === 8, 'The second fixture event generates its tickets.');
    $before = array_map($stored, $ticketIds);
    $lastJob = $lastJobId();
    $statements = $saveFormat('{type.title} / {event.title} / {session.title}');
    $updates = count(preg_grep('/^UPDATE .*commerce_purchasables/', $statements));
    $check($updates === 0 && count($statements) <= $oneTicket, "Saving a new Ticket Title Format doesn’t update tickets one by one: $updates ticket updates, and " . count($statements) . " statements against $oneTicket for one ticket.");
    $check(array_map($stored, $ticketIds) === $before, 'The stored descriptions wait for the queue.');
    $check($runUpdates($lastJob) === 1, 'One job updates them.');
    $check(array_map($stored, $ticketIds) === array_map($live, $ticketIds) && str_contains($stored($ticketIds[0]), ' / Series / '), 'The queued job updates every stored description.');

    // Large event types carry on in another job. Tickets with no site row aren't loaded, but still take up a place.
    $elements = [];
    $tickets = [];

    for ($i = 0; $i < 500; $i++) {
        $elements[] = [Ticket::class, StringHelper::UUID()];
    }

    $lastElementId = (int)(new Query())->from(Table::ELEMENTS)->max('[[id]]');
    Db::batchInsert(Table::ELEMENTS, ['type', 'uid'], $elements);

    foreach ((new Query())->select(['id'])->from(Table::ELEMENTS)->where(['>', 'id', $lastElementId])->column() as $id) {
        $tickets[] = [$id, $event->id];
    }

    Db::batchInsert('{{%events_tickets}}', ['id', 'eventId'], $tickets);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('2030-02-05 10:00'), 'endDate' => new DateTime('2030-02-05 12:00')]));
    $event->updateTickets();
    $lastTicketId = (int)Ticket::find()->eventId($event->id)->status(null)->orderBy(['elements.id' => SORT_DESC])->ids()[0];
    $check($lastTicketId > $lastElementId + 500, 'The last ticket comes after more than one job’s worth.');
    $lastJob = $lastJobId();
    $saveFormat('{type.title} ({event.title}, {session.title})');
    $check($runUpdates($lastJob) === 2, 'More tickets than one job checks are carried on in another.');
    $check(str_contains($stored($lastTicketId), ' (Series, ') && $stored($lastTicketId) === $live($lastTicketId), 'The last ticket is updated as well.');

    // A queue runner can have loaded the event types before another request changed the format.
    Events::$plugin->getEventTypes()->getAllEventTypes();
    Db::update('{{%events_event_types}}', ['ticketTitleFormat' => 'Changed elsewhere: {type.title}'], ['id' => $type->id]);
    (new UpdateTicketDescriptions(['eventTypeId' => $type->id]))->execute($app->queue);
    $check(str_starts_with($stored($ticketIds[0]), 'Changed elsewhere: '), 'The job uses the current format.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks ticket purchasable description checks on PHP " . PHP_VERSION . ".\n";
