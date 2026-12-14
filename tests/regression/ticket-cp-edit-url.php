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
$transaction = $app->db->beginTransaction();

try {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Ticket CP edit URL', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+3 months'), 'endDate' => new DateTime('+3 months +2 hours')]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'General', 'price' => 10, 'capacity' => 5]));
    $event->updateTickets();

    $ticket = Ticket::find()->eventId($event->id)->siteId($siteId)->one();
    $check($ticket !== null, 'The fixture must generate a ticket.');
    $eventUrl = Event::find()->id($event->id)->siteId($siteId)->one()->getCpEditUrl();
    $check(is_string($eventUrl) && $eventUrl !== '', 'The event must have a CP edit URL.');

    // The documented ticket method returns the owning event's edit URL, as in Events 2.
    $check($ticket->getCpEditUrl() === $eventUrl, 'getCpEditUrl() on a ticket must return its event\'s edit URL: ' . var_export($ticket->getCpEditUrl(), true));
    $check($ticket->cpEditUrl === $eventUrl, 'The cpEditUrl property must match.');
    $check($app->view->renderString('{{ ticket.cpEditUrl ?? "null" }}', ['ticket' => $ticket]) === $eventUrl, 'Twig ticket.cpEditUrl must output the event URL.');
    $check(($ticket->getSnapshot()['cpEditUrl'] ?? null) === $eventUrl, 'The ticket snapshot must carry the same URL.');

    // A ticket without a loadable event still has no URL.
    $check((new Ticket())->getCpEditUrl() === null, 'An unsaved ticket has no URL.');
    $orphan = new Ticket(['id' => $ticket->id, 'eventId' => PHP_INT_MAX, 'sessionId' => $ticket->sessionId, 'typeId' => $ticket->typeId]);
    $check($orphan->getCpEditUrl() === null, 'A ticket whose event can\'t be loaded must return null.');
} finally {
    $transaction->rollBack();
}

echo "Ticket CP edit URL regression checks passed: $checks\n";
