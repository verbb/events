<?php

use craft\commerce\elements\Order;
use craft\commerce\events\MailEvent;
use craft\commerce\models\Email;
use craft\commerce\Plugin as Commerce;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\mail\Message;
use verbb\events\Events;
use verbb\events\controllers\DownloadsController;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\events\PdfEvent;
use verbb\events\services\Pdf;
use yii\base\Event as YiiEvent;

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
$count = 12;
$pageSize = 5;

// Page through a default-ordered query and check every element appears exactly once, in the order of the full query, and
// that each ORDER BY in the SQL ends with a unique column.
$checkPaging = static function(callable $find, string $label, array $expectedIds) use ($check, $pageSize): void {
    $sql = $find()->limit($pageSize)->offset($pageSize)->createCommand()->getRawSql();
    preg_match_all('/ORDER BY (.+?)(?: LIMIT|\)|$)/s', $sql, $orders);
    $check($orders[1] !== [], "$label: the SQL must be ordered.");

    foreach ($orders[1] as $order) {
        $check(str_contains($order, '`elements`.`id`') || str_contains($order, '"elements"."id"'), "$label: the default order must end with a unique column: $order");
    }

    $paged = [];

    for ($offset = 0; $offset < count($expectedIds); $offset += $pageSize) {
        array_push($paged, ...$find()->limit($pageSize)->offset($offset)->ids());
    }

    $all = $find()->ids();
    $check(array_map('intval', $paged) === array_map('intval', $all), "$label: pages must match the full query: " . json_encode([$paged, $all]));
    $sorted = array_map('intval', $all);
    $copy = $sorted;
    sort($copy);
    $check(count(array_unique($sorted)) === count($expectedIds) && $copy === $expectedIds, "$label: every element must appear exactly once.");
};
$transaction = $app->db->beginTransaction();

try {
    // Events with the same post date (Event::beforeSave() truncates the default to the minute).
    $postDate = new DateTime('-1 day');
    $eventIds = [];

    for ($i = 1; $i <= $count; $i++) {
        $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => "Tiebreaker event $i", 'postDate' => $postDate]);
        $save($event);
        $eventIds[] = (int)$event->id;
    }

    sort($eventIds);
    $checkPaging(static fn() => Event::find()->siteId($siteId)->status(null)->id($eventIds)->fixedOrder(false), 'Events', $eventIds);
    $checkPaging(static fn() => Event::find()->siteId($siteId)->status(null)->title('Tiebreaker event *'), 'Events by title', $eventIds);

    // Sessions created in the same second, as recurring generation does.
    $owner = Event::find()->id($eventIds[0])->siteId($siteId)->status(null)->one();
    $sessionIds = [];

    for ($i = 1; $i <= $count; $i++) {
        $session = new Session(['primaryOwner' => $owner, 'owner' => $owner, 'siteId' => $siteId, 'startDate' => new DateTime("+3 months +$i weeks"), 'endDate' => new DateTime("+3 months +$i weeks +2 hours")]);
        $save($session);
        $sessionIds[] = (int)$session->id;
    }

    sort($sessionIds);
    Db::update('{{%events_sessions}}', ['dateCreated' => Db::prepareDateForDb(new DateTime('2026-12-01 10:00:00'))], ['id' => $sessionIds]);
    $checkPaging(static fn() => Session::find()->siteId($siteId)->status(null)->eventId($owner->id), 'Sessions', $sessionIds);

    // Ticket types with the same owner sort order.
    $typeIds = [];

    for ($i = 1; $i <= $count; $i++) {
        $ticketType = new TicketType(['primaryOwner' => $owner, 'owner' => $owner, 'siteId' => $siteId, 'title' => "Tiebreaker type $i", 'price' => 10, 'capacity' => 100]);
        $save($ticketType);
        $typeIds[] = (int)$ticketType->id;
    }

    sort($typeIds);
    Db::update(Table::ELEMENTS_OWNERS, ['sortOrder' => 1], ['elementId' => $typeIds, 'ownerId' => $owner->id]);
    $checkPaging(static fn() => TicketType::find()->siteId($siteId)->status(null)->eventId($owner->id), 'Ticket types', $typeIds);

    // Purchased tickets created in the same second, as one order's allocation does.
    $owner->updateTickets();
    $ticket = Ticket::find()->eventId($owner->id)->siteId($siteId)->status(null)->one();
    $purchasedIds = [];

    for ($i = 1; $i <= $count; $i++) {
        $purchase = new PurchasedTicket(['eventId' => $owner->id, 'sessionId' => $ticket->sessionId, 'ticketTypeId' => $ticket->typeId, 'ticketId' => $ticket->id, 'checkedIn' => false]);
        $save($purchase);
        $purchasedIds[] = (int)$purchase->id;
    }

    sort($purchasedIds);
    Db::update('{{%events_purchased_tickets}}', ['dateCreated' => Db::prepareDateForDb(new DateTime('2026-12-01 10:00:00'))], ['id' => $purchasedIds]);
    $checkPaging(static fn() => PurchasedTicket::find()->siteId($siteId)->status(null)->eventId($owner->id), 'Purchased tickets', $purchasedIds);

    // One order's tickets ("Adult x2" and "Child x1") keep allocation (ID) order in the order PDF, including when allocating
    // them ran into the next second.
    $adult = $ticket;
    $child = Ticket::find()->eventId($owner->id)->sessionId($adult->sessionId)->siteId($siteId)->status(null)->typeId(['not', $adult->typeId])->one();
    $check($child !== null, 'A second ticket type is required for the order.');
    $order = new Order(['number' => StringHelper::randomString(32), 'orderSiteId' => $siteId, 'storeId' => Commerce::getInstance()->getStores()->getCurrentStore()->id, 'email' => 'tiebreaker-' . StringHelper::randomString(10) . '@example.test']);
    $save($order);

    foreach ([[$adult, 2], [$child, 1]] as [$purchasable, $qty]) {
        $line = Commerce::getInstance()->getLineItems()->create($order, ['purchasableId' => $purchasable->id, 'qty' => $qty]);
        $line->refresh();
        $order->addLineItem($line);
    }

    $check($order->markAsComplete(), 'The order must complete.');
    $orderTicketIds = array_map('intval', (new Query())->select('id')->from('{{%events_purchased_tickets}}')->where(['orderId' => $order->id])->orderBy(['id' => SORT_ASC])->column());
    $check(count($orderTicketIds) === 3, 'The order must allocate three tickets: ' . json_encode($orderTicketIds));
    Db::update('{{%events_purchased_tickets}}', ['dateCreated' => Db::prepareDateForDb(new DateTime('2026-12-01 11:00:00'))], ['id' => $orderTicketIds]);
    Db::update('{{%events_purchased_tickets}}', ['dateCreated' => Db::prepareDateForDb(new DateTime('2026-12-01 11:00:01'))], ['id' => $orderTicketIds[2]]);

    // The order email attachment, as Commerce sends it.
    $settings = Events::$plugin->getSettings();
    $originalAttach = $settings->attachPdfToEmails;
    $commerceEmail = new Email(['uid' => StringHelper::UUID()]);
    $settings->attachPdfToEmails = [$commerceEmail->uid => true];
    $pdfTickets = null;
    $capture = static function(PdfEvent $event) use (&$pdfTickets): void {
        $pdfTickets = $event->variables['tickets'];
        $event->pdf = '%PDF-1.4 tiebreaker';
    };
    YiiEvent::on(Pdf::class, Pdf::EVENT_BEFORE_RENDER_PDF, $capture);

    try {
        $mailEvent = new MailEvent(['craftEmail' => new Message(), 'commerceEmail' => $commerceEmail, 'order' => $order]);
        Events::$plugin->getTickets()->onBeforeSendEmail($mailEvent);
        Events::$plugin->getTickets()->onAfterSendEmail($mailEvent);
    } finally {
        $settings->attachPdfToEmails = $originalAttach;
    }

    $ids = static fn(?array $purchased): array => array_map(static fn(PurchasedTicket $purchasedTicket): int => (int)$purchasedTicket->id, $purchased ?? []);
    $check($pdfTickets !== null, 'The order email must render the ticket PDF.');
    $check($ids($pdfTickets) === $orderTicketIds, 'The emailed order PDF must list tickets in allocation order: ' . json_encode([$ids($pdfTickets), $orderTicketIds]));

    // The order download.
    $pdfTickets = null;
    $app->request->setQueryParams(['number' => $order->number, 'format' => 'plain']);
    (new DownloadsController('downloads', Events::$plugin))->runAction('pdf');
    $check($ids($pdfTickets) === $orderTicketIds, 'The downloaded order PDF must list tickets in allocation order: ' . json_encode([$ids($pdfTickets), $orderTicketIds]));
    YiiEvent::off(Pdf::class, Pdf::EVENT_BEFORE_RENDER_PDF, $capture);
} finally {
    $transaction->rollBack();
}

echo "Default order tiebreaker regression checks passed: $checks\n";
