<?php

use verbb\events\Events;
use verbb\events\elements\Event;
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
$app->projectConfig->writeYamlAutomatically = false;
$unlimited = Craft::t('events', 'Unlimited');

$transaction = $app->db->beginTransaction();

try {
    // The Tickets table on an event's edit page renders these columns through `getAttributeHtml()`.
    $tickets = static function(array $eventAttributes, ?int $sessionCapacity) use ($type, $siteId, $save): array {
        $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Ticket attribute regression', 'postDate' => new DateTime('-1 day')] + $eventAttributes);
        $save($event);
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+1 month'), 'endDate' => new DateTime('+1 month +2 hours'), 'capacity' => $sessionCapacity]));
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Open', 'price' => 10, 'capacity' => null]));
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Limited', 'price' => 10, 'capacity' => 5]));
        $event = Event::find()->id($event->id)->status(null)->one();
        $event->updateTickets();
        $byType = [];

        foreach (Ticket::find()->eventId($event->id)->status(null)->all() as $ticket) {
            $byType[$ticket->getType()->title] = $ticket;
        }

        return $byType;
    };

    // No capacity anywhere for the Open ticket type.
    $byType = $tickets([], null);
    $check($byType['Open']->getCapacity() === PHP_INT_MAX, 'An unlimited ticket still reports PHP_INT_MAX through getCapacity(), as other code relies on it.');
    $check($byType['Open']->getAttributeHtml('capacity') === $unlimited, 'An unlimited ticket shows “Unlimited” for Capacity (got ' . $byType['Open']->getAttributeHtml('capacity') . ').');
    $check($byType['Open']->getAttributeHtml('available') === "\u{2014}", 'An unlimited ticket shows a dash for Available (got ' . $byType['Open']->getAttributeHtml('available') . ').');
    $check($byType['Limited']->getAttributeHtml('capacity') === '5', 'A limited ticket shows its capacity.');
    $check($byType['Limited']->getAttributeHtml('available') === '5', 'A limited ticket shows its available seats.');

    // A session capacity limits the Open ticket type, so it isn't unlimited.
    $byType = $tickets([], 8);
    $check($byType['Open']->getAttributeHtml('capacity') === '8' && $byType['Open']->getAttributeHtml('available') === '8', 'A session capacity limits an open ticket type.');

    // An event capacity limits it too.
    $byType = $tickets(['capacity' => 12], null);
    $check($byType['Open']->getAttributeHtml('capacity') === '12' && $byType['Open']->getAttributeHtml('available') === '12', 'An event capacity limits an open ticket type.');

    // A disabled ticket still shows no seats available.
    $ticket = $byType['Open'];
    $ticket->enabled = false;
    $check((string)$ticket->getAttributeHtml('available') === '0', 'A disabled ticket shows 0 available.');
} finally {
    $transaction->rollBack();
}

echo "Ticket attribute checks passed: $checks\n";
