<?php

use craft\commerce\Plugin as Commerce;
use craft\db\Query;
use verbb\events\controllers\DownloadsController;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\Events;
use verbb\events\events\PdfEvent;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;
use verbb\events\services\Pdf;
use yii\base\Event as YiiEvent;

// A ticket PDF link carries the site it was made on. The PDF uses that site's events, whichever site the link's URL
// resolves to, unless an event isn't on that site.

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
$_SERVER['REQUEST_URI'] = '/actions/events/downloads/pdf';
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

$siteA = $app->sites->getPrimarySite();
$siteB = null;

foreach ($app->sites->getAllSites() as $site) {
    if (!$site->primary && $site->language !== $siteA->language) {
        $siteB = $site;
        break;
    }
}

if (!$siteB) {
    echo json_encode(['skipped' => 'A second site in another language is required.']), "\n";
    return;
}

$orderId = (new Query())->select(['id'])->from('{{%commerce_orders}}')->where(['isCompleted' => true])->scalar();
$check((bool)$orderId, 'A completed order is required.');
$order = Commerce::getInstance()->getOrders()->getOrderById((int)$orderId);
$app->projectConfig->writeYamlAutomatically = false;

$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
// Creates an event with a ticket on the given sites, purchased in the order.
$purchase = static function(string $name, array $sites) use ($save, $check, $order): PurchasedTicket {
    $service = Events::$plugin->getEventTypes();
    $handle = 'pdfSites' . $name . random_int(1000, 9999);
    $eventType = new EventType(['name' => $handle, 'handle' => $handle, 'purchasedTicketTitleFormat' => '{event.title}']);
    $eventType->setSiteSettings(array_combine(array_column($sites, 'id'), array_map(static fn($site) => new EventTypeSite(['siteId' => $site->id, 'hasUrls' => false]), $sites)));
    $check($service->saveEventType($eventType), "The $name event type can be saved.");
    $siteId = $sites[0]->id;
    $event = new Event(['title' => "$name on {$sites[0]->handle}", 'typeId' => $service->getEventTypeByHandle($handle)->id, 'siteId' => $siteId, 'postDate' => new DateTime('-1 day')]);
    $save($event);

    if (isset($sites[1])) {
        $other = Event::find()->id($event->id)->siteId($sites[1]->id)->status(null)->one();
        $other->title = "$name on {$sites[1]->handle}";
        $save($other);
    }

    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('2027-01-01 09:00'), 'endDate' => new DateTime('2027-01-01 17:00')]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 25, 'capacity' => 20]));
    Event::find()->id($event->id)->siteId($siteId)->status(null)->one()->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->status(null)->one();
    $check($ticket !== null, "The $name event has a ticket.");
    $purchasedTicket = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $ticket->sessionId, 'ticketTypeId' => $ticket->typeId, 'ticketId' => $ticket->id, 'orderId' => $order->id, 'checkedIn' => false]);
    $save($purchasedTicket);

    return $purchasedTicket;
};

// Read what a PDF template would, and skip the render itself.
$rendered = null;
YiiEvent::on(Pdf::class, Pdf::EVENT_BEFORE_RENDER_PDF, static function(PdfEvent $event) use ($app, &$rendered): void {
    $rendered = ['site' => $app->sites->getCurrentSite()->handle, 'language' => $app->language, 'tickets' => []];

    foreach ($event->variables['tickets'] as $ticket) {
        $rendered['tickets'][$ticket->id] = [$ticket->getEvent()?->title, $ticket->getSession()?->startDate?->format('Y-m-d'), $ticket->getTicketType()?->title, $ticket->getTicket()?->getEvent()?->title];
    }

    $event->pdf = 'pdf';
});
// The request's URL resolves to `$urlSite`, whatever `site` the link carries.
$download = static function($urlSite, array $params) use ($app, $order, &$rendered): array {
    $rendered = null;
    $app->sites->setCurrentSite($urlSite);
    $app->request->setQueryParams($params + ['number' => $order->number, 'format' => 'plain']);
    (new DownloadsController('downloads', Events::$plugin))->runAction('pdf');

    return $rendered;
};
$transaction = $app->db->beginTransaction();

try {
    $both = $purchase('Both', [$siteA, $siteB]);
    $onlyA = $purchase('OnlyA', [$siteA]);
    $onlyB = $purchase('OnlyB', [$siteB]);
    $row = static fn(string $title): array => [$title, '2027-01-01', 'Adult', $title];

    $pdf = $download($siteA, ['site' => $siteB->handle, 'ticketId' => $both->id]);
    $check($pdf['language'] === $siteB->language, 'The PDF uses the link’s language.');
    $check($pdf['tickets'][$both->id] === $row("Both on $siteB->handle"), 'The PDF uses the link’s site for the event: ' . json_encode($pdf));
    $check($pdf['site'] === $siteB->handle, 'The template renders on the link’s site.');

    $pdf = $download($siteA, ['site' => $siteB->handle, 'ticketId' => $onlyB->id]);
    $check($pdf['tickets'][$onlyB->id] === $row("OnlyB on $siteB->handle"), 'An event that’s only on the link’s site has its details: ' . json_encode($pdf));

    // Links from the primary site, or without a site.
    $pdf = $download($siteA, ['site' => $siteA->handle, 'ticketId' => $both->id]);
    $check($pdf['tickets'][$both->id] === $row("Both on $siteA->handle") && $pdf['language'] === $siteA->language, 'A primary-site link uses the primary site: ' . json_encode($pdf));
    $pdf = $download($siteB, ['ticketId' => $both->id]);
    $check($pdf['tickets'][$both->id] === $row("Both on $siteB->handle") && $pdf['language'] === $siteA->language, 'A link without a site keeps the site of its URL: ' . json_encode($pdf));

    // An order viewed on the other site, such as on its account page, can have events that aren't on that site.
    $pdf = $download($siteA, ['site' => $siteB->handle, 'ticketId' => $onlyA->id]);
    $check($pdf['tickets'][$onlyA->id] === $row("OnlyA on $siteA->handle") && $pdf['language'] === $siteB->language, 'An event that isn’t on the link’s site keeps its details: ' . json_encode($pdf));
    $pdf = $download($siteA, ['site' => $siteB->handle]);
    $check($pdf['tickets'][$onlyA->id] === $row("OnlyA on $siteA->handle"), 'An order with an event that isn’t on the link’s site keeps that event’s details: ' . json_encode($pdf));
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks ticket PDF site checks on PHP " . PHP_VERSION . ".\n";
