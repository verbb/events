<?php

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// A ticket’s title comes from its event type’s Ticket Title Format and isn’t stored with the element. Sorting by Title has to
// give the order of the titles people see, and keep up when they change.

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
$_SERVER['HTTP_ACCEPT'] = 'application/json';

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
$transaction = $app->db->beginTransaction();

try {
    $type->ticketTitleFormat = '{type.title}';
    $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The title format can be saved: ' . json_encode($type->getErrors()));
    $save($event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Ticket titles', 'postDate' => new DateTime('-1 day')]));
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('2040-01-15 10:00'), 'endDate' => new DateTime('2040-01-15 12:00')]));

    foreach (['Zebra', 'Apple', 'Mango'] as $title) {
        $save($ticketTypes[$title] = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => $title, 'price' => 10, 'capacity' => 5]));
    }

    $event->updateTickets();
    $titles = static fn($query): array => array_map(static fn(Ticket $ticket) => $ticket->title, $query->all());
    $query = static fn($orderBy = null) => Ticket::find()->eventId($event->id)->siteId($siteId)->status(null)->orderBy($orderBy);
    $check($titles(Ticket::find()->eventId($event->id)->siteId($siteId)) === ['Zebra', 'Apple', 'Mango'], 'Tickets are in the order of their ticket types by default.');

    foreach (['title', 'title asc', ['title' => SORT_ASC], 'elements_sites.title asc'] as $orderBy) {
        $check($titles($query($orderBy)) === ['Apple', 'Mango', 'Zebra'], json_encode($orderBy) . ' is in title order: ' . json_encode($titles($query($orderBy))));
    }

    $check($titles($query('title desc')) === ['Zebra', 'Mango', 'Apple'] && $titles($query('title asc')->inReverse()) === ['Zebra', 'Mango', 'Apple'], 'Titles sort in reverse.');
    $check($titles($query('title asc')->limit(1)) === ['Apple'] && $titles($query('title asc')->limit(2)->offset(1)) === ['Mango', 'Zebra'] && $query('title asc')->one()->title === 'Apple', 'Limits and offsets apply to the title order.');
    $check(count($query('title asc')->ids()) === 3 && (int)$query('title asc')->count() === 3, 'IDs and counts work with the title order.');
    $check($titles($query('events_tickets.sessionId asc, title desc')) === ['Zebra', 'Mango', 'Apple'], 'Title can be a second column.');
    $check(count($query('title asc')->distinct()->all()) === 3, 'A distinct query still works with a title order.');
    $options = Ticket::sortOptions();
    $check(isset($options['title']) || in_array('title', array_column($options, 'attribute'), true), 'Ticket indexes offer Title as a sort.');

    // The order follows a renamed ticket type once its ticket is updated
    $ticketTypes['Zebra']->title = 'Aardvark';
    $save($ticketTypes['Zebra']);
    $event = Event::find()->id($event->id)->siteId($siteId)->status(null)->one();
    $event->updateTickets();
    $check($titles($query('title asc')) === ['Aardvark', 'Apple', 'Mango'], 'A renamed ticket type’s ticket moves in the order: ' . json_encode($titles($query('title asc'))));
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks ticket title sort checks on PHP " . PHP_VERSION . ".\n";
