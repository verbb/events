<?php

use craft\db\Query;
use craft\db\Table;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;

// A Session Title Format that renders past the 255-character title column must not make the session (or event) save
// fail. The rendered title is cut to fit.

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
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$transaction = $app->db->beginTransaction();

try {
    // The type instance is the one the service caches, so the format applies to sessions saved below.
    $check(Events::$plugin->getEventTypes()->getEventTypeById($type->id) === $type, 'The event type instance is shared.');
    $type->sessionTitleFormat = '{event.title} – {dateSummary}';
    $longTitle = str_repeat('Long workshop title ', 12);
    $event = new Event(['title' => trim($longTitle), 'typeId' => $type->id, 'siteId' => $siteId, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+1 day'), 'endDate' => new DateTime('+1 day +1 hour')]);

    try {
        $saved = $app->elements->saveElement($session);
        $error = null;
    } catch (Throwable $e) {
        $saved = false;
        $error = get_class($e) . ': ' . substr($e->getMessage(), 0, 160);
    }

    $check($saved, 'A session whose rendered title is over 255 characters saves: ' . ($error ?? json_encode($session->getErrors())));
    $title = (new Query())->select(['title'])->from(Table::ELEMENTS_SITES)->where(['elementId' => $session->id, 'siteId' => $siteId])->scalar();
    $check(mb_strlen($title) === 255, 'The stored title is cut to 255 characters: ' . mb_strlen((string)$title));
    $check(str_starts_with($title, trim($longTitle)), 'The stored title starts with the rendered format.');
    $check($session->title === $title, 'The saved session holds the stored title.');

    // Tickets are titled from the session title, and must still generate.
    $type->ticketTitleFormat = '{type.title} - {session.title}';
    $ticketType = new verbb\events\elements\TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Standard', 'price' => 10, 'capacity' => 10]);
    $save($ticketType);
    $event->updateTickets();
    $ticket = verbb\events\elements\Ticket::find()->eventId($event->id)->siteId($siteId)->status(null)->one();
    $check($ticket !== null, 'A ticket is generated for the session.');
    $check(mb_strlen($ticket->title) === 255, 'The ticket title is cut to 255 characters.');

    // Purchased tickets are titled from the event and ticket titles, and must still save, as at checkout.
    $type->purchasedTicketTitleFormat = '{event.title} - {ticket.title}';
    $purchase = new verbb\events\elements\PurchasedTicket(['eventId' => $event->id, 'sessionId' => $session->id, 'ticketTypeId' => $ticketType->id, 'ticketId' => $ticket->id]);
    $check($app->elements->saveElement($purchase), 'A purchased ticket saves: ' . json_encode($purchase->getErrors()));
    $check(mb_strlen($purchase->title) === 255, 'The purchased ticket title is cut to 255 characters.');

    // Saving the event again re-saves its session.
    $event = Event::find()->id($event->id)->siteId($siteId)->status(null)->one();
    $event->title = trim($longTitle) . ' updated';

    try {
        $saved = $app->elements->saveElement($event);
        $error = null;
    } catch (Throwable $e) {
        $saved = false;
        $error = get_class($e) . ': ' . substr($e->getMessage(), 0, 160);
    }

    $check($saved, 'The event saves: ' . ($error ?? json_encode($event->getErrors())));

    // A short format is stored unchanged.
    $type->sessionTitleFormat = 'Short {dateSummary}';
    $short = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+2 days'), 'endDate' => new DateTime('+2 days +1 hour')]);
    $save($short);
    $check(str_starts_with($short->title, 'Short ') && mb_strlen($short->title) < 255, 'Short titles are stored as rendered.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks long session title checks on PHP " . PHP_VERSION . ".\n";
