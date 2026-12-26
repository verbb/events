<?php

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// "Delete session" on a recurring session's edit page says which sessions can't be deleted before anything is, as Craft's
// own delete does for one-off sessions.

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
$buy = static function(int $sessionId, array $config = []) use ($save): PurchasedTicket {
    $ticket = Ticket::find()->sessionId($sessionId)->status(null)->one();
    $purchasedTicket = new PurchasedTicket($config + ['eventId' => $ticket->eventId, 'sessionId' => $ticket->sessionId, 'ticketId' => $ticket->id, 'ticketTypeId' => $ticket->typeId]);
    $save($purchasedTicket);

    return $purchasedTicket;
};
// The notices a session's edit page gives the modal: one for "This occurrence" and one for the other choices
$notices = static function(int $sessionId) use ($app, $siteId): array {
    $view = $app->getView();
    $view->startJsBuffer();
    Session::find()->id($sessionId)->siteId($siteId)->status(null)->one()->getActionMenuItems();
    $js = (string)$view->clearJsBuffer(false);
    $notices = [];

    foreach (['occurrenceNotice', 'seriesNotice'] as $name) {
        $notices[] = preg_match("/$name: (null|\"(?:[^\"\\\\]|\\\\.)*\")/", $js, $match) ? json_decode($match[1]) : 'missing';
    }

    return $notices;
};
$transaction = $app->db->beginTransaction();

try {
    // Two events, each with a series of four. Purchases in the second one mustn't count for the first.
    $series = [];

    foreach (['modal-notices-1', 'modal-notices-2'] as $groupUid) {
        $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Delete notices']);
        $save($event);
        $ids = [];

        foreach ([1, 2, 3, 4] as $day) {
            $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'groupUid' => $groupUid, 'startDate' => new DateTime("2031-05-$day 10:00"), 'endDate' => new DateTime("2031-05-$day 12:00")]);
            $save($session);
            $ids[] = $session->id;
        }

        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 0]));
        $event->updateTickets();
        $series[] = $ids;
    }

    [$ids, $otherIds] = $series;
    $buy($otherIds[0]);
    $check($notices($ids[0]) === [null, null], 'A series without purchased tickets has no notices: ' . json_encode($notices($ids[0])));

    $single = static fn(int $count): string => ($count === 1 ? '1 purchased ticket is' : "$count purchased tickets are") . ' for this session. A session with purchased tickets can only be deleted with its event.';
    $one = '1 session in this series has purchased tickets, so it won’t be deleted.';
    $buy($ids[2]);
    $check($notices($ids[2]) === [$single(1), $one], 'The occurrence with a purchased ticket says so: ' . json_encode($notices($ids[2])));
    $check($notices($ids[0]) === [null, $one], 'Another occurrence only warns about the series: ' . json_encode($notices($ids[0])));

    // Several in one session count once, and disabled ones count, as they do when deleting
    $buy($ids[2]);
    $buy($ids[3], ['enabled' => false]);
    $two = '2 sessions in this series have purchased tickets, so they won’t be deleted.';
    $check($notices($ids[2]) === [$single(2), $two], 'Each session is counted once: ' . json_encode($notices($ids[2])));

    // Ones in the trash don't
    $app->elements->deleteElement(PurchasedTicket::find()->sessionId($ids[3])->status(null)->one());
    $check($notices($ids[3]) === [null, $one], 'Purchased tickets in the trash don’t count: ' . json_encode($notices($ids[3])));
} finally {
    $transaction->rollBack();
}

echo "Passed $checks delete session notice checks on PHP " . PHP_VERSION . ".\n";
