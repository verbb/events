<?php

use craft\elements\User;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\fieldlayoutelements\PurchasedTicketsField;
use verbb\events\fieldlayoutelements\TicketsField;

// Tickets and purchased tickets only exist for the live event. Drafts of a published event, provisional or named,
// show the live event's Tickets, Purchased Tickets and Ticket Status panels read-only, instead of hiding them while
// someone edits. Unpublished drafts have no live event, so they still show none of them. A page that's read-only as a whole
// says when ticket updates are pending or have failed, without a button to apply them.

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
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'The connected database must match the explicitly named disposable database.');

$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0];
$siteId = $app->getSites()->getPrimarySite()->id;
$app->getSites()->setCurrentSite($siteId);
$load = static fn(int $id): Event => Event::find()->id($id)->drafts(null)->provisionalDrafts(null)->siteId($siteId)->status(null)->one();
$view = $app->getView();

// Render a native field the way the edit page does, keeping the JS that sets up its index. The index's criteria
// hold the owner it lists elements for. On a draft, Craft's nested element manager would point those criteria at the
// draft after the first autosave, so drafts must use a plain index.
$render = static function($field, $element) use ($view): array {
    $view->startJsBuffer();
    $html = $field->formHtml($element);
    $js = (string)$view->clearJsBuffer();

    if ($html === null) {
        return ['shown' => false];
    }

    preg_match('/"criteria":\{"(?:eventId|sessionId|ticketTypeId)":(\d+)/', $js, $owner);
    preg_match('/"static":(true|false)/', $js, $static);

    return [
        'shown' => true,
        'ownerId' => (int)($owner[1] ?? 0),
        'static' => ($static[1] ?? null) === 'true',
        'manager' => str_contains($js, 'Craft.NestedElementManager'),
        'keepsOwner' => (bool)preg_match('/criteria\["(?:eventId|sessionId|ticketTypeId)"\] = ' . $element->id . ';/', $js),
    ];
};
$sidebar = static function(Event $event) use ($view): array {
    $view->startJsBuffer();
    $html = $event->getSidebarHtml(false);
    $view->clearJsBuffer();
    preg_match('/data-event-id="(\d+)"/', $html, $owner);

    return [
        'status' => str_contains($html, 'Ticket Status'),
        'ownerId' => (int)($owner[1] ?? 0),
        'pending' => str_contains($html, 'updates should be applied'),
        'button' => str_contains($html, 'Apply ticket updates'),
        'polls' => str_contains($html, 'data-events-ticket-status'),
    ];
};

$transaction = $app->db->beginTransaction();

try {
    $admin = User::find()->admin()->one();
    $app->getUser()->setIdentity($admin);

    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Draft ticket panels', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+60 days 10:00'), 'endDate' => new DateTime('+60 days 12:00')]);
    $save($session);
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Standard', 'price' => 10, 'capacity' => 5]);
    $save($ticketType);
    $load($event->id)->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->one();
    $save(new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $session->id, 'ticketId' => $ticket->id, 'ticketTypeId' => $ticketType->id, 'checkedIn' => false]));

    $canonical = $load($event->id);
    $provisional = $app->getDrafts()->createDraft($canonical, $admin->id, null, null, [], true);
    $provisional->title = 'Draft ticket panels (edited)';
    $save($provisional);
    $named = $app->getDrafts()->createDraft($load($event->id), $admin->id, 'Named draft');
    $unpublished = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Unpublished draft ticket panels']);
    $check($app->getDrafts()->saveElementAsDraft($unpublished, $admin->id, null, null, false), 'The unpublished draft saves.');

    $owners = [
        'the live event' => [$canonical, false],
        'a provisional draft' => [$load($provisional->id), true],
        'a named draft' => [$load($named->id), true],
    ];

    foreach ($owners as $label => [$owner, $static]) {
        foreach (['Tickets' => new TicketsField(), 'Purchased Tickets' => new PurchasedTicketsField()] as $name => $field) {
            $panel = $render($field, $owner);
            $check($panel['shown'], "The $name panel shows on $label.");
            $check($panel['ownerId'] === $event->id, "The $name panel on $label lists the live event’s elements, got owner " . $panel['ownerId'] . '.');
            $check($panel['static'] === $static, "The $name panel on $label is " . ($static ? 'read-only' : 'editable as before') . '.');
            $check($panel['manager'] === !$static, "The $name panel on $label " . ($static ? 'doesn’t follow the draft’s autosaves' : 'uses the nested element manager as before') . '.');

            // Only a browser can run the autosave itself. This checks that the page undoes Craft's change to the owner.
            $check($static || $panel['keepsOwner'], "The $name panel on $label keeps listing its elements after an autosave creates a draft.");
        }

        $status = $sidebar($owner);
        $check($status['status'] && $status['ownerId'] === $event->id, "The Ticket Status panel shows the live event’s status on $label: " . json_encode($status));
        $check(!$status['pending'] && !$status['button'], "The live event’s tickets are in sync on $label.");
        $check($status['polls'] === !$static, "The Ticket Status panel on $label " . ($static ? 'doesn’t poll or reload the page' : 'polls as before') . '.');
    }

    // A session added to the live event makes its ticket updates pending. Only the live event can apply them.
    $save(new Session(['primaryOwner' => $canonical, 'owner' => $canonical, 'siteId' => $siteId, 'startDate' => new DateTime('+61 days 10:00'), 'endDate' => new DateTime('+61 days 12:00')]));
    $status = $sidebar($load($event->id));
    $check($status['pending'] && $status['button'], 'The live event offers to apply its pending ticket updates: ' . json_encode($status));
    $status = $sidebar($load($provisional->id));
    $check($status['pending'] && !$status['button'], 'A draft says the live event’s ticket updates are pending, without a button to apply them: ' . json_encode($status));

    // An unpublished draft has no live event, and no tickets even once it has a session and a ticket type.
    $unpublished = $load($unpublished->id);
    $check(!$sidebar($unpublished)['status'], 'A new unpublished draft shows no Ticket Status panel.');
    $save(new Session(['primaryOwner' => $unpublished, 'owner' => $unpublished, 'siteId' => $siteId, 'startDate' => new DateTime('+60 days 10:00'), 'endDate' => new DateTime('+60 days 12:00')]));
    $save(new TicketType(['primaryOwner' => $unpublished, 'owner' => $unpublished, 'siteId' => $siteId, 'title' => 'Standard', 'price' => 10, 'capacity' => 5]));
    $unpublished = $load($unpublished->id);
    $check(!$render(new TicketsField(), $unpublished)['shown'], 'An unpublished draft shows no Tickets panel.');
    $check(!$render(new PurchasedTicketsField(), $unpublished)['shown'], 'An unpublished draft shows no Purchased Tickets panel.');
    $status = $sidebar($unpublished);
    $check(!$status['status'] && !$status['button'], 'An unpublished draft with a session and a ticket type shows no Ticket Status panel: ' . json_encode($status));

    // Publishing it makes its ticket updates pending, and the panel offers to apply them.
    $app->getDrafts()->applyDraft($unpublished);
    $status = $sidebar($load($unpublished->id));
    $check($status['pending'] && $status['button'], 'The event shows its pending ticket updates once it’s published: ' . json_encode($status));

    // A draft of a session shows the live session's purchased tickets in the same way.
    $sessionDraft = $app->getDrafts()->createDraft(Session::find()->id($session->id)->status(null)->one(), $admin->id, null, null, [], true);
    $panel = $render(new PurchasedTicketsField(), $sessionDraft);
    $check($panel['shown'] && $panel['ownerId'] === $session->id && $panel['static'] && !$panel['manager'], 'A session draft lists the live session’s purchased tickets, read-only: ' . json_encode($panel));

    // Craft makes the whole page read-only for someone who can view the event but not save it, which leaves the panel's
    // buttons without a form to submit.
    $statusPanel = static function(bool $static) use ($view, $load, $event): string {
        $view->startJsBuffer();
        $html = $load($event->id)->getSidebarHtml($static);
        $view->clearJsBuffer();

        return $html;
    };
    $check(str_contains($statusPanel(false), 'Apply ticket updates'), 'The live event still offers to apply its pending ticket updates.');
    $html = $statusPanel(true);
    $check(str_contains($html, 'updates should be applied'), 'A read-only page says ticket updates are pending.');
    $check(!str_contains($html, 'Apply ticket updates'), 'A read-only page has no button to apply ticket updates.');
    $check(str_contains($html, 'data-events-ticket-status'), 'A read-only page still follows a running update.');

    $updates = Events::$plugin->getEventTicketUpdates();
    $updates->markFailed($updates->queueUpdate($load($event->id)), 'Regression failure');
    $check(str_contains($statusPanel(false), 'Retry ticket updates'), 'The live event offers to retry failed ticket updates.');
    $html = $statusPanel(true);
    $check(str_contains($html, 'Regression failure') && !str_contains($html, 'Retry ticket updates'), 'A read-only page says ticket updates failed, without a button to retry them.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks event draft ticket panel checks on PHP " . PHP_VERSION . ".\n";
