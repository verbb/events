<?php

use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fields\PlainText;
use craft\web\View;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// Tickets hold no custom field values of their own. The examples given beside the Ticket Title Format and Ticket SKU
// Format settings must be ones that give a field's value when someone puts their own field's handle in them.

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
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/' . (getenv('VERBB_TEST_CP_TRIGGER') ?: 'admin') . '/events/event-types/new';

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
$types = Events::$plugin->getEventTypes();
$siteId = $app->getSites()->getPrimarySite()->id;
$app->getSites()->setCurrentSite($siteId);

// Keep the fixtures out of the project config files
$app->getProjectConfig()->writeYamlAutomatically = false;
$transaction = $app->db->beginTransaction();

try {
    $app->getUser()->setIdentity(User::find()->admin()->one());

    // One field, required on events, sessions and ticket types, with a different value on each
    $values = ['event' => 'Spring', 'session' => 'Hall A', 'type' => 'Gold'];
    $field = new PlainText(['name' => 'Format note', 'handle' => 'formatNote']);
    $check($app->getFields()->saveField($field), 'The field saves: ' . json_encode($field->getErrors()));

    $type = new EventType(['name' => 'Format fields', 'handle' => 'formatFields']);
    $type->setSiteSettings([$siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false])]);

    foreach ([$type->getFieldLayout(), $type->getSessionFieldLayout(), $type->getTicketTypeFieldLayout()] as $layout) {
        $tab = $layout->getTabs()[0];
        $tab->setElements([...$tab->getElements(), new CustomField($field, ['required' => true])]);
    }

    $check($types->saveEventType($type), 'The event type saves: ' . json_encode($type->getErrors()));

    // Creates an event with new tickets for the formats, as an editor's would be, and returns its ticket
    $ticketFor = static function(string $titleFormat, string $skuFormat) use ($type, $types, $siteId, $save, $check, $values): Ticket {
        $type->ticketTitleFormat = $titleFormat;
        $type->ticketSkuFormat = $skuFormat;
        $check($types->saveEventType($type), "The formats “{$titleFormat}” and “{$skuFormat}” save: " . json_encode($type->getErrors()));

        $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Format fields', 'postDate' => new DateTime('-1 day')]);
        $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+40 days 10:00'), 'endDate' => new DateTime('+40 days 12:00')]);
        $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 25]);

        foreach (['event' => $event, 'session' => $session, 'type' => $ticketType] as $name => $element) {
            // The event has to be saved before the others can be given its ID
            if ($name !== 'event') {
                $element->setPrimaryOwner($event);
                $element->setOwner($event);
            }

            $element->setFieldValue('formatNote', $values[$name]);
            $save($element);
        }

        $event->updateTickets();

        return Ticket::find()->eventId($event->id)->one();
    };

    // The examples in each setting's instructions, as shown on the event type's settings page
    $html = $app->getView()->renderTemplate('events/event-types/_edit', [
        'eventTypeId' => $type->id,
        'eventType' => $type,
        'brandNewEventType' => false,
        'title' => $type->name,
    ], View::TEMPLATE_MODE_CP);
    $document = new DOMDocument();
    @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $xpath = new DOMXPath($document);

    foreach (['ticketTitleFormat', 'ticketSkuFormat'] as $setting) {
        $examples = [];

        foreach ($xpath->query("//*[@id='$setting-instructions']//code") as $code) {
            $examples[] = trim($code->textContent);
        }

        $check($examples !== [], "The $setting instructions give an example.");

        foreach ($examples as $example) {
            $format = str_replace('myCustomField', 'formatNote', $example);
            $ticket = $setting === 'ticketTitleFormat' ? $ticketFor("Ticket $format", '') : $ticketFor('{type.title}', "SKU $format");
            $result = $setting === 'ticketTitleFormat' ? $ticket->title : $ticket->sku;
            $expected = array_map(static fn(string $value) => ($setting === 'ticketTitleFormat' ? 'Ticket ' : 'SKU ') . $value, $values);
            $check(in_array($result, $expected, true), "The $setting example “{$example}” gives the field’s value, got “{$result}”.");
        }
    }

    // The forms in the docs, for a new ticket and after it's re-saved
    $format = '{event.formatNote} {type.formatNote} {session.formatNote}';
    $ticket = $ticketFor($format, $format);
    $check($ticket->title === 'Spring Gold Hall A', "A title can use the fields of all three, got “{$ticket->title}”.");
    $check($ticket->sku === 'Spring Gold Hall A', "A SKU can use the fields of all three, got “{$ticket->sku}”.");

    $ticket->resaving = true;
    $save($ticket);
    $ticket = Ticket::find()->id($ticket->id)->one();
    $check($ticket->sku === 'Spring Gold Hall A', "Re-saving keeps the fields in the SKU, got “{$ticket->sku}”.");
} finally {
    $transaction->rollBack();
}

echo "Passed $checks ticket format field checks on PHP " . PHP_VERSION . ".\n";
