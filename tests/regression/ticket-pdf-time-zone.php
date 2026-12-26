<?php

use craft\commerce\events\MailEvent;
use craft\commerce\models\Email;
use craft\commerce\Plugin as Commerce;
use craft\db\Query;
use craft\events\RegisterTemplateRootsEvent;
use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use craft\mail\Message;
use craft\web\View;
use Twig\Extension\CoreExtension;
use verbb\events\controllers\DownloadsController;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\Events;
use yii\base\Event as YiiEvent;

// Ticket PDFs show dates in the system time zone, whoever's request makes them. Craft switches control panel requests to
// the user's preferred time zone, which includes the queue when a control panel tab runs it. It's simulated here by
// switching the app and formatter time zones, as Craft does when it starts a control panel request.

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
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)$app->sites->getPrimarySite()->id;
$app->sites->setCurrentSite($siteId);
$orderId = (new Query())->select(['id'])->from('{{%commerce_orders}}')->where(['isCompleted' => true])->scalar();
$check((bool)$orderId, 'A completed order is required.');
$order = Commerce::getInstance()->getOrders()->getOrderById((int)$orderId);
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};

$systemTimeZone = $app->getTimeZone();
$userTimeZone = $systemTimeZone === 'Pacific/Auckland' ? 'Europe/London' : 'Pacific/Auckland';
$view = $app->getView();
$view->setTemplateMode(View::TEMPLATE_MODE_SITE);
$siteTwigTimeZone = static fn(): string => $view->getTwig()->getExtension(CoreExtension::class)->getTimezone()->getName();
// What Craft does for a control panel request by a user with a Time Zone preference. The site templates' environment is
// already there when the email's own text has been rendered.
$useTimeZone = static function(string $timeZone) use ($app, $view): void {
    $app->setTimeZone($timeZone);
    $app->getFormatter()->timeZone = $timeZone;
    $view->getTwig()->getExtension(CoreExtension::class)->setTimezone($timeZone);
};
$zones = static fn(): array => [$app->getTimeZone(), $app->getFormatter()->timeZone, $siteTwigTimeZone()];

$root = $app->getPath()->getTempPath() . '/events-pdf-time-zone-' . StringHelper::randomString(8);
FileHelper::createDirectory($root);
file_put_contents($root . '/ticket.twig', "{% set date = tickets[0].session.startDate %}{{ date|date('Y-m-d H:i') }} / {{ date|date('Y-m-d H:i', locale: 'en-AU') }} / {{ date(date).format('Y-m-d H:i') }}");
file_put_contents($root . '/error.twig', '{{ [1]|merge(1) }}');
YiiEvent::on(View::class, View::EVENT_REGISTER_SITE_TEMPLATE_ROOTS, static function(RegisterTemplateRootsEvent $event) use ($root): void {
    $event->roots['pdf-time-zone'] = $root;
});

$settings = Events::$plugin->getSettings();
// Return the rendered HTML, which only a web request can ask for
$app->request->setIsConsoleRequest(false);
$app->request->setQueryParams(['format' => 'plain']);
$transaction = $app->db->beginTransaction();

try {
    $event = new Event(['title' => 'PDF time zone', 'typeId' => $type->id, 'siteId' => $siteId, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('2027-03-10 19:00', new DateTimeZone($systemTimeZone)), 'endDate' => new DateTime('2027-03-10 21:00', new DateTimeZone($systemTimeZone))]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 25]));
    $event->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->one();
    $purchase = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $ticket->sessionId, 'ticketTypeId' => $ticket->typeId, 'ticketId' => $ticket->id, 'orderId' => $order->id, 'checkedIn' => false]);
    $save($purchase);
    $load = static fn(): array => PurchasedTicket::find()->id($purchase->id)->all();
    $expected = '2027-03-10 19:00 / 2027-03-10 19:00 / 2027-03-10 19:00';
    $pdf = Events::$plugin->getPdf();

    $check($pdf->renderPdf($load(), $order, null, '', 'pdf-time-zone/ticket') === $expected, 'A front-end request shows the session in the system time zone.');

    $useTimeZone($userTimeZone);
    $before = $zones();
    $check($before === [$userTimeZone, $userTimeZone, $userTimeZone], 'The fixture request uses the user’s time zone.');
    $html = $pdf->renderPdf($load(), $order, null, '', 'pdf-time-zone/ticket');
    $check($html === $expected, "A request in a user’s time zone still shows the system time zone: $html");
    $check($zones() === $before, 'The request’s time zone is restored after rendering: ' . json_encode($zones()));

    $pdf->renderPdf($load(), $order, null, '', 'pdf-time-zone/error');
    $check($zones() === $before, 'It’s also restored after a template error: ' . json_encode($zones()));

    // The two ways a PDF is made for a user: the Download link and an order email.
    $settings->ticketPdfPath = 'pdf-time-zone/ticket';
    $app->request->setQueryParams(['format' => 'plain', 'number' => $order->number, 'ticketId' => $purchase->id]);
    $html = (new DownloadsController('downloads', Events::$plugin))->runAction('pdf');
    $check($html === $expected, "The Download link shows the system time zone: $html");

    // The email has every ticket on the order, so leave only this one.
    $app->db->createCommand()->update('{{%events_purchased_tickets}}', ['orderId' => null], ['and', ['orderId' => $order->id], ['not', ['id' => $purchase->id]]])->execute();
    $settings->attachPdfToEmails = ['pdf-time-zone' => true];
    $message = new Message();
    Events::$plugin->getTickets()->onBeforeSendEmail(new MailEvent(['craftEmail' => $message, 'commerceEmail' => new Email(['name' => 'Regression email', 'uid' => 'pdf-time-zone']), 'order' => $order]));
    $attachments = (fn() => $this->getSymfonyEmail()->getAttachments())->call($message);
    $check(count($attachments) === 1 && $attachments[0]->getBody() === $expected, 'An order email’s PDF shows the system time zone: ' . ($attachments ? $attachments[0]->getBody() : 'no attachment'));
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }

    FileHelper::removeDirectory($root);
}

echo "Passed $checks ticket PDF time zone checks on PHP " . PHP_VERSION . ".\n";
