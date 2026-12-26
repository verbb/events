<?php

use craft\db\Query;
use craft\db\Table;
use craft\fieldlayoutelements\CustomField;
use craft\fields\PlainText;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;
use verbb\events\Events;
use verbb\events\fieldlayoutelements\PurchasedTicketsField;
use verbb\events\fieldlayoutelements\TicketsField;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;
use verbb\events\services\EventTypes;

// The Events 2 upgrade changes event types in the database only, so their project config stays as Events 2 wrote it until each
// one is next saved. Applying that config keeps what the upgrade added to its field layouts. Events 3 config without a layout
// still removes it.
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

// Project config changes stay in memory, and the database rows roll back.
$projectConfig = $app->getProjectConfig();
$projectConfig->writeYamlAutomatically = false;
$projectConfig->readOnly = false;

$fields = $app->getFields();
$siteId = $app->getSites()->getPrimarySite()->id;
$siteUid = $app->getSites()->getPrimarySite()->uid;
$transaction = $app->db->beginTransaction();

try {
    $attendee = new PlainText(['name' => 'Attendee', 'handle' => 'attendee' . StringHelper::randomString(8)]);
    $check($fields->saveField($attendee), 'The fixture field saves.');

    $create = static function() use ($attendee, $siteId): EventType {
        $handle = 'events2' . StringHelper::randomString(8);
        $type = new EventType(['name' => $handle, 'handle' => $handle]);
        $type->setSiteSettings([$siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false, 'enabledByDefault' => true])]);
        $layouts = [
            'eventFieldLayout' => [Event::class, [new CustomField($attendee), new TicketsField(), new PurchasedTicketsField()]],
            'sessionFieldLayout' => [Session::class, [new CustomField($attendee)]],
            'ticketFieldLayout' => [TicketType::class, [new CustomField($attendee)]],
        ];

        foreach ($layouts as $behavior => [$elementType, $elements]) {
            $layout = new FieldLayout(['type' => $elementType]);
            $layout->setTabs([new FieldLayoutTab(['name' => 'Content', 'layout' => $layout, 'elements' => $elements])]);
            $type->getBehavior($behavior)->setFieldLayout($layout);
        }

        if (!Events::$plugin->getEventTypes()->saveEventType($type)) {
            throw new RuntimeException(json_encode($type->getErrors()));
        }

        return $type;
    };
    // The keys Events 2 wrote, with its event layout, which had neither of the panels the upgrade adds.
    $events2Config = static function(array $config): array {
        foreach ($config['eventFieldLayouts'] as &$layout) {
            foreach ($layout['tabs'] as &$tab) {
                $tab['elements'] = array_values(array_filter($tab['elements'], static fn($element) => !in_array($element['type'], [TicketsField::class, PurchasedTicketsField::class], true)));
            }
            unset($tab);
        }
        unset($layout);

        return [
            'name' => $config['name'],
            'handle' => $config['handle'],
            'hasTitleField' => true,
            'titleLabel' => 'Title',
            'titleFormat' => '',
            'hasTickets' => true,
            'siteSettings' => array_map(static fn($site) => array_diff_key($site, ['enabledByDefault' => true]), $config['siteSettings']),
            'eventFieldLayouts' => $config['eventFieldLayouts'],
        ];
    };
    $stored = static function(string $uid): array {
        $row = (new Query())->from('{{%events_event_types}}')->where(['uid' => $uid])->one();
        $layouts = [];

        foreach (['fieldLayoutId', 'sessionFieldLayoutId', 'ticketTypeFieldLayoutId'] as $column) {
            $layout = $row[$column] ? (new Query())->select(['id', 'uid', 'config'])->from(Table::FIELDLAYOUTS)->where(['id' => $row[$column], 'dateDeleted' => null])->one() : null;

            // The panels aren't in Events 2 config, so they're added again each time, with new IDs
            if ($layout && $column === 'fieldLayoutId') {
                $layoutConfig = json_decode($layout['config'], true);
                $layout['config'] = array_map(static fn($tab) => array_map(static fn($element) => in_array($element['type'], [TicketsField::class, PurchasedTicketsField::class], true) ? $element['type'] : $element, $tab['elements']), $layoutConfig['tabs']);
            }

            $layouts[$column] = $layout ? json_encode($layout) : null;
        }

        return $layouts;
    };

    $type = $create();
    $path = EventTypes::CONFIG_EVENTTYPES_KEY . '.' . $type->uid;
    $config = $projectConfig->get($path);
    $before = $stored($type->uid);
    $check(count(array_filter($before)) === 3, 'The event type has all three layouts to start with: ' . json_encode($before));

    // Put the event type's config back to what an upgraded site has, without applying it.
    $projectConfig->muteEvents = true;
    $projectConfig->set($path, $events2Config($config));
    $projectConfig->muteEvents = false;

    // Adding a site to Craft sets the new site's settings under each event type, which applies the rest of its config with them.
    // Craft applies each event type once per request for nested changes, so forget that it's been saved in this one.
    $workingConfig = (new ReflectionMethod($projectConfig, 'getCurrentWorkingConfig'))->invoke($projectConfig);
    (new ReflectionProperty($workingConfig, 'parsedChanges'))->setValue($workingConfig, []);
    $uriFormat = static fn() => (new Query())->select(['sites.uriFormat'])->from(['sites' => '{{%events_event_types_sites}}'])->innerJoin(['types' => '{{%events_event_types}}'], '[[types.id]] = [[sites.eventTypeId]]')->where(['types.uid' => $type->uid])->scalar();
    $projectConfig->set("$path.siteSettings.$siteUid", ['hasUrls' => true, 'uriFormat' => 'events-2/{slug}', 'template' => 'events/_event']);
    $check($uriFormat() === 'events-2/{slug}', 'The site setting is applied: ' . json_encode($uriFormat()));
    $check($stored($type->uid) === $before, 'Changing a site setting in Events 2 config keeps the layouts: ' . json_encode([$before, $stored($type->uid)]));

    $projectConfig->set($path, ['name' => 'Renamed'] + $events2Config($config));
    $check($stored($type->uid) === $before, 'Applying the whole Events 2 config keeps the layouts.');
    $check((new Query())->select(['name'])->from('{{%events_event_types}}')->where(['uid' => $type->uid])->scalar() === 'Renamed', 'Events 2 config still applies the event type’s other settings.');

    // A development site can change the layout in Events 2, then upgrade and deploy that config before the event type is saved.
    $added = new PlainText(['name' => 'Added', 'handle' => 'added' . StringHelper::randomString(8)]);
    $check($fields->saveField($added), 'The second fixture field saves.');
    $changed = $events2Config($config);
    $layoutUid = array_key_first($changed['eventFieldLayouts']);
    $changed['eventFieldLayouts'][$layoutUid]['tabs'][0]['elements'][] = ['uid' => StringHelper::UUID()] + (new CustomField($added))->toArray() + ['type' => CustomField::class, 'fieldUid' => $added->uid];
    $projectConfig->set($path, $changed);
    $after = $stored($type->uid);
    $check(str_contains($after['fieldLayoutId'], $added->uid) && substr_count($after['fieldLayoutId'], json_encode(TicketsField::class)) === 1 && substr_count($after['fieldLayoutId'], json_encode(PurchasedTicketsField::class)) === 1, 'A field added to the event layout in Events 2 is applied, with the panels: ' . $after['fieldLayoutId']);
    $check(['fieldLayoutId' => null] + $after === ['fieldLayoutId' => null] + $before, 'The other two layouts are kept.');
    $projectConfig->set($path, $events2Config($config));
    $check($stored($type->uid) === $before, 'Taking the field out again leaves the layouts as they were.');

    $noLayout = $events2Config($config);
    unset($noLayout['eventFieldLayouts']);
    $projectConfig->set($path, $noLayout);
    $check($stored($type->uid) === $before, 'An Events 2 event type without a layout keeps the one the upgrade gave it.');

    // Saving the event type writes the upgraded layouts to its config.
    $service = Events::$plugin->getEventTypes();
    $check($service->saveEventType($service->getEventTypeById((int)$type->id)), 'The upgraded event type saves.');
    $saved = $projectConfig->get($path);
    $check(array_key_exists('enableVersioning', $saved) && $saved['ticketFieldLayouts'] === $config['ticketFieldLayouts'] && $saved['sessionFieldLayouts'] === $config['sessionFieldLayouts'], 'Saving the event type writes its session and ticket type layouts to its config.');

    // From then on, a layout that isn't in the config has been removed.
    foreach (['sessionFieldLayouts' => 'sessionFieldLayoutId', 'ticketFieldLayouts' => 'ticketTypeFieldLayoutId', 'eventFieldLayouts' => 'fieldLayoutId'] as $key => $column) {
        $layoutId = (new Query())->select([$column])->from('{{%events_event_types}}')->where(['uid' => $type->uid])->scalar();
        unset($saved[$key]);
        $projectConfig->set($path, $saved);
        $check($stored($type->uid)[$column] === null, "A layout removed from Events 3 config is removed ($key).");
        $check((new Query())->from(Table::FIELDLAYOUTS)->where(['id' => $layoutId])->andWhere(['not', ['dateDeleted' => null]])->exists(), "The removed layout is deleted ($key).");
    }

    // A new environment has no upgraded layouts to keep, so it gets what the Events 2 config has.
    $newUid = StringHelper::UUID();
    $newConfig = ['handle' => 'events2' . StringHelper::randomString(8)] + $events2Config($config);
    $newConfig['eventFieldLayouts'] = [StringHelper::UUID() => reset($newConfig['eventFieldLayouts'])];
    $projectConfig->set(EventTypes::CONFIG_EVENTTYPES_KEY . '.' . $newUid, $newConfig);
    $new = $stored($newUid);
    $check($new['fieldLayoutId'] !== null && str_contains($new['fieldLayoutId'], $attendee->uid) && str_contains($new['fieldLayoutId'], json_encode(TicketsField::class)) && str_contains($new['fieldLayoutId'], json_encode(PurchasedTicketsField::class)), 'A new event type gets its event layout from Events 2 config, with the panels the upgrade adds: ' . json_encode($new));

    echo "Passed $checks Events 2 event type config checks on PHP " . PHP_VERSION . ".\n";
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}
