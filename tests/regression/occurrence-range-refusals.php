<?php

use craft\base\Element;
use craft\db\Table;
use craft\elements\Entry;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\helpers\Db;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\models\OccurrenceRange;
use yii\base\Event as YiiEvent;
use yii\base\ModelEvent;

// When another occurrence can't take a change, the edited session is refused with an error on the form that names it. It
// used to be found out after the session was saved, which the CP shows as a server error. Fixtures roll back.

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

$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0];
$siteId = (int)array_key_first($type->getSiteSettings());
$find = static fn(int $id): Session => Session::find()->id($id)->siteId($siteId)->status(null)->one();

// Four sessions a week apart, each running from Monday to Wednesday
$series = static function() use ($type, $siteId, $save): array {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Range refusals']);
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('2031-03-03 10:00'), 'endDate' => new DateTime('2031-03-05 12:00')]);
    $session->setScenario(Session::SCENARIO_LIVE);
    $session->setAttributesFromRequest(['frequencyData' => ['type' => 'daily', 'daily' => ['repeatCount' => 7, 'repeatEnd' => ['type' => 'after', 'count' => 4]]]]);
    $session->setScenario(Session::SCENARIO_DEFAULT);
    $session->setIsFresh(true);
    $save($session);

    return Session::find()->ownerId($event->id)->siteId($siteId)->status(null)->orderBy(['startDate' => SORT_ASC])->ids();
};
// Edits a session as its form does. Returns whether it saved, its errors, and the exception where there is one.
$edit = static function(int $id, string $range, int $startOffset, int $endOffset, array $attributes = []) use ($app, $find): array {
    $session = $find($id);
    $session->setScenario(Session::SCENARIO_LIVE);
    $session->setAttributesFromRequest(['occurrenceRange' => ['type' => $range, 'startDateOffset' => $startOffset, 'endDateOffset' => $endOffset]]);
    $session->startDate = (clone $session->startDate)->modify("$startOffset seconds");
    $session->endDate = (clone $session->endDate)->modify("$endOffset seconds");

    foreach ($attributes as $name => $value) {
        $session->$name = $value;
    }

    try {
        return [$app->getElements()->saveElement($session), $session->getErrors(), null];
    } catch (Throwable $e) {
        return [false, $session->getErrors(), $e::class . ': ' . $e->getMessage()];
    }
};
$dates = static fn(array $ids): array => array_map(static function(int $id) use ($find): string {
    $session = $find($id);

    return $session->startDate->format('m-d H:i') . ' to ' . $session->endDate->format('m-d H:i');
}, $ids);

$twoDays = 2 * 86400;
$transaction = $app->db->beginTransaction();

try {
    $app->getUser()->setIdentity(User::find()->admin()->one());

    // The second session only runs for one day, so it can't end two days earlier
    $ids = $series();
    $result = $edit($ids[1], 'single', 0, -$twoDays);
    $check($result[0], 'One occurrence can be shortened: ' . json_encode($result));
    $before = $dates($ids);
    $title = $find($ids[1])->title;

    foreach (['all' => $ids[2], 'future' => $ids[0]] as $range => $id) {
        [$saved, $errors, $exception] = $edit($id, $range, 0, -$twoDays);
        $check($exception === null, "A refused change to \"$range\" isn't an exception: $exception");
        $check(!$saved, "The change to \"$range\" is refused.");
        $check(array_keys($errors) === ['occurrenceRange.type'], 'The error is on the range field: ' . json_encode($errors));
        $check(count($errors['occurrenceRange.type']) === 1 && str_contains($errors['occurrenceRange.type'][0], $title), "The error names the occurrence, $title: " . json_encode($errors, JSON_UNESCAPED_UNICODE));
        $check($dates($ids) === $before, 'Nothing is saved: ' . json_encode($dates($ids)));
    }

    // A range that leaves it out still saves
    $result = $edit($ids[2], 'future', 0, -$twoDays);
    $check($result === [true, [], null], 'A range without that occurrence saves: ' . json_encode($result));
    $check($dates($ids) === ['03-03 10:00 to 03-05 12:00', '03-10 10:00 to 03-10 12:00', '03-17 10:00 to 03-17 12:00', '03-24 10:00 to 03-24 12:00'], 'Only the later occurrences are shortened: ' . json_encode($dates($ids)));

    // A change every occurrence can take
    $ids = $series();
    $result = $edit($ids[2], 'all', 0, -$twoDays);
    $check($result === [true, [], null], 'A change that suits every occurrence saves: ' . json_encode($result));
    $check($dates($ids) === ['03-03 10:00 to 03-03 12:00', '03-10 10:00 to 03-10 12:00', '03-17 10:00 to 03-17 12:00', '03-24 10:00 to 03-24 12:00'], 'Every occurrence is shortened: ' . json_encode($dates($ids)));

    // The edited session's own error comes first, on its own field
    [$saved, $errors, $exception] = $edit($ids[0], 'all', 0, -$twoDays);
    $check(!$saved && $exception === null && isset($errors['endDate']) && !isset($errors['occurrenceRange.type']), 'The edited session keeps its own errors: ' . json_encode([$errors, $exception]));

    // Any other rule an occurrence breaks is reported the same way, whatever was changed
    $blocked = $ids[3];
    $handler = static function(YiiEvent $e) use ($blocked): void {
        if ($e->sender->id === $blocked) {
            $e->sender->addError('capacity', 'This one is locked.');
        }
    };
    YiiEvent::on(Session::class, Element::EVENT_AFTER_VALIDATE, $handler);

    try {
        [$saved, $errors, $exception] = $edit($ids[0], 'all', 0, 0, ['capacity' => 12]);
    } finally {
        YiiEvent::off(Session::class, Element::EVENT_AFTER_VALIDATE, $handler);
    }

    $check(!$saved && $exception === null && str_contains($errors['occurrenceRange.type'][0] ?? '', 'This one is locked.'), 'Another refusal is reported on the form too: ' . json_encode([$saved, $errors, $exception]));
    $check($find($ids[0])->capacity === null, 'The edited session isn’t saved either.');

    // A custom range needs its dates. Only a live session has a rule for that, and disabled ones aren't validated as live.
    $blankRanges = [
        'posted' => fn(Session $session) => $session->setAttributesFromRequest(['occurrenceRange' => ['type' => 'custom', 'startDate' => ['date' => ''], 'endDate' => ['date' => '']]]),
        'set in PHP' => fn(Session $session) => $session->occurrenceRange = new OccurrenceRange(['type' => OccurrenceRange::TYPE_CUSTOM]),
    ];

    foreach ($blankRanges as $label => $setRange) {
        foreach (['validated' => fn(Session $session) => $session->validate(), 'saved' => fn(Session $session) => $app->getElements()->saveElement($session)] as $action => $run) {
            $session = $find($ids[0]);
            $session->setScenario(Session::SCENARIO_LIVE);
            $setRange($session);
            $session->setScenario(Session::SCENARIO_DEFAULT);
            $session->enabled = false;
            $session->capacity = 12;

            try {
                $result = json_encode([$run($session), array_keys($session->getErrors())]);
            } catch (Throwable $e) {
                $result = $e::class . ': ' . $e->getMessage();
            }

            $check($result === '[false,["occurrenceRange.startDate","occurrenceRange.endDate"]]', "A blank custom range that's $label asks for its dates when a disabled session is $action: $result");
        }
    }

    $check($find($ids[0])->enabled && $find($ids[0])->capacity === null, 'Nothing is saved for a blank range.');

    // A range that's used again only reports the occurrence in the way this time
    $ids = $series();
    $edit($ids[1], 'single', 0, -$twoDays);
    $range = new OccurrenceRange(['type' => OccurrenceRange::TYPE_ALL, 'endDateOffset' => -$twoDays]);
    $check(!$range->validateSessions($find($ids[0])) && str_contains($range->getFirstError('type'), $find($ids[1])->title), 'The short occurrence is in the way: ' . $range->getFirstError('type'));
    $edit($ids[1], 'single', 0, $twoDays);
    $edit($ids[2], 'single', 0, -$twoDays);
    $check(!$range->validateSessions($find($ids[0])) && str_contains($range->getFirstError('type'), $find($ids[2])->title), 'Then another one is: ' . $range->getFirstError('type'));

    // Another occurrence has a note that's longer than the field now allows
    $app->getProjectConfig()->writeYamlAutomatically = false;
    $field = new PlainText(['name' => 'Refusal note', 'handle' => 'refusalNote' . random_int(1000, 9999)]);
    $check($app->getFields()->saveField($field), 'The field saves.');
    $layout = $type->getSessionFieldLayout();
    $tab = new FieldLayoutTab(['name' => 'Refusals', 'layout' => $layout]);
    $tab->setElements([new CustomField($field)]);
    $layout->setTabs([...$layout->getTabs(), $tab]);
    $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The event type saves.');

    $ids = $series();
    $noted = $find($ids[1]);
    $noted->setFieldValue($field->handle, 'This note is too long');
    $save($noted);
    // Lower the limit. Sessions share their layout, which keeps its own copy of the field.
    $find($ids[1])->getFieldLayout()->getFieldByHandle($field->handle)->charLimit = 5;
    $check(!$find($ids[1])->validate(), 'The note is too long now.');

    // An event draft shares its sessions with the live event until they're changed. Changing them there copies them, and
    // Craft allows a copy to keep a value like that.
    $event = Event::find()->id($noted->getOwnerId())->siteId($siteId)->status(null)->one();
    $draft = $app->getDrafts()->createDraft($event, $app->getUser()->getId());
    $drafted = $app->getElements()->duplicateElement($find($ids[0]), ['canonicalId' => $ids[0], 'primaryOwner' => $draft, 'owner' => $draft, 'occurrenceRange' => null]);
    Db::delete(Table::ELEMENTS_OWNERS, ['elementId' => $ids[0], 'ownerId' => $draft->id]);
    $drafted = Session::find()->id($drafted->id)->ownerId($draft->id)->siteId($siteId)->drafts(null)->status(null)->one();
    $drafted->setScenario(Session::SCENARIO_LIVE);
    $drafted->setAttributesFromRequest(['occurrenceRange' => ['type' => 'all']]);
    $drafted->capacity = 9;

    try {
        $result = json_encode([$app->getElements()->saveElement($drafted), $drafted->getErrors()], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        $result = $e::class . ': ' . $e->getMessage();
    }

    $check($result === '[true,[]]', "A change to an event draft's shared sessions isn't refused for a value they keep: $result");
    $capacities = Session::find()->ownerId($draft->id)->siteId($siteId)->drafts(null)->status(null)->collect()->map(fn(Session $session) => $session->capacity)->all();
    $check($capacities === [9, 9, 9, 9], 'Every session in the draft gets the change: ' . json_encode($capacities));
    $check($find($ids[1])->capacity === null, 'The live sessions are left alone.');

    // On the live event, saving the occurrence itself would be refused
    [$saved, $errors, $exception] = $edit($ids[0], 'all', 0, 0, ['capacity' => 12]);
    $check(!$saved && $exception === null && str_contains($errors['occurrenceRange.type'][0] ?? '', $field->name), 'An occurrence’s own content is checked on the live event: ' . json_encode([$saved, $errors, $exception], JSON_UNESCAPED_UNICODE));

    // Changing the note itself replaces the one that's too long
    $session = $find($ids[0]);
    $session->setScenario(Session::SCENARIO_LIVE);
    $session->setAttributesFromRequest(['occurrenceRange' => ['type' => 'all']]);
    $session->setFieldValue($field->handle, 'Short');
    $check($app->getElements()->saveElement($session), 'A field that’s copied to the others isn’t held back by their old values: ' . json_encode($session->getErrors(), JSON_UNESCAPED_UNICODE));
    $check($find($ids[1])->getFieldValue($field->handle) === 'Short', 'The other occurrence gets the new note.');

    // Matrix entries stay with their own session, so an occurrence's own are checked even when the edited session's changed
    $entryType = new EntryType(['name' => 'Refusal item', 'handle' => 'refusalItem' . random_int(1000, 9999), 'hasTitleField' => false, 'titleFormat' => 'Item']);
    $layout = new FieldLayout(['type' => Entry::class]);
    $layout->setTabs([['name' => 'Content', 'elements' => [new CustomField($app->getFields()->getFieldByHandle($field->handle))]]]);
    $entryType->setFieldLayout($layout);
    $check($app->getEntries()->saveEntryType($entryType), 'The entry type saves: ' . json_encode($entryType->getErrors()));
    $matrix = new Matrix(['name' => 'Refusal programme', 'handle' => 'refusalProgramme' . random_int(1000, 9999), 'viewMode' => Matrix::VIEW_MODE_BLOCKS, 'entryTypes' => [$entryType]]);
    $check($app->getFields()->saveField($matrix), 'The Matrix field saves.');
    $layout = $type->getSessionFieldLayout();
    $tab = new FieldLayoutTab(['name' => 'Refusal entries', 'layout' => $layout]);
    $tab->setElements([new CustomField($matrix)]);
    $layout->setTabs([...$layout->getTabs(), $tab]);
    $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The event type saves with the Matrix field.');

    $entries = static fn(string $note): array => ['entries' => ['new1' => ['type' => $entryType->handle, 'enabled' => true, 'fields' => [$field->handle => $note]]], 'sortOrder' => ['new1']];
    $ids = $series();

    foreach ($ids as $i => $id) {
        $session = $find($id);
        $session->setFieldValue($matrix->handle, $entries($i === 1 ? 'This entry is too long' : 'Fine'));
        $save($session);
    }

    $editEntries = static function() use ($app, $find, $ids, $matrix, $entries): string {
        $session = $find($ids[0]);
        $session->setScenario(Session::SCENARIO_LIVE);
        $session->setAttributesFromRequest(['occurrenceRange' => ['type' => 'all']]);
        $session->capacity = 14;
        $session->setFieldValue($matrix->handle, $entries('New'));

        try {
            return json_encode([$app->getElements()->saveElement($session), $session->getErrors()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (Throwable $e) {
            return $e::class . ': ' . $e->getMessage();
        }
    };

    $entryLayout = $find($ids[1])->getFieldValue($matrix->handle)->status(null)->one()->getFieldLayout();
    $entryLayout->getFieldByHandle($field->handle)->charLimit = 5;
    $check(!$find($ids[1])->validate(), 'The entry is too long now.');
    $result = $editEntries();
    $check(str_starts_with($result, '[false,{"occurrenceRange.type":["Couldn’t change “' . $find($ids[1])->title), "An occurrence that keeps its own entries has them checked: $result");
    $check($find($ids[0])->capacity === null, 'Nothing is saved when an occurrence’s entries are in the way.');

    $entryLayout->getFieldByHandle($field->handle)->charLimit = null;
    $result = $editEntries();
    $check($result === '[true,[]]', "It saves once the entries are fine: $result");
    $check(array_map(static fn(int $id) => $find($id)->capacity, $ids) === [14, 14, 14, 14], 'Every occurrence gets the change.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks occurrence range refusal checks on PHP " . PHP_VERSION . ".\n";
