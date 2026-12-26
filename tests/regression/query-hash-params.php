<?php

use craft\behaviors\CustomFieldBehavior;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\variables\EventsVariable;

// Every param that takes an element can be passed in a hash, as `craft.events.tickets({ event: event })`, with the same result as
// its method.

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
    $create = static function(string $title, string $start, string $end) use ($save, $siteId, $type): Event {
        $save($event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-1 day')]));
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime($start), 'endDate' => new DateTime($end)]));

        return $event;
    };
    $create('Another event', '2040-01-15 10:00', '2040-01-15 12:00');
    $event = $create('Hash params', '2040-01-15 10:00', '2040-01-15 12:00');
    $save($ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'General', 'price' => 10, 'capacity' => 5]));
    $event->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->one();
    $save(new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $ticket->sessionId, 'ticketTypeId' => $ticket->typeId, 'ticketId' => $ticket->id, 'checkedIn' => false]));
    $variable = new EventsVariable();
    $fieldHandles = CustomFieldBehavior::$fieldHandles;
    $elements = ['event' => $event, 'session' => $ticket->getSession(), 'type' => $ticketType, 'ticketType' => $ticketType, 'ticket' => $ticket];
    $queries = ['sessions' => ['event'], 'ticketTypes' => ['event'], 'tickets' => ['event', 'session', 'type'], 'purchasedTickets' => ['event', 'session', 'ticket', 'ticketType']];

    // Craft lets a query be given a value for any custom field on the site, so a field with the same handle as a param used to
    // take the value instead, with no error
    foreach (['no custom fields' => [], 'custom fields with the same handles' => array_fill_keys(array_keys($elements), true)] as $fields => $handles) {
        CustomFieldBehavior::$fieldHandles = [...$fieldHandles, ...$handles];

        foreach ($queries as $method => $params) {
            foreach ($params as $param) {
                foreach (['an element' => $elements[$param], 'an ID' => $elements[$param]->id, 'an excluded ID' => ['not', $elements[$param]->id], 'a missing ID' => PHP_INT_MAX] as $label => $value) {
                    $expected = $variable->$method()->$param($value)->status(null)->ids();
                    $actual = $variable->$method([$param => $value])->status(null)->ids();
                    sort($expected);
                    sort($actual);
                    $check($actual === $expected, "$method({ $param }) with $label matches its method, with $fields: " . json_encode([$actual, $expected]));
                    $check($label !== 'an element' || count($actual) === 1, "$method({ $param }) with an element finds the one that belongs to it, with $fields.");
                }
            }
        }
    }

    CustomFieldBehavior::$fieldHandles = $fieldHandles;

    $check($variable->tickets(['event' => $event, 'session' => $elements['session'], 'type' => $ticketType, 'limit' => 1])->one()?->id === $ticket->id, 'Several params in one hash work together.');

    foreach (['tickets', 'purchasedTickets'] as $method) {
        $error = null;

        try {
            $variable->$method(['notAParam' => 1]);
        } catch (Throwable $e) {
            $error = $e;
        }

        $check($error instanceof yii\base\UnknownPropertyException, "$method() still refuses a param that doesn’t exist.");
    }
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks query hash param checks on PHP " . PHP_VERSION . ".\n";
