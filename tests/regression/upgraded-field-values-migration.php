<?php

use craft\db\Query;
use craft\db\Table;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Dropdown;
use craft\fields\PlainText;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\TicketType;
use verbb\events\migrations\m261225_000300_move_upgraded_field_values;
use yii\caching\TagDependency;

// Events 2 ticket types each had a field layout, and an upgraded event type has one. The migration moves purchased tickets'
// field values from the old layouts' IDs to the current layout's, and never replaces or drops one. Needs a purchased ticket
// from Events 2 and two Plain Text fields. Everything it changes rolls back.
$appPath = getenv('VERBB_TEST_APP');
$database = getenv('VERBB_TEST_DISPOSABLE_DATABASE');

if (!$appPath || !$database) {
    throw new RuntimeException('Set VERBB_TEST_APP and VERBB_TEST_DISPOSABLE_DATABASE to a disposable Craft installation that was upgraded from Events 2.');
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
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'The connected database must match the explicitly named disposable database.');
$check($app->db->tableExists('{{%events_legacy_tickets}}'), 'A site upgraded from Events 2 is required.');

$fields = array_slice(array_values(array_filter($app->fields->getAllFields(), static fn($field) => $field instanceof PlainText)), 0, 2);
$check(count($fields) === 2, 'Two Plain Text fields are required.');
[$name, $age] = $fields;

$purchase = (new Query())
    ->select(['purchasedTickets.id', 'eventTypeId' => 'events.typeId', 'eventType' => 'eventTypes.handle', 'legacyTypeId' => 'ticketTypes.legacyTicketTypeId'])
    ->from(['purchasedTickets' => '{{%events_purchased_tickets}}'])
    ->innerJoin(['ticketTypes' => '{{%events_ticket_types}}'], '[[ticketTypes.id]] = [[purchasedTickets.ticketTypeId]]')
    ->innerJoin(['events' => '{{%events_events}}'], '[[events.id]] = [[ticketTypes.primaryOwnerId]]')
    ->innerJoin(['eventTypes' => '{{%events_event_types}}'], '[[eventTypes.id]] = [[events.typeId]]')
    ->where(['not', ['purchasedTickets.legacyTicketId' => null]])
    ->andWhere(['not', ['ticketTypes.legacyTicketTypeId' => null]])
    ->one();
$check((bool)$purchase, 'A purchased ticket from Events 2 is required.');

$layout = static function(array $fields) use ($app): array {
    $fieldLayout = new FieldLayout(['type' => TicketType::class]);
    $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $fieldLayout]);
    $tab->setElements(array_map(static fn($field) => new CustomField($field), $fields));
    $fieldLayout->setTabs([$tab]);

    if (!$app->fields->saveLayout($fieldLayout)) {
        throw new RuntimeException('The field layout must save.');
    }

    return [$fieldLayout->id, ...array_map(static fn($element) => $element->uid, $fieldLayout->getCustomFieldElements())];
};
$row = static fn(): array => (new Query())->select(['content', 'dateUpdated'])->from(Table::ELEMENTS_SITES)->where(['elementId' => $purchase['id']])->orderBy('id')->one();
$migrate = static function(array $content) use ($app, $purchase, $row): array {
    Db::update(Table::ELEMENTS_SITES, ['content' => $content, 'dateUpdated' => '2024-01-02 03:04:05'], ['elementId' => $purchase['id']], updateTimestamp: false);
    $app->log->getLogger()->messages = [];

    if (!(new m261225_000300_move_upgraded_field_values())->safeUp()) {
        throw new RuntimeException('The migration must succeed.');
    }

    return Json::decode($row()['content']);
};
// Only this event type's, as the site can have others
$warnings = static fn(): string => implode(' ', array_map(static fn($message) => $message[0], array_filter($app->log->getLogger()->messages, static fn($message) => str_contains($message[2], 'm261225_000300') && str_contains($message[0], "“{$purchase['eventType']}” event type"))));
$skipped = static fn(): string => implode(' ', array_map(static fn($message) => $message[0], array_filter($app->log->getLogger()->messages, static fn($message) => str_contains($message[2], 'm261225_000300') && str_starts_with($message[0], 'Skipped'))));
$app->projectConfig->writeYamlAutomatically = false;
$transaction = $app->db->beginTransaction();

try {
    // The event type kept the first ticket type's layout. The purchased ticket is for the second one, which had both fields.
    [$currentId, $currentName] = $layout([$name]);
    [$legacyId, $legacyName, $legacyAge] = $layout([$name, $age]);
    Db::update('{{%events_event_types}}', ['ticketTypeFieldLayoutId' => $currentId], ['id' => $purchase['eventTypeId']]);
    Db::update('{{%events_legacy_ticket_types}}', ['fieldLayoutId' => $legacyId], ['id' => $purchase['legacyTypeId']]);

    $content = $migrate([$legacyName => 'Casey', $legacyAge => '7', 'other' => 'Kept']);
    $check($content == [$currentName => 'Casey', $legacyAge => '7', 'other' => 'Kept'], 'A field that’s in the current layout moves to it, and everything else stays: ' . json_encode($content));
    $check(str_contains($warnings(), "“{$age->handle}”") && !str_contains($warnings(), "“{$name->handle}”"), 'Only the field that isn’t in the current layout is logged: ' . $warnings());
    $check(str_starts_with($row()['dateUpdated'], '2024-01-02'), 'The updated date stays.');

    $check($migrate($content) == $content, 'Running it again changes nothing.');

    $content = $migrate([$legacyName => 'Casey', $currentName => 'Edited']);
    $check($content == [$legacyName => 'Casey', $currentName => 'Edited'], 'A value entered since the upgrade wins: ' . json_encode($content));

    // Saving a purchased ticket from its edit page stores a blank for a dropdown with a blank option.
    $meal = new Dropdown(['name' => 'Meal', 'handle' => 'meal' . strtolower(StringHelper::randomString(8)), 'options' => [['label' => 'None', 'value' => '', 'default' => true], ['label' => 'Vegan', 'value' => 'vegan']]]);
    $check($app->fields->saveField($meal), 'The dropdown field must save: ' . json_encode($meal->getErrors()));
    [$currentId, $currentMeal, $currentName] = $layout([$meal, $name]);
    [$legacyId, $legacyMeal, $legacyName] = $layout([$meal, $name]);
    Db::update('{{%events_event_types}}', ['ticketTypeFieldLayoutId' => $currentId], ['id' => $purchase['eventTypeId']]);
    Db::update('{{%events_legacy_ticket_types}}', ['fieldLayoutId' => $legacyId], ['id' => $purchase['legacyTypeId']]);
    $content = $migrate([$legacyMeal => 'vegan', $currentMeal => '', $legacyName => 'Casey', $currentName => []]);
    $check($content == [$currentMeal => 'vegan', $currentName => 'Casey'], 'A blank stored since the upgrade doesn’t hide the old value: ' . json_encode($content));
    $content = $migrate([$legacyMeal => 'vegan', $currentMeal => '0']);
    $check($content == [$legacyMeal => 'vegan', $currentMeal => '0'], 'A zero isn’t a blank: ' . json_encode($content));

    // The current layout has both fields, as it does when the site upgrades with this release.
    [$bothId, $bothName, $bothAge] = $layout([$name, $age]);
    [$legacyId, $legacyName, $legacyAge] = $layout([$name, $age]);
    Db::update('{{%events_legacy_ticket_types}}', ['fieldLayoutId' => $legacyId], ['id' => $purchase['legacyTypeId']]);
    Db::update('{{%events_event_types}}', ['ticketTypeFieldLayoutId' => $bothId], ['id' => $purchase['eventTypeId']]);
    $app->cache->set('upgraded-field-values', true, 60, new TagDependency(['tags' => ['element::' . PurchasedTicket::class]]));
    $content = $migrate([$legacyName => 'Casey', $legacyAge => '7']);
    $check($app->cache->get('upgraded-field-values') === false, 'Caches of purchased tickets are cleared.');
    $check($content == [$bothName => 'Casey', $bothAge => '7'], 'Both fields move when both are in the current layout: ' . json_encode($content));
    $check($warnings() === '', 'Nothing is logged when every value has moved: ' . $warnings());

    // A purchased ticket whose ticket type was permanently deleted, then its event.
    $links = (new Query())->select(['ticketTypeId', 'eventId'])->from('{{%events_purchased_tickets}}')->where(['id' => $purchase['id']])->one();
    Db::update('{{%events_purchased_tickets}}', ['ticketTypeId' => null], ['id' => $purchase['id']]);
    $content = $migrate([$legacyName => 'Casey', $legacyAge => '7']);
    $check($content == [$bothName => 'Casey', $bothAge => '7'], 'Values move for a purchased ticket with no ticket type: ' . json_encode($content));
    $check(preg_match("/\\b{$purchase['id']}\\b/", $skipped()) === 0, 'A purchased ticket with no ticket type isn’t logged: ' . $skipped());
    Db::update('{{%events_purchased_tickets}}', ['eventId' => null], ['id' => $purchase['id']]);
    $check($migrate([$legacyName => 'Casey']) == [$legacyName => 'Casey'], 'A purchased ticket with no event is left alone.');
    $check(preg_match("/\\b{$purchase['id']}\\b/", $skipped()) === 1, 'A purchased ticket with no event is logged: ' . $skipped());
    Db::update('{{%events_purchased_tickets}}', $links, ['id' => $purchase['id']]);

    // A purchased ticket that isn't from Events 2.
    Db::update('{{%events_purchased_tickets}}', ['legacyTicketId' => null], ['id' => $purchase['id']]);
    $check($migrate([$legacyName => 'Casey']) == [$legacyName => 'Casey'], 'Purchased tickets that aren’t from Events 2 are left alone.');

    echo "Passed $checks upgraded field value migration checks on PHP " . PHP_VERSION . ".\n";
} finally {
    $transaction->rollBack();
}
