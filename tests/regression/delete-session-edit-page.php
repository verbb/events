<?php

use craft\elements\User;
use craft\web\Response;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\elements\actions\DeleteSessions;

// Deleting a series from one session's edit page has to end on a page that loads and says what was kept. When the open
// session is deleted but another is refused, that's its event, as Craft would otherwise load the deleted session's page.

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
$_SERVER['REQUEST_URI'] = '/' . (getenv('VERBB_TEST_CP_TRIGGER') ?: 'admin') . '/events/sessions/1';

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
$siteId = $app->getSites()->getPrimarySite()->id;
$type = array_values(array_filter(Events::$plugin->getEventTypes()->getAllEventTypes(), static fn($type) => isset($type->getSiteSettings()[$siteId])))[0];
$session = static fn(int $id): ?Session => Session::find()->id($id)->status(null)->one();

// A series of three, with a purchased ticket for the last one if it's sold
$build = static function(bool $sold) use ($type, $siteId, $save, $session): array {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Delete from edit page']);
    $save($event);
    $ids = [];

    foreach ([1, 2, 3] as $day) {
        $occurrence = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'groupUid' => "edit-page-$event->id", 'startDate' => new DateTime("2031-05-$day 10:00"), 'endDate' => new DateTime("2031-05-$day 12:00")]);
        $save($occurrence);
        $ids[] = $occurrence->id;
    }

    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 0]));
    $event->updateTickets();

    if ($sold) {
        $ticket = Ticket::find()->sessionId($ids[2])->status(null)->one();
        $save(new PurchasedTicket(['eventId' => $ticket->eventId, 'sessionId' => $ticket->sessionId, 'ticketId' => $ticket->id, 'ticketTypeId' => $ticket->typeId]));
    }

    return $ids;
};
// Sends the delete dialog's form from a session's edit page. Returns the response, where it redirects to and the messages.
$delete = static function(int $id, string $range, bool $json = false) use ($app): array {
    $app->controller = null;
    $app->getSession()->removeAllFlashes();
    $app->request->setAcceptableContentTypes([$json ? 'application/json' : 'text/html' => []]);
    $app->request->setQueryParams([]);
    $app->request->setBodyParams([
        'sessionId' => $id, 'elementType' => Session::class, 'elementAction' => DeleteSessions::class, 'source' => '*', 'context' => 'index', 'elementIds' => [$id],
        'criteria' => ['id' => $id, 'status' => ''], 'viewState' => ['mode' => 'table', 'static' => 1], 'contentAction' => $range,
        'redirect' => $app->getSecurity()->hashData('events/events/the-event'),
        $app->request->csrfParam => $app->request->getCsrfToken(),
    ]);
    $response = $app->runAction('element-indexes/perform-action');
    $result = [$response, (string)$response?->getHeaders()->get('location'), (string)$app->getSession()->getError(), (string)$app->getSession()->getSuccess(), $response?->getStatusCode()];
    $app->request->setAcceptableContentTypes(['application/json' => []]);
    $app->response->getHeaders()->remove('location');
    $app->response->setStatusCode(200);

    return $result;
};
$transaction = $app->db->beginTransaction();

try {
    $app->getUser()->setIdentity(User::find()->admin()->one());

    // The open session is deleted and the sold one is kept
    foreach (['all' => 0, 'future' => 1] as $range => $open) {
        $ids = $build(true);
        [$response, $location, $error] = $delete($ids[$open], $range);
        $check($session($ids[$open]) === null && $session($ids[2]) !== null, "The open session is deleted and the sold one kept ($range).");
        $check(str_contains($error, '1 purchased ticket'), "The message says which session was kept ($range): $error");
        $check($response instanceof Response && str_contains($location, 'events/events/the-event'), "The event is opened, as the session’s page is gone ($range): " . json_encode($location));
    }

    // The open session is the one that's kept, so its page is loaded again with the message
    foreach (['single', 'all'] as $range) {
        $ids = $build(true);
        [$response, , $error] = $delete($ids[2], $range);
        $check($response === null && $session($ids[2]) !== null && str_contains($error, '1 purchased ticket'), "The kept session’s page is loaded again ($range): $error");
    }

    // Everything was deleted
    $ids = $build(false);
    [, $location, $error, $success] = $delete($ids[0], 'all');
    $check(!array_filter(array_map($session, $ids)) && str_contains($location, 'events/events/the-event') && $success === 'Sessions deleted.' && !$error, "The event is opened once everything’s deleted: $success $error");

    // The Sessions table still gets its response
    $ids = $build(true);
    [$response, $location, , , $status] = $delete($ids[0], 'all', true);
    $check($status === 400 && !$location && str_contains($response->data['message'], '1 purchased ticket'), 'A JSON request still gets the message: ' . json_encode($response->data));
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks delete from edit page checks on PHP " . PHP_VERSION . ".\n";
