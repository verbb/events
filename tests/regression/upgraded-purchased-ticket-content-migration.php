<?php

use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Date;
use craft\fields\Dropdown;
use craft\fields\Lightswitch;
use craft\fields\PlainText;
use craft\fields\Users;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\TicketType;
use verbb\events\Events;
use verbb\events\migrations\m261225_000300_copy_purchased_ticket_content;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// Before 3.0.21, the Events 2 upgrade on MySQL left purchased tickets' field values in Craft 4's content table. The migration
// copies them, apart from any it can't place, and leaves purchased tickets with newer details alone. The database can't have a
// content table already, as creating one can't be rolled back. The test adds its own and drops it at the end.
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
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'The connected database must match the explicitly named disposable database.');
$check(!$app->db->tableExists('{{%content}}'), 'The disposable database can’t have a content table.');

// Craft prints a line for each element it copies.
$migrate = static function(): bool {
    ob_start();

    try {
        return (new m261225_000300_copy_purchased_ticket_content())->safeUp();
    } finally {
        ob_end_clean();
    }
};
$check($migrate(), 'Without a content table, there’s nothing to do.');

$projectConfig = $app->getProjectConfig();
$projectConfig->writeYamlAutomatically = false;
$projectConfig->readOnly = false;
$siteId = $app->getSites()->getPrimarySite()->id;
$tag = StringHelper::randomString(6);
$suffix = strtolower(StringHelper::randomString(8));

// Fields from Craft 4 have a random column suffix, and ones from Craft 3 don't. A date with a time zone has two columns.
$columns = [
    'name' => "field_name{$tag}_$suffix",
    'age' => "field_age$tag",
    'vip' => "field_vip$tag",
    'arrival' => "field_arrival{$tag}_$suffix",
    'arrivalTz' => "field_arrival{$tag}_tz_$suffix",
    'renamed' => "field_oldHandle{$tag}_$suffix",
];
$app->db->createCommand()->createTable('{{%content}}', [
    'id' => 'pk',
    'elementId' => 'integer NOT NULL',
    'siteId' => 'integer NOT NULL',
    'title' => 'string',
    $columns['name'] => 'text',
    $columns['age'] => 'integer',
    $columns['vip'] => 'boolean',
    $columns['arrival'] => 'datetime',
    $columns['arrivalTz'] => 'string',
    $columns['renamed'] => 'text',
])->execute();
$app->db->getSchema()->refresh();
$transaction = $app->db->beginTransaction();

try {
    $fields = [
        'name' => new PlainText(['name' => 'Name', 'handle' => "name$tag", 'columnSuffix' => $suffix]),
        'age' => new PlainText(['name' => 'Age', 'handle' => "age$tag"]),
        'vip' => new Lightswitch(['name' => 'VIP', 'handle' => "vip$tag", 'default' => true]),
        'arrival' => new Date(['name' => 'Arrival', 'handle' => "arrival$tag", 'columnSuffix' => $suffix, 'showTime' => true, 'showTimeZone' => true]),
        // Craft stores something for these when they're blank
        'meal' => new Dropdown(['name' => 'Meal', 'handle' => "meal$tag", 'options' => [['label' => 'None', 'value' => '', 'default' => true], ['label' => 'Vegan', 'value' => 'vegan']]]),
        'host' => new Users(['name' => 'Host', 'handle' => "host$tag"]),
    ];

    foreach ($fields as $field) {
        $check($app->getFields()->saveField($field), 'The fixture field saves: ' . json_encode($field->getErrors()));
    }

    $createType = static function(array $fields) use ($siteId): EventType {
        $handle = 'content' . StringHelper::randomString(8);
        $type = new EventType(['name' => $handle, 'handle' => $handle]);
        $type->setSiteSettings([$siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false])]);
        $layout = new FieldLayout(['type' => TicketType::class]);
        $layout->setTabs([new FieldLayoutTab(['name' => 'Content', 'layout' => $layout, 'elements' => array_map(static fn($field) => new CustomField($field), array_values($fields))])]);
        $type->getBehavior('ticketFieldLayout')->setFieldLayout($layout);

        if (!Events::$plugin->getEventTypes()->saveEventType($type)) {
            throw new RuntimeException(json_encode($type->getErrors()));
        }

        return Events::$plugin->getEventTypes()->getEventTypeById((int)$type->id);
    };
    $save = static function($element) use ($app): void {
        if (!$app->elements->saveElement($element)) {
            throw new RuntimeException($element::class . ': ' . json_encode($element->getErrors()));
        }
    };
    $createEvent = static function(EventType $type) use ($siteId, $save): array {
        $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Content']);
        $save($event);
        $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 10]);
        $save($ticketType);

        return [$event->id, $ticketType->id];
    };
    $purchase = static function(?int $eventId, ?int $ticketTypeId, array $old, ?array $new = null) use ($save, $siteId): int {
        $purchased = new PurchasedTicket(['eventId' => $eventId, 'ticketTypeId' => $ticketTypeId, 'checkedIn' => false]);
        $save($purchased);
        Db::update('{{%events_purchased_tickets}}', ['legacyTicketId' => 'ticketId'], ['id' => $purchased->id]);
        Db::update(Table::ELEMENTS_SITES, ['content' => $new, 'title' => "Title $purchased->id"], ['elementId' => $purchased->id]);
        Craft::$app->db->createCommand()->insert('{{%content}}', ['elementId' => $purchased->id, 'siteId' => $siteId] + $old, false)->execute();

        return $purchased->id;
    };
    $stored = static function(int $id): array {
        $row = (new Query())->select(['title', 'content'])->from(Table::ELEMENTS_SITES)->where(['elementId' => $id])->one();

        return [$row['title'], is_string($row['content']) ? Json::decode($row['content']) : $row['content']];
    };
    $warnings = static fn(): array => array_values(array_filter(array_map(static fn($message) => is_string($message[0]) ? $message[0] : '', Craft::getLogger()->messages), static fn($text) => str_starts_with($text, 'Skipped copying')));

    $type = $createType($fields);
    $uids = [];

    foreach ($type->getTicketTypeFieldLayout()->getCustomFieldElements() as $layoutElement) {
        $uids[array_search($layoutElement->getField()->handle, array_map(static fn($field) => $field->handle, $fields), true)] = $layoutElement->uid;
    }

    [$eventId, $ticketTypeId] = $createEvent($type);
    $old = static fn(string $name): array => [$columns['name'] => $name, $columns['age'] => 41, $columns['vip'] => false, $columns['arrival'] => '2026-03-01 17:00:00', $columns['arrivalTz'] => 'Australia/Melbourne'];

    $blank = $purchase($eventId, $ticketTypeId, $old('Sam'));
    $checkedIn = $purchase($eventId, $ticketTypeId, $old('Alex'), [$uids['vip'] => true]);
    $noTicketType = $purchase($eventId, null, $old('Kim'));
    $renamed = $purchase($eventId, $ticketTypeId, [$columns['name'] => 'Lee', $columns['renamed'] => 'Vegetarian']);
    $entered = $purchase($eventId, $ticketTypeId, $old('Before'), [$uids['age'] => '30']);
    $switched = $purchase($eventId, $ticketTypeId, $old('Before'), [$uids['vip'] => false]);
    $nothing = $purchase($eventId, $ticketTypeId, [], [$uids['age'] => '52']);
    $noEvent = $purchase(null, null, $old('Gone'));

    // Checking a ticket in from its edit page, or resaving them all, stores every field. One of these has a host from Events 2,
    // which was never in the old table.
    $resave = static function(int $id, array $values = []) use ($save): void {
        $purchased = PurchasedTicket::find()->id($id)->status(null)->one();
        $purchased->setFieldValues($values);
        $purchased->resaving = true;
        $save($purchased);
    };
    $adminId = User::find()->admin()->one()->id;
    $resaved = $purchase($eventId, $ticketTypeId, $old('Robin'));
    $resave($resaved, ["meal$tag" => '']);
    $check(($stored($resaved)[1][$uids['host']] ?? null) === [] && ($stored($resaved)[1][$uids['meal']] ?? null) === '', 'Saving a purchased ticket stores its blank fields: ' . json_encode($stored($resaved)));
    $related = $purchase($eventId, $ticketTypeId, $old('Charlie'));
    $resave($related, ["host$tag" => [$adminId]]);
    $check(($stored($related)[1][$uids['host']] ?? null) === [$adminId], 'Saving a purchased ticket stores its relations: ' . json_encode($stored($related)));

    // Craft 4 saved this one too, and Craft 5 has no layout element for the changes it recorded then. Checking it in from its edit
    // page posts every field, which records them again. The other one only has two records for its relation field.
    $changes = static fn(int $id, string $name): array => (new Query())->select(['layoutElementUid'])->from(Table::CHANGEDFIELDS)->where(['elementId' => $id, 'fieldId' => $fields[$name]->id])->orderBy('layoutElementUid')->column();
    $savedTwice = static function(string $name, array $changed) use ($purchase, $eventId, $ticketTypeId, $old, $siteId, $fields, $uids, $changes, $check, $tag, $save): int {
        $id = $purchase($eventId, $ticketTypeId, $old($name));

        foreach ($changed as $field => $value) {
            Db::insert(Table::CHANGEDFIELDS, ['elementId' => $id, 'siteId' => $siteId, 'fieldId' => $fields[$field]->id, 'layoutElementUid' => '0', 'dateUpdated' => Db::prepareDateForDb(new DateTime('-1 year')), 'propagated' => false]);
        }

        $purchased = PurchasedTicket::find()->id($id)->status(null)->one();

        foreach ($changed as $field => $value) {
            $purchased->setFieldValueFromRequest("$field$tag", $value);
        }

        $save($purchased);

        foreach (array_keys($changed) as $field) {
            $rows = array_map('trim', $changes($id, $field));
            sort($rows);
            $expected = ['0', $uids[$field]];
            sort($expected);
            $check($rows === $expected, "Craft has two records of {$name}’s $field changing: " . json_encode($rows));
        }

        return $id;
    };
    $bothSaved = $savedTwice('Jordan', ['name' => '', 'host' => '']);
    $relationSaved = $savedTwice('Riley', ['host' => '']);
    $purchased = PurchasedTicket::find()->id($entered)->status(null)->one();
    $purchased->setFieldValueFromRequest("age$tag", '31');
    $save($purchased);

    // Another site became the primary one after the upgrade, which moved the purchased ticket but not its old details.
    $moved = $purchase($eventId, $ticketTypeId, $old('Morgan'));
    Db::update('{{%content}}', ['siteId' => $siteId + 1000], ['elementId' => $moved], updateTimestamp: false);

    // An event type whose ticket type layout doesn't have the fields
    [$bareEventId, $bareTicketTypeId] = $createEvent($createType([]));
    $noFields = $purchase($bareEventId, $bareTicketTypeId, $old('Bare'));
    $untouched = [$entered, $switched, $nothing, $noEvent, $noFields];
    $before = array_map($stored, $untouched);
    $oldRows = static fn(): array => array_map(static fn($row) => array_diff_key($row, ['siteId' => true]), (new Query())->from('{{%content}}')->orderBy('id')->all());
    $rows = $oldRows();

    $copied = [$blank => 'Sam', $checkedIn => 'Alex', $noTicketType => 'Kim', $resaved => 'Robin', $related => 'Charlie', $moved => 'Morgan', $bothSaved => 'Jordan', $relationSaved => 'Riley'];
    $titles = array_map(static fn($id) => $stored($id)[0], array_combine(array_keys($copied), array_keys($copied)));

    Craft::getLogger()->messages = [];
    $check($migrate(), 'The migration runs.');

    foreach ($copied as $id => $name) {
        [$title, $content] = $stored($id);
        $check(($content[$uids['name']] ?? null) === $name && ($content[$uids['age']] ?? null) == 41 && ($content[$uids['vip']] ?? null) === false, "{$name}’s details are copied: " . json_encode($content));
        $check(($content[$uids['arrival']] ?? null) == ['date' => '2026-03-01 17:00:00', 'tz' => 'Australia/Melbourne'], "Both parts of {$name}’s arrival date are copied: " . json_encode($content));
        $check($title === $titles[$id], 'The title stays as it was: ' . json_encode($title));
    }

    $check(($stored($related)[1][$uids['host']] ?? null) === [$adminId], 'The purchased ticket keeps its relations: ' . json_encode($stored($related)));
    $loaded = PurchasedTicket::find()->id($blank)->status(null)->one();
    $check($loaded->getFieldValue("name$tag") === 'Sam' && $loaded->getFieldValue("age$tag") == '41', 'The purchased ticket shows its details.');
    $check(($stored($renamed)[1][$uids['name']] ?? null) === 'Lee', 'Details with a field are copied when another detail has none.');
    $check(array_map($stored, $untouched) === $before, 'Purchased tickets with newer details, no old details, no event or no fields are left alone: ' . json_encode([$before, array_map($stored, $untouched)]));

    $text = implode("\n", $warnings());
    $logged = static fn(string $start): string => implode("\n", array_filter($warnings(), static fn($warning) => str_contains($warning, $start)));
    $check(str_contains($logged("“{$type->handle}”"), $columns['renamed']) && !str_contains($logged("“{$type->handle}”"), $columns['name']) && !str_contains($logged("“{$type->handle}”"), $columns['arrivalTz']), 'Only the detail without a field is logged for the event type: ' . $text);
    $check(preg_match("/given new ones.*\b$entered\b.*\b$switched\b/", $text) === 1 && !preg_match("/given new ones.*\b($blank|$resaved|$related|$moved|$bothSaved|$relationSaved)\b/", $text), 'Purchased tickets with newer details are logged: ' . $text);
    $check(preg_match("/event no longer exists.*\b$noEvent\b/", $text) === 1, 'Purchased tickets without an event are logged: ' . $text);
    $check($changes($entered, 'age') === [$uids['age']], 'Craft’s record of what changed is kept for purchased tickets that aren’t copied.');
    $check($oldRows() == $rows, 'The old content is kept.');

    // A second run changes nothing.
    $state = static fn(): array => (new Query())->select(['id', 'title', 'content'])->from(Table::ELEMENTS_SITES)->orderBy('id')->all();
    $after = $state();
    $check($migrate() && $state() == $after, 'Running it again changes nothing.');

    echo "Passed $checks upgraded purchased ticket content checks on PHP " . PHP_VERSION . ".\n";
} finally {
    $transaction->rollBack();
    $app->db->createCommand()->dropTable('{{%content}}')->execute();
}
