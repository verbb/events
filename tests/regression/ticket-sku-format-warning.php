<?php

use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fields\PlainText;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\helpers\TicketSkuFormat;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// A Ticket SKU Format with nothing that differs between sessions gives every session's ticket the same SKU. Saving
// such an event type in the control panel still saves it, with a warning. Existing tickets keep their SKUs.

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
$_SERVER['REQUEST_URI'] = '/' . (getenv('VERBB_TEST_CP_TRIGGER') ?: 'admin') . '/actions/events/event-types/save';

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
$service = Events::$plugin->getEventTypes();
$site = $app->getSites()->getPrimarySite();
$siteId = $site->id;
$app->getSites()->setCurrentSite($siteId);

// Keep the fixtures' event types out of the project config files. The plugin picks its console controllers when PHP runs
// from the command line, so point it at the web ones.
$app->getProjectConfig()->writeYamlAutomatically = false;
Events::$plugin->controllerNamespace = 'verbb\\events\\controllers';

// Saves an event type through the control panel's action and returns the warning shown afterwards, if any
$cpSave = static function(array $params) use ($app, $site): ?string {
    $app->response->setStatusCode(200);
    $app->getSession()->removeAllFlashes();
    $app->request->setBodyParams($params + [
        $app->request->csrfParam => $app->request->getCsrfToken(),
        'sessionTitleFormat' => '{dateSummary}',
        'ticketTitleFormat' => '{type.title} - {session.title}',
        'purchasedTicketTitleFormat' => '{event.title} - {ticket.title}',
        'sites' => [$site->handle => ['enabled' => '1', 'uriFormat' => '', 'template' => '', 'enabledByDefault' => '1']],
    ]);
    $app->runAction('events/event-types/save');

    foreach ($app->getSession()->getAllFlashes() as $flash) {
        // Control panel notifications are stored as their message and settings
        $message = is_array($flash) ? ($flash[0] ?? null) : $flash;

        if (is_string($message) && str_contains($message, 'SKU')) {
            return $message;
        }
    }

    return null;
};
$transaction = $app->db->beginTransaction();

try {
    $app->getUser()->setIdentity(User::find()->admin()->one());

    // The control panel saves the event type either way, and warns about the repeating format
    $warning = $cpSave(['name' => 'SKU warning CP', 'handle' => 'skuWarningCp', 'ticketSkuFormat' => '{event.slug}-{type.title}']);
    $saved = $service->getEventTypeByHandle('skuWarningCp');
    $check($saved !== null && $saved->ticketSkuFormat === '{event.slug}-{type.title}', 'The event type with a repeating SKU format is saved.');
    $check($warning !== null, 'Saving it shows a warning.');

    $warning = $cpSave(['eventTypeId' => $saved->id, 'name' => 'SKU warning CP', 'handle' => 'skuWarningCp', 'ticketSkuFormat' => '{event.slug}-{sessionId}-{typeId}']);
    $check($service->getEventTypeByHandle('skuWarningCp')->ticketSkuFormat === '{event.slug}-{sessionId}-{typeId}', 'A format that differs by session is saved.');
    $check($warning === null, 'A format that differs by session shows no warning, got ' . var_export($warning, true));

    $warning = $cpSave(['eventTypeId' => $saved->id, 'name' => 'SKU warning CP', 'handle' => 'skuWarningCp', 'ticketSkuFormat' => '']);
    $check($warning === null, 'A blank format shows no warning.');

    // Tickets generated with a repeating format keep their SKUs when the event type is saved again
    $saved = $service->getEventTypeByHandle('skuWarningCp');
    $saved->ticketSkuFormat = '{event.slug}-{type.title}';
    $check($service->saveEventType($saved), 'The repeating format saves.');
    $event = new Event(['typeId' => $saved->id, 'siteId' => $siteId, 'title' => 'SKU warning event', 'slug' => 'sku-warning-event', 'postDate' => new DateTime('-1 day')]);
    $save($event);

    foreach (['+40 days', '+41 days'] as $day) {
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime("$day 10:00"), 'endDate' => new DateTime("$day 12:00")]));
    }

    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 10]));
    $event->updateTickets();
    $skus = Ticket::find()->eventId($event->id)->status(null)->select(['commerce_purchasables.sku'])->column();
    $check($skus === ['sku-warning-event-Adult', 'sku-warning-event-Adult'], 'The repeating format gives both sessions’ tickets the same SKU, as the warning says: ' . json_encode($skus));

    $warning = $cpSave(['eventTypeId' => $saved->id, 'name' => 'SKU warning CP', 'handle' => 'skuWarningCp', 'ticketSkuFormat' => '{event.slug}-{type.title}']);
    $check($warning !== null, 'Saving the event type again warns again.');
    $check(Ticket::find()->eventId($event->id)->status(null)->select(['commerce_purchasables.sku'])->column() === $skus, 'Existing tickets keep their SKUs.');

    // Which formats repeat for every session
    $field = new PlainText(['name' => 'Session code', 'handle' => 'skuSessionCode']);
    $check($app->getFields()->saveField($field), 'A Plain Text field can be saved.');
    $type = new EventType(['name' => 'SKU format warning', 'handle' => 'skuFormatWarning']);
    $type->setSiteSettings([$siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false])]);
    $tab = $type->getSessionFieldLayout()->getTabs()[0];
    $tab->setElements([...$tab->getElements(), new CustomField($field)]);
    $check($service->saveEventType($type), 'The event type saves.');
    $type = $service->getEventTypeByHandle('skuFormatWarning');

    $formats = [
        '' => false,
        '{event.slug}-{type.title}' => true,
        'TICKET' => true,
        '{event.slug}-{typeId}-{event.title|upper}' => true,
        '{event.slug}-{sessionId}-{typeId}' => false,
        '{event.slug}-{session.startDate|date("Ymd")}-{type.id}' => false,
        '{event.slug}-{session.title}' => false,
        '{{ object.session.id }}-{{ object.type.id }}' => false,
        '{title}' => false,
        // A format that renders to nothing leaves each ticket with a random SKU
        '{id}' => false,
        '{% if false %}X{% endif %}' => false,
        // Only real sessions and tickets have custom field values, so a format using one can't be judged here
        "{event.slug}-{session.{$field->handle}}" => false,
        "{{$field->handle}}" => false,
        "{event.slug}-{{ object.session.{$field->handle} }}" => false,
        // A format that can't be rendered isn't reported here
        '{event.slugg}' => false,
    ];

    foreach ($formats as $format => $expected) {
        $type->ticketSkuFormat = $format;
        $check(TicketSkuFormat::isSameForEverySession($type) === $expected, "The format “{$format}” " . ($expected ? 'is' : 'isn’t') . ' reported as giving every session the same SKU.');
    }
} finally {
    $transaction->rollBack();
}

echo "Passed $checks ticket SKU format warning checks on PHP " . PHP_VERSION . ".\n";
