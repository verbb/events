<?php

use craft\elements\User;
use craft\helpers\StringHelper;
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
$siteId = (int)array_key_first($type->getSiteSettings());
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
    ]));
    $app->user->setIdentity($user);

    // A series of three daily sessions, as recurring session generation groups them.
    $series = static function(string $title) use ($type, $siteId, $save): array {
        $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-1 day')]);
        $save($event);
        $groupUid = StringHelper::UUID();
        $ids = [];

        foreach ([1, 2, 3] as $day) {
            $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'groupUid' => $groupUid, 'startDate' => new DateTime("2027-03-0$day 10:00"), 'endDate' => new DateTime("2027-03-0$day 12:00")]);
            $save($session);
            $ids[] = (int)$session->id;
        }

        return $ids;
    };
    $load = static fn(int $id): Session => Session::find()->id($id)->status(null)->one();
    $values = static fn(array $ids, string $attribute): array => array_map(static fn(int $id) => $load($id)->$attribute, $ids);
    $edit = static function(int $id, array $attributes, OccurrenceRange $range) use ($load, $save): void {
        $session = $load($id);

        foreach ($attributes as $attribute => $value) {
            $session->$attribute = $value;
        }

        $session->occurrenceRange = $range;
        $save($session);
    };

    // "All occurrences" copies Capacity and All Day to every session in the series.
    $ids = $series('Occurrence range attributes (all)');
    $edit($ids[1], ['capacity' => 10], new OccurrenceRange(['type' => OccurrenceRange::TYPE_ALL]));
    $check($values($ids, 'capacity') === [10, 10, 10], 'Capacity set for all occurrences must reach every session: ' . json_encode($values($ids, 'capacity')));
    $edit($ids[1], ['allDay' => true], new OccurrenceRange(['type' => OccurrenceRange::TYPE_ALL]));
    $check($values($ids, 'allDay') === [true, true, true], 'All Day set for all occurrences must reach every session: ' . json_encode($values($ids, 'allDay')));
    $check($values($ids, 'capacity') === [10, 10, 10], 'Changing All Day must leave capacity alone.');

    // Clearing capacity is a change too.
    $edit($ids[0], ['capacity' => null], new OccurrenceRange(['type' => OccurrenceRange::TYPE_ALL]));
    $check($values($ids, 'capacity') === [null, null, null], 'Clearing capacity for all occurrences must reach every session.');

    // Only what changed is copied: a session's own capacity survives an unrelated series-wide edit.
    $edit($ids[2], ['capacity' => 5], new OccurrenceRange(['type' => OccurrenceRange::TYPE_SINGLE]));
    $check($values($ids, 'capacity') === [null, null, 5], 'A single-occurrence edit changes only that session.');
    $edit($ids[0], ['allDay' => false], new OccurrenceRange(['type' => OccurrenceRange::TYPE_ALL]));
    $check($values($ids, 'allDay') === [false, false, false] && $values($ids, 'capacity') === [null, null, 5], 'An All Day change must not copy the edited session’s unchanged capacity.');
    $check(array_map(static fn(int $id) => $load($id)->startDate->format('Y-m-d H:i'), $ids) === ['2027-03-01 10:00', '2027-03-02 10:00', '2027-03-03 10:00'], 'Session dates are unchanged.');

    // "This and future occurrences" leaves earlier sessions alone.
    $ids = $series('Occurrence range attributes (future)');
    $edit($ids[1], ['capacity' => 8, 'allDay' => true], new OccurrenceRange(['type' => OccurrenceRange::TYPE_FUTURE]));
    $check($values($ids, 'capacity') === [null, 8, 8] && $values($ids, 'allDay') === [false, true, true], 'Future occurrences must get the change, earlier ones must not.');

    // A custom date range covers only the sessions inside it, including the edited one when it's in range.
    $ids = $series('Occurrence range attributes (custom)');
    $edit($ids[0], ['capacity' => 20], new OccurrenceRange(['type' => OccurrenceRange::TYPE_CUSTOM, 'startDate' => new DateTime('2027-03-01 00:00'), 'endDate' => new DateTime('2027-03-03 00:00')]));
    $check($values($ids, 'capacity') === [20, 20, null], 'A custom range must change the sessions inside it only: ' . json_encode($values($ids, 'capacity')));

    // The CP session editor posts the edited attributes with the range, either saving the session or applying its
    // provisional draft.
    $ids = $series('Occurrence range attributes (CP save)');
    $result = $request($load($ids[1]), 'save', ['capacity' => '12', 'allDay' => '1', 'occurrenceRange' => ['type' => 'all', 'startDateOffset' => '', 'endDateOffset' => '']]);
    $check(!isset($result['errors']), 'CP save must succeed: ' . json_encode($result['errors'] ?? []));
    $check($values($ids, 'capacity') === [12, 12, 12] && $values($ids, 'allDay') === [true, true, true], 'A CP save for all occurrences must copy Capacity and All Day: ' . json_encode([$values($ids, 'capacity'), $values($ids, 'allDay')]));

    $ids = $series('Occurrence range attributes (CP draft)');
    $result = $request($load($ids[1]), 'save-draft', ['capacity' => '7', 'provisional' => true]);
    $check(!isset($result['errors']), 'Provisional draft must save: ' . json_encode($result['errors'] ?? []));
    $draft = Session::find()->draftOf($ids[1])->provisionalDrafts()->siteId($siteId)->status(null)->one();
    $check($draft !== null, 'Provisional draft must exist.');
    $check($values($ids, 'capacity') === [null, null, null], 'Saving the draft must leave published sessions unchanged.');
    $result = $request($draft, 'apply-draft', ['capacity' => '7', 'occurrenceRange' => ['type' => 'all', 'startDateOffset' => '', 'endDateOffset' => ''], 'draftId' => $draft->draftId, 'provisional' => true]);
    $check(!isset($result['errors']), 'Provisional draft must apply: ' . json_encode($result['errors'] ?? []));
    $check($values($ids, 'capacity') === [7, 7, 7], 'Applying a draft for all occurrences must copy Capacity: ' . json_encode($values($ids, 'capacity')));
} finally {
    $app->user->setIdentity(null);
    $transaction->rollBack();
}

echo "Occurrence range attribute regression checks passed: $checks\n";
