<?php

use craft\base\ElementContainerFieldInterface;
use craft\base\NestedElementInterface;
use craft\elements\Entry;
use craft\elements\User;
use craft\enums\PropagationMethod;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\Addresses;
use craft\fields\ContentBlock;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\helpers\StringHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\models\OccurrenceRange;

$appPath = getenv('VERBB_TEST_APP');
$userId = getenv('VERBB_TEST_CP_USER_ID');
$database = getenv('VERBB_TEST_DISPOSABLE_DATABASE');

if (!$appPath || !$userId || !$database) {
    throw new RuntimeException('Set VERBB_TEST_APP, VERBB_TEST_CP_USER_ID and VERBB_TEST_DISPOSABLE_DATABASE to a disposable, populated Craft installation.');
}

$_SERVER['SCRIPT_FILENAME'] = $appPath . '/web/index.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_PORT'] = 80;
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ACCEPT'] = 'application/json';
$_SERVER['REQUEST_URI'] = '/' . (getenv('VERBB_TEST_CP_TRIGGER') ?: 'admin') . '/actions/elements/save';

require $appPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';

// Stands in for CKEditor, whose value is text that can have entries embedded in it.
class EmbeddedEntriesField extends PlainText implements ElementContainerFieldInterface
{
    public static array $entryTypes = [];

    public function getFieldLayoutProviders(): array
    {
        return self::$entryTypes;
    }

    public function getUriFormatForElement(NestedElementInterface $element): ?string
    {
        return null;
    }

    public function getRouteForElement(NestedElementInterface $element): mixed
    {
        return null;
    }

    public function getSupportedSitesForElement(NestedElementInterface $element): array
    {
        return [$element->siteId];
    }

    public function canViewElement(NestedElementInterface $element, User $user): ?bool
    {
        return null;
    }

    public function canSaveElement(NestedElementInterface $element, User $user): ?bool
    {
        return null;
    }

    public function canDuplicateElement(NestedElementInterface $element, User $user): ?bool
    {
        return null;
    }

    public function canDeleteElement(NestedElementInterface $element, User $user): ?bool
    {
        return null;
    }

    public function canDeleteElementForSite(NestedElementInterface $element, User $user): ?bool
    {
        return null;
    }
}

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
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
[$siteId, $otherSiteId] = array_map('intval', array_keys($type->getSiteSettings())) + [null, null];
$check($otherSiteId !== null, 'The event type must support at least two sites.');
$app->sites->setCurrentSite($siteId);
$user = User::find()->id($userId)->one();
$check($user !== null && !$user->admin && $user->can('accessCp'), 'Use a non-admin CP user.');
$request = static function(Session $source, string $action, array $params) use ($app): array {
    $app->controller = null;
    $app->request->setQueryParams([]);
    $app->request->setBodyParams($params + [
        $app->request->csrfParam => $app->request->getCsrfToken(),
        'elementId' => $source->id, 'elementType' => Session::class,
        'siteId' => $source->siteId, 'ownerId' => $source->getOwnerId(),
    ]);
    return $app->runAction('elements/' . $action)?->data ?? [];
};

$transaction = $app->db->beginTransaction();

try {
    $permissions = $app->userPermissions->getPermissionsByUserId($user->id);
    $app->userPermissions->saveUserPermissions($user->id, array_merge($permissions, [
        'accessCp', 'accessPlugin-events', 'events-viewEvents:' . $type->uid,
        'events-editEvents:' . $type->uid, 'events-createEvents:' . $type->uid,
        'events-viewSessions:' . $type->uid, 'events-editSessions:' . $type->uid,
        'events-createSessions:' . $type->uid, 'editSite:' . $app->sites->getSiteById($siteId)->uid,
        'editSite:' . $app->sites->getSiteById($otherSiteId)->uid,
    ]));
    $app->user->setIdentity($user);

    // Give sessions one of each field that stores its content as nested elements, with a plain field alongside.
    $app->projectConfig->writeYamlAutomatically = false;
    $suffix = 'x' . substr(md5(StringHelper::UUID()), 0, 6);
    $saveField = static function($field) use ($app, $check) {
        $check($app->fields->saveField($field), "{$field->name} must save: " . json_encode($field->getErrors()));

        return $field;
    };
    $saveContentBlock = static function(string $name, $inner) use ($saveField, $suffix): ContentBlock {
        $layout = new FieldLayout(['type' => \craft\elements\ContentBlock::class]);
        $layout->setTabs([['name' => 'Content', 'elements' => [new CustomField($inner)]]]);
        $contentBlock = new ContentBlock(['name' => $name, 'handle' => strtolower($name) . $suffix]);
        $contentBlock->setFieldLayout($layout);

        return $saveField($contentBlock);
    };
    $inner = $saveField(new PlainText(['name' => 'Room', 'handle' => "room$suffix", 'translationMethod' => PlainText::TRANSLATION_METHOD_SITE]));
    $contentBlock = $saveContentBlock('Location', $inner);
    // Entries hold a Content Block of their own
    $detail = $saveContentBlock('Detail', $inner);
    $entryType = new EntryType(['name' => "Item $suffix", 'handle' => "item$suffix"]);
    $layout = new FieldLayout(['type' => Entry::class]);
    $layout->setTabs([['name' => 'Content', 'elements' => [new EntryTitleField(), new CustomField($detail)]]]);
    $entryType->setFieldLayout($layout);
    $check($app->entries->saveEntryType($entryType), 'The entry type must save.');
    $fields = [
        'note' => $saveField(new PlainText(['name' => 'Note', 'handle' => "note$suffix"])),
        'programme' => $saveField(new Matrix(['name' => 'Programme', 'handle' => "programme$suffix", 'viewMode' => Matrix::VIEW_MODE_BLOCKS, 'entryTypes' => [$entryType]])),
        'agenda' => $saveField(new Matrix(['name' => 'Agenda', 'handle' => "agenda$suffix", 'viewMode' => Matrix::VIEW_MODE_CARDS, 'entryTypes' => [$entryType]])),
        'venues' => $saveField(new Addresses(['name' => 'Venues', 'handle' => "venues$suffix"])),
        'location' => $saveField($contentBlock),
        'local' => $saveField(new Matrix(['name' => 'Local', 'handle' => "local$suffix", 'viewMode' => Matrix::VIEW_MODE_BLOCKS, 'entryTypes' => [$entryType], 'propagationMethod' => PropagationMethod::None])),
        'body' => $saveField(new EmbeddedEntriesField(['name' => 'Body', 'handle' => "body$suffix", 'multiline' => true])),
    ];
    $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $type->getSessionFieldLayout()]);
    $tab->setElements(array_map(static fn($field) => new CustomField($field), array_values($fields)));
    $sessionLayout = $type->getSessionFieldLayout();
    $sessionLayout->setTabs([...$sessionLayout->getTabs(), $tab]);
    $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The event type must save: ' . json_encode($type->getErrors()));
    $handles = array_map(static fn($field) => $field->handle, $fields);

    // A series of three daily sessions, each with content of its own.
    $entries = static fn(string $day): array => [
        'entries' => [
            'new1' => ['type' => $entryType->handle, 'title' => "$day opening", 'fields' => [$detail->handle => ['fields' => [$inner->handle => "$day opening room"]]]],
            'new2' => ['type' => $entryType->handle, 'title' => "$day workshop", 'fields' => [$detail->handle => ['fields' => [$inner->handle => "$day workshop room"]]]],
        ],
        'sortOrder' => ['new1', 'new2'],
    ];
    $series = static function() use ($type, $siteId, $save, $handles, $entries, $inner): array {
        $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Occurrence range nested content', 'postDate' => new DateTime('-1 day')]);
        $save($event);
        $groupUid = StringHelper::UUID();
        $ids = [];

        foreach ([1, 2, 3] as $day) {
            $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'groupUid' => $groupUid, 'startDate' => new DateTime("2027-03-0$day 10:00"), 'endDate' => new DateTime("2027-03-0$day 12:00")]);
            $session->setFieldValues([
                $handles['note'] => "Day $day note",
                $handles['programme'] => $entries("Day $day"),
                $handles['agenda'] => $entries("Day $day"),
                $handles['venues'] => ['new1' => ['title' => "Day $day venue", 'countryCode' => 'AU', 'addressLine1' => '1 High St', 'locality' => 'Hobart', 'administrativeArea' => 'TAS', 'postalCode' => '7000']],
                $handles['location'] => ['fields' => [$inner->handle => "Day $day room"]],
                $handles['body'] => "Day $day body",
                $handles['local'] => $entries("Day $day local"),
            ]);
            $save($session);
            $ids[] = (int)$session->id;
        }

        return $ids;
    };
    $load = static fn(int $id): Session => Session::find()->id($id)->status(null)->one();
    // Everything a session shows, and which session each nested element belongs to
    $content = static function(int $id) use ($load, $handles, $inner, $detail): array {
        $session = $load($id);
        $content = ['note' => $session->getFieldValue($handles['note']), 'body' => $session->getFieldValue($handles['body'])];

        foreach (['programme', 'agenda', 'venues'] as $name) {
            $content[$name] = array_map(static fn($element) => $element->title . ((int)$element->getPrimaryOwnerId() === $id ? '' : ' (shared)'), $session->getFieldValue($handles[$name])->status(null)->all());
        }

        $content['details'] = array_map(static fn($entry) => $entry->getFieldValue($detail->handle)->getFieldValue($inner->handle), $session->getFieldValue($handles['programme'])->status(null)->all());
        $location = $session->getFieldValue($handles['location']);
        $content['location'] = $location->getFieldValue($inner->handle) . ((int)$location->getPrimaryOwnerId() === $id ? '' : ' (shared)');

        return $content;
    };
    $own = static fn(int $day): array => [
        'note' => "Day $day note",
        'body' => "Day $day body",
        'programme' => ["Day $day opening", "Day $day workshop"],
        'agenda' => ["Day $day opening", "Day $day workshop"],
        'venues' => ["Day $day venue"],
        'details' => ["Day $day opening room", "Day $day workshop room"],
        'location' => "Day $day room",
    ];
    $check(array_map($content, $series()) === [$own(1), $own(2), $own(3)], 'The fixture sessions must each have content of their own.');

    // The values the session editor posts, with the first nested element changed.
    $change = static function(int $id, string $name) use ($load, $handles, $entryType, $inner): array {
        if ($name === 'location') {
            return ['fields' => [$inner->handle => 'Changed room']];
        }

        $elements = $load($id)->getFieldValue($handles[$name])->all();

        if ($name === 'venues') {
            return [$elements[0]->id => ['title' => 'Changed venue', 'countryCode' => 'AU', 'addressLine1' => '1 High St', 'locality' => 'Hobart', 'administrativeArea' => 'TAS', 'postalCode' => '7000']];
        }

        return [
            'entries' => [$elements[0]->id => ['type' => $entryType->handle, 'title' => 'Changed opening']],
            'sortOrder' => array_map(static fn($element) => $element->id, $elements),
        ];
    };
    $changed = [
        'programme' => ['Changed opening', 'Day 1 workshop'],
        'agenda' => ['Changed opening', 'Day 1 workshop'],
        'venues' => ['Changed venue'],
        'location' => 'Changed room',
    ];
    $ranges = [
        'all' => ['type' => 'all'],
        'future' => ['type' => 'future'],
        'custom' => ['type' => 'custom', 'startDate' => '2027-03-01', 'endDate' => '2027-03-10'],
    ];
    $post = static function(int $id, array $values, array $range) use ($load, $request, $check): void {
        $result = $request($load($id), 'save', ['fields' => $values, 'occurrenceRange' => $range]);
        $check(!isset($result['errors']), 'The session must save: ' . json_encode($result['errors'] ?? []));
    };

    foreach ($ranges as $rangeType => $range) {
        // A change to a plain field reaches every occurrence and leaves their nested content alone.
        $ids = $series();
        $post($ids[0], [$handles['note'] => 'New note', $handles['body'] => 'New body'], $range);
        $expected = array_map(static fn(int $day): array => ['note' => 'New note', 'body' => 'New body'] + $own($day), [1, 2, 3]);
        $actual = array_map($content, $ids);
        $check($actual === $expected, "Changing plain fields ($rangeType) must keep each occurrence’s nested content: " . json_encode($actual));

        // A change to nested content stays with the session it belongs to.
        foreach ($changed as $name => $value) {
            $ids = $series();
            $post($ids[0], [$handles['note'] => 'New note', $handles[$name] => $change($ids[0], $name)], $range);
            $expected = array_map(static fn(int $day): array => ['note' => 'New note'] + $own($day), [1, 2, 3]);
            $expected[0] = [$name => $value] + $expected[0];
            $actual = array_map($content, $ids);
            $check($actual == $expected, "Changing $name ($rangeType) must not remove or share the other occurrences’ content: " . json_encode($actual));
        }
    }

    // Text with entries embedded in it, on either session, isn't copied.
    $embedded = '<p>Intro</p><craft-entry data-entry-id="1"></craft-entry>';
    $ids = $series();
    $post($ids[0], [$handles['body'] => $embedded], $ranges['all']);
    $check($content($ids[0])['body'] === $embedded && $content($ids[1]) === $own(2), 'Text with embedded entries must stay with its own session.');
    $post($ids[1], [$handles['body'] => 'New body'], $ranges['all']);
    $check($content($ids[0])['body'] === $embedded && $content($ids[2])['body'] === 'New body', 'Plain text must not replace another occurrence’s embedded entries.');

    // The other occurrences are copied into an event draft with their own content.
    $ids = $series();
    $draft = $app->drafts->createDraft($load($ids[0])->getOwner(), $user->id);
    $first = $app->elements->duplicateElement(Session::find()->id($ids[0])->ownerId($draft->id)->status(null)->one(), ['canonicalId' => $ids[0], 'primaryOwner' => $draft, 'owner' => $draft]);
    $first->setFieldValue($handles['note'], 'Draft note');
    $first->occurrenceRange = new OccurrenceRange(['type' => OccurrenceRange::TYPE_ALL]);
    $save($first);
    $copyId = Session::find()->ownerId($draft->id)->andWhere(['elements.canonicalId' => $ids[1]])->drafts(null)->status(null)->one()?->id;
    $check($copyId !== null && $copyId !== $ids[1], 'The draft must have its own copy of the second occurrence.');
    $check(array_map($content, $ids) === [$own(1), $own(2), $own(3)], 'The live occurrences must keep their content.');
    $check($content($copyId) === ['note' => 'Draft note'] + $own(2), 'The draft’s copy must have the second occurrence’s content: ' . json_encode($content($copyId)));

    // Another site's content stays as it is, for the edited session and the others.
    $ids = $series();
    $onSite = static function(int $id, int $siteId) use ($handles, $inner): array {
        $session = Session::find()->id($id)->siteId($siteId)->status(null)->one();

        return [array_map(static fn($entry) => $entry->title, $session->getFieldValue($handles['local'])->status(null)->all()), $session->getFieldValue($handles['location'])->getFieldValue($inner->handle)];
    };

    foreach ($ids as $i => $id) {
        $other = Session::find()->id($id)->siteId($otherSiteId)->status(null)->one();
        $other->setFieldValues([$handles['local'] => $entries("Other $i"), $handles['location'] => ['fields' => [$inner->handle => "Other $i room"]]]);
        $save($other);
    }

    $others = static fn(): array => array_map(static fn(int $id): array => $onSite($id, $otherSiteId), $ids);
    $expectedOthers = array_map(static fn(int $i): array => [["Other $i opening", "Other $i workshop"], "Other $i room"], [0, 1, 2]);
    $check($others() === $expectedOthers, 'Each site must start with content of its own: ' . json_encode($others()));
    $post($ids[0], [$handles['note'] => 'New note', $handles['local'] => $entries('Changed local'), $handles['location'] => $change($ids[0], 'location')], $ranges['all']);
    $check($others() === $expectedOthers, 'Changing several occurrences must leave another site’s content alone: ' . json_encode($others()));
    $check(array_map(static fn(int $id): array => $onSite($id, $siteId), $ids) === [
        [['Changed local opening', 'Changed local workshop'], 'Changed room'],
        [['Day 2 local opening', 'Day 2 local workshop'], 'Day 2 room'],
        [['Day 3 local opening', 'Day 3 local workshop'], 'Day 3 room'],
    ], 'The edited site must keep the other occurrences’ content.');

    // The editor names the fields that can be left out, for the choices that change several occurrences.
    $html = static fn(string $range): string => (new OccurrenceRange(['type' => $range]))->getInputHtml($load($ids[1]));
    $nestedNotice = 'Changes to Programme, Agenda, Venues, Location, Local only apply to this occurrence.';
    $textNotice = 'Changes to Body aren’t copied to or from occurrences with entries in their text.';
    $check(str_contains($html('all'), $nestedNotice), 'The range choices must name the fields that aren’t copied.');
    $check(!str_contains($html('all'), $textNotice), 'Text that can’t hold entries is always copied.');
    EmbeddedEntriesField::$entryTypes = [$entryType];
    $check(str_contains($html('all'), $textNotice), 'The range choices must name text fields that can hold entries.');
    $check(substr_count($html('all'), 'has-icon occurrence-range-notice"') === 2 && substr_count($html('single'), 'has-icon occurrence-range-notice hidden"') === 2, 'The notices must only show when changing several occurrences.');
} finally {
    $app->user->setIdentity(null);
    $transaction->rollBack();
}

echo "Occurrence range nested content checks passed: $checks\n";
