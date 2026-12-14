<?php

use craft\db\Query;
use craft\db\Table;
use craft\fieldlayoutelements\CustomField;
use craft\fields\PlainText;
use craft\helpers\FileHelper;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use Symfony\Component\Yaml\Yaml;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;
use verbb\events\migrations\m261209_000003_event_type_card_views;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;
use verbb\events\services\EventTypes;

// Event type layouts stored in project config before Craft 5.9 keep their thumbnail and card settings on each field.
// The migration moves them to the layout, as Craft's own migration does for its layouts.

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
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'The connected database must match the explicitly named disposable database.');

// Read the incoming schema version from a temporary folder, so the site's own project config files aren't used or written.
$projectConfig = $app->getProjectConfig();
$projectConfig->writeYamlAutomatically = false;
$projectConfig->readOnly = false;
$projectConfig->folderName = 'project-' . StringHelper::randomString(12);
$folder = $app->getPath()->getConfigPath() . DIRECTORY_SEPARATOR . $projectConfig->folderName;
$incoming = static function(string $schemaVersion) use ($projectConfig, $folder): void {
    FileHelper::writeToFile($folder . '/project.yaml', Yaml::dump(['dateModified' => time(), 'plugins' => ['events' => ['schemaVersion' => $schemaVersion]]]));
    (new ReflectionProperty($projectConfig, '_externalConfig'))->setValue($projectConfig, null);
};
$keys = ['eventFieldLayouts', 'sessionFieldLayouts', 'ticketFieldLayouts'];
$migrate = static fn() => (new m261209_000003_event_type_card_views())->safeUp();
$jobs = static fn(): int => (int)(new Query())->from(Table::QUEUE)->count('*');
$transaction = $app->db->beginTransaction();

try {
    $thumb = new PlainText(['name' => 'Thumb', 'handle' => 'thumb' . StringHelper::randomString(8)]);
    $card = new PlainText(['name' => 'Card', 'handle' => 'card' . StringHelper::randomString(8)]);
    $check($app->getFields()->saveField($thumb) && $app->getFields()->saveField($card), 'The fixture fields save.');

    $siteId = $app->getSites()->getPrimarySite()->id;
    $create = static function() use ($thumb, $card, $siteId): string {
        $handle = 'cards' . StringHelper::randomString(8);
        $type = new EventType(['name' => $handle, 'handle' => $handle]);
        $type->setSiteSettings([$siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false, 'enabledByDefault' => true])]);

        foreach (['eventFieldLayout' => Event::class, 'sessionFieldLayout' => Session::class, 'ticketFieldLayout' => TicketType::class] as $behavior => $elementType) {
            $layout = new FieldLayout(['type' => $elementType]);
            $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $layout]);
            $tab->setElements([new CustomField($thumb), new CustomField($card)]);
            $layout->setTabs([$tab]);
            $type->getBehavior($behavior)->setFieldLayout($layout);
        }

        if (!Events::$plugin->getEventTypes()->saveEventType($type)) {
            throw new RuntimeException(json_encode($type->getErrors()));
        }

        return EventTypes::CONFIG_EVENTTYPES_KEY . '.' . $type->uid;
    };
    // Rewrite a saved event type's layouts the way Craft 5.8 stored them, without touching the database layouts.
    $age = static function(string $path, bool $flagged) use ($projectConfig, $keys, $thumb, $card): void {
        $config = $projectConfig->get($path);

        foreach ($keys as $key) {
            foreach ($config[$key] as &$layout) {
                unset($layout['cardView'], $layout['thumbFieldKey']);

                foreach ($layout['tabs'] as &$tab) {
                    foreach ($tab['elements'] as &$element) {
                        $element['providesThumbs'] = $flagged && ($element['fieldUid'] ?? null) === $thumb->uid;
                        $element['includeInCards'] = $flagged && ($element['fieldUid'] ?? null) === $card->uid;
                    }
                    unset($element);
                }
                unset($tab);
            }
            unset($layout);
        }

        $projectConfig->muteEvents = true;
        $projectConfig->set($path, $config);
        $projectConfig->muteEvents = false;
    };
    $element = static function(array $layout, string $fieldUid): string {
        foreach ($layout['tabs'] as $tab) {
            foreach ($tab['elements'] as $element) {
                if (($element['fieldUid'] ?? null) === $fieldUid) {
                    return "layoutElement:{$element['uid']}";
                }
            }
        }

        throw new RuntimeException('Missing layout element.');
    };
    $stored = static function(string $layoutUid): array {
        $config = (new Query())->select(['config'])->from(Table::FIELDLAYOUTS)->where(['uid' => $layoutUid])->scalar();

        return is_string($config) ? Json::decode($config) : $config;
    };

    $flagged = $create();
    $plain = $create();
    $age($flagged, true);
    $age($plain, false);
    $before = $projectConfig->get($flagged);
    $plainBefore = $projectConfig->get($plain);

    // Config that's already at this schema version has been through the migration elsewhere, and is applied as it is.
    $incoming('1.2.3');
    $migrate();
    $check($projectConfig->get($flagged) === $before, 'Config from a site that has already updated is left alone.');

    $incoming('1.2.2');
    $migrate();
    $after = $projectConfig->get($flagged);

    foreach ($keys as $key) {
        $layoutUid = array_key_first($after[$key]);
        $layout = $after[$key][$layoutUid];
        $check($layoutUid === array_key_first($before[$key]), "$key keeps its layout UID.");
        $check(($layout['thumbFieldKey'] ?? null) === $element($layout, $thumb->uid), "$key keeps its thumbnail field: " . json_encode($layout['thumbFieldKey'] ?? null));
        $check(($layout['cardView'] ?? null) === [$element($layout, $card->uid)], "$key keeps its card field: " . json_encode($layout['cardView'] ?? null));
        $check(!str_contains(json_encode($layout), 'providesThumbs') && !str_contains(json_encode($layout), 'includeInCards'), "$key no longer has the old settings.");
        $check(($stored($layoutUid)['thumbFieldKey'] ?? null) === $layout['thumbFieldKey'] && ($stored($layoutUid)['cardView'] ?? null) === $layout['cardView'], "$key has them in the database too, which had lost them.");
    }

    $check($projectConfig->get($plain) === $plainBefore, 'An event type without either setting is left alone.');

    // Running it again changes nothing, and settings a layout already has aren't replaced.
    $queued = $jobs();
    $migrate();
    $check($projectConfig->get($flagged) === $after && $jobs() === $queued, 'A second run changes nothing.');

    $layoutUid = array_key_first($after['eventFieldLayouts']);
    $mixed = $after;
    $mixed['eventFieldLayouts'][$layoutUid]['tabs'][0]['elements'] = array_map(static fn(array $item) => ['providesThumbs' => ($item['fieldUid'] ?? null) === $card->uid] + $item, $mixed['eventFieldLayouts'][$layoutUid]['tabs'][0]['elements']);
    $projectConfig->muteEvents = true;
    $projectConfig->set($flagged, $mixed);
    $projectConfig->muteEvents = false;
    $migrate();
    $check($projectConfig->get($flagged)['eventFieldLayouts'][$layoutUid]['thumbFieldKey'] === $after['eventFieldLayouts'][$layoutUid]['thumbFieldKey'], 'A thumbnail field already on the layout wins.');
} finally {
    FileHelper::removeDirectory($folder);

    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks event type card view migration checks on PHP " . PHP_VERSION . ".\n";
