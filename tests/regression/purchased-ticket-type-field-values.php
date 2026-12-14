<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\fieldlayoutelements\CustomField;
use craft\fields\PlainText;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// Purchased tickets use their ticket type's field layout. At checkout they must start with the ticket type's field
// values, with line item options applied over them.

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
// Project config changes stay in memory: this script never ends a request, and the database rows roll back.
$app->projectConfig->writeYamlAutomatically = false;
$app->user->setIdentity(null);
$transaction = $app->db->beginTransaction();

try {
    $includes = new PlainText(['name' => 'Includes', 'handle' => 'includes' . StringHelper::randomString(6)]);
    $check($app->fields->saveField($includes), 'Save the fixture field.');
    $attendee = new PlainText(['name' => 'Attendee', 'handle' => 'attendee' . StringHelper::randomString(6)]);
    $check($app->fields->saveField($attendee), 'Save the attendee fixture field.');
    $layout = new FieldLayout(['type' => TicketType::class]);
    $layout->setTabs([new FieldLayoutTab(['layout' => $layout, 'name' => 'Content', 'elements' => [new CustomField($includes), new CustomField($attendee)]])]);
    $check($app->fields->saveLayout($layout), 'Save the fixture layout.');
    $type->ticketTypeFieldLayoutId = $layout->id;
    $type->getBehavior('ticketFieldLayout')->setFieldLayout($layout);
    $app->db->createCommand()->update('{{%events_event_types}}', ['ticketTypeFieldLayoutId' => $layout->id], ['id' => $type->id])->execute();

    $event = new Event(['title' => 'Ticket type values fixture', 'typeId' => $type->id, 'siteId' => $siteId, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+1 day'), 'endDate' => new DateTime('+1 day +1 hour')]);
    $save($session);
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'VIP', 'price' => 25, 'capacity' => 20]);
    $ticketType->setFieldValue($includes->handle, 'Backstage pass');
    $ticketType->setFieldValue($attendee->handle, 'Unnamed');
    $save($ticketType);
    $event->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->siteId($siteId)->one();
    $check($ticket !== null, 'Ticket generation succeeds.');
    $check(TicketType::find()->id($ticketType->id)->siteId($siteId)->status(null)->one()->getFieldValue($includes->handle) === 'Backstage pass', 'The ticket type holds its value.');

    $order = new Order(['number' => StringHelper::randomString(32), 'orderSiteId' => $siteId, 'storeId' => Commerce::getInstance()->getStores()->getCurrentStore()->id, 'email' => 'ticket-type-values-' . StringHelper::randomString(10) . '@example.test']);
    $save($order);

    foreach ([[], [$attendee->handle => 'Sam']] as $options) {
        $line = Commerce::getInstance()->getLineItems()->create($order, ['purchasableId' => $ticket->id, 'qty' => 1, 'options' => $options]);
        $line->refresh();
        $order->addLineItem($line);
    }

    $save($order);
    $check($order->markAsComplete(), 'The order completes.');
    $purchases = PurchasedTicket::find()->orderId($order->id)->status(null)->orderBy(['elements.id' => SORT_ASC])->all();
    $check(count($purchases) === 2, 'Both purchased tickets are created.');

    // Keyed by line item, so the check doesn't depend on allocation order.
    $values = [];

    foreach ($purchases as $purchase) {
        $options = $purchase->getLineItem()?->getOptions() ?? [];
        $values[$options ? 'options' : 'none'] = [$purchase->getFieldValue($includes->handle), $purchase->getFieldValue($attendee->handle)];
    }

    $check(($values['none'] ?? null) === ['Backstage pass', 'Unnamed'], 'A purchase with no options takes the ticket type’s values: ' . json_encode($values['none'] ?? null));
    $check(($values['options'] ?? null) === ['Backstage pass', 'Sam'], 'Line item options apply over the ticket type’s values: ' . json_encode($values['options'] ?? null));
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks purchased ticket field value checks on PHP " . PHP_VERSION . ".\n";
