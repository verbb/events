<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\events\MailEvent;
use craft\commerce\models\Email;
use craft\db\Query;
use craft\mail\Message;
use verbb\events\Events;
use verbb\events\controllers\DownloadsController;
use verbb\events\elements\PurchasedTicket;
use verbb\events\events\PdfEvent;
use verbb\events\services\Pdf;
use yii\base\Event as YiiEvent;
use yii\web\NotFoundHttpException;

// Ticket PDFs, both downloaded and attached to Commerce emails, contain only active purchased tickets. Cancelled
// tickets can't be checked in, so they aren't issued.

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

// A completed order whose line item holds at least two active purchased tickets.
$row = (new Query())
    ->select(['pt.orderId', 'pt.lineItemId'])
    ->from(['pt' => '{{%events_purchased_tickets}}'])
    ->innerJoin(['o' => '{{%commerce_orders}}'], '[[o.id]] = [[pt.orderId]]')
    ->innerJoin(['el' => '{{%elements}}'], '[[el.id]] = [[pt.id]]')
    ->where(['o.isCompleted' => true, 'pt.reservationStatus' => PurchasedTicket::RESERVATION_STATUS_ACTIVE, 'el.dateDeleted' => null, 'el.enabled' => true])
    ->andWhere(['not', ['pt.lineItemId' => null]])
    ->groupBy(['pt.orderId', 'pt.lineItemId'])
    ->having('COUNT(*) >= 2')
    ->one();
$check($row !== null, 'A completed order with a line item of two or more active purchased tickets is required.');
$order = Commerce::getInstance()->getOrders()->getOrderById((int)$row['orderId']);
$purchases = PurchasedTicket::find()->orderId($order->id)->lineItemId((int)$row['lineItemId'])->reservationStatus(PurchasedTicket::RESERVATION_STATUS_ACTIVE)->orderBy(['elements.id' => SORT_ASC])->all();
$active = array_map(static fn(PurchasedTicket $purchase) => $purchase->id, $purchases);
$cancelled = array_pop($active);

// Capture the tickets each PDF is built from, and skip the render itself.
$rendered = null;
YiiEvent::on(Pdf::class, Pdf::EVENT_BEFORE_RENDER_PDF, static function(PdfEvent $event) use (&$rendered): void {
    $rendered = array_map(static fn(PurchasedTicket $ticket) => $ticket->id, $event->variables['tickets']);
    sort($rendered);
    $event->pdf = 'pdf';
});
$download = static function(array $params) use ($app, &$rendered): ?array {
    $rendered = null;
    $app->request->setQueryParams($params + ['format' => 'plain']);

    try {
        (new DownloadsController('downloads', Events::$plugin))->runAction('pdf');
    } catch (NotFoundHttpException) {
        return null;
    }

    return $rendered;
};
$email = static function() use ($order, &$rendered): array {
    $rendered = null;
    $message = new Message();
    $event = new MailEvent(['craftEmail' => $message, 'commerceEmail' => new Email(['name' => 'Regression email', 'uid' => 'ticket-pdf-cancelled']), 'order' => $order]);
    Events::$plugin->getTickets()->onBeforeSendEmail($event);
    $attachments = count((fn() => $this->getSymfonyEmail()->getAttachments())->call($message));
    Events::$plugin->getTickets()->onAfterSendEmail($event);

    return ['tickets' => $rendered, 'attachments' => $attachments];
};
// The settings change stays in memory.
Events::$plugin->getSettings()->attachPdfToEmails = ['ticket-pdf-cancelled' => true];
$transaction = $app->db->beginTransaction();

try {
    $orderActive = array_map(static fn(PurchasedTicket $purchase) => $purchase->id, PurchasedTicket::find()->orderId($order->id)->reservationStatus(PurchasedTicket::RESERVATION_STATUS_ACTIVE)->all());
    $check(Events::$plugin->getPurchasedTickets()->cancelPurchasedTicket(PurchasedTicket::find()->id($cancelled)->one(), 'Regression'), 'The fixture purchased ticket can be cancelled.');
    $orderActive = array_values(array_diff($orderActive, [$cancelled]));
    sort($orderActive);

    $check($download(['number' => $order->number]) === $orderActive, 'The order PDF leaves out the cancelled ticket: ' . json_encode($rendered));
    $check($download(['number' => $order->number, 'lineItemId' => (int)$row['lineItemId']]) === $active, 'The line item PDF leaves out the cancelled ticket: ' . json_encode($rendered));
    $check($download(['number' => $order->number, 'ticketId' => $cancelled]) === null, 'Asking for the cancelled ticket by ID finds no ticket.');
    $check($download(['number' => $order->number, 'ticketId' => $active[0]]) === [$active[0]], 'An active ticket can still be downloaded by ID.');

    $sent = $email();
    $check($sent['tickets'] === $orderActive && $sent['attachments'] === 1, 'The email attachment leaves out the cancelled ticket: ' . json_encode($sent));

    // With every ticket in the order cancelled, there's nothing to download or attach.
    foreach ($orderActive as $id) {
        Events::$plugin->getPurchasedTickets()->cancelPurchasedTicket(PurchasedTicket::find()->id($id)->one(), 'Regression');
    }

    $check($download(['number' => $order->number]) === null, 'An order with only cancelled tickets has no PDF.');
    $sent = $email();
    $check($sent === ['tickets' => null, 'attachments' => 0], 'An order with only cancelled tickets gets no attachment: ' . json_encode($sent));
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks ticket PDF checks on PHP " . PHP_VERSION . ".\n";
