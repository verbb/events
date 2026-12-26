<?php

use craft\elements\User;
use craft\helpers\ElementHelper;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;

// Craft's element indexes show a user their own unsaved changes, by copying what changed from their provisional draft to
// the live event. The Capacity and Remaining columns must still count the event's disabled sessions.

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
$admin = User::find()->admin()->status(null)->one();
$check($type !== null && $admin !== null, 'An event type and an admin user are required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$app->getUser()->setIdentity($admin);
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$session = static fn(Event $event, int $days, array $attributes = []): Session => new Session([
    'primaryOwner' => $event,
    'owner' => $event,
    'siteId' => $siteId,
    'startDate' => new DateTime("+$days days"),
    'endDate' => new DateTime("+$days days +2 hours"),
    ...$attributes,
]);

// The index row, with the user's unsaved changes loaded as Craft does
$row = static function(Event $event) use ($siteId): Event {
    $rows = Event::find()->id($event->id)->siteId($siteId)->status(null)->all();
    ElementHelper::loadProvisionalChanges($rows);

    return $rows[0];
};
$cells = static fn(Event $row): array => [$row->getAttributeHtml('eventCapacitySummary'), $row->getAttributeHtml('remainingSeats')];
$transaction = $app->db->beginTransaction();

try {
    // Whether each saved session is enabled, then the session with 5 seats that's added without saving the event
    foreach ([
        'one disabled' => [[true, false], true, 2],
        'both enabled' => [[true, true], true, 3],
        'all disabled' => [[false, false], false, 0],
    ] as $label => [$states, $added, $enabledCount]) {
        $event = new Event(['title' => 'Unsaved sessions fixture', 'typeId' => $type->id, 'siteId' => $siteId, 'postDate' => new DateTime('-1 day')]);
        $save($event);

        foreach ($states as $i => $enabled) {
            $save($session($event, $i + 1, ['enabled' => $enabled]));
        }

        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'General', 'price' => 10, 'capacity' => 10]));
        $event->updateTickets();
        $event = Event::find()->id($event->id)->siteId($siteId)->status(null)->one();
        $check($cells($row($event)) === ['20', '20'], "$label: Capacity and Remaining count every session with nothing unsaved.");

        $draft = $app->drafts->createDraft($event, $admin->id, provisional: true);
        $save($session($draft, 9, ['capacity' => 5, 'enabled' => $added]));
        $draft = Event::find()->id($draft->id)->siteId($siteId)->provisionalDrafts()->status(null)->one();
        $draft->setAttributes(['sessions' => '*']);
        $save($draft);

        $edited = $row($event);
        $check($edited->hasProvisionalChanges && $edited->getSessions()->count() === $enabledCount, "$label: the row has the unsaved session, and `getSessions()` still leaves out disabled ones.");
        $check($cells($edited) === ['25', '25'], "$label: Capacity and Remaining include disabled sessions and the unsaved one: " . json_encode($cells($edited)));

        $app->getUser()->setIdentity(null);
        $check($cells($row($event)) === ['20', '20'], "$label: anyone else still sees the live figures.");
        $app->getUser()->setIdentity($admin);
    }

    // Setting an event's sessions in code still keeps just the ones it's given
    $copy = new Event(['typeId' => $type->id, 'siteId' => $siteId]);
    $live = Event::find()->id($event->id)->siteId($siteId)->status(null)->one();
    $copy->setSessions($live->getSessions());
    $check($copy->getSessions(true)->count() === 0 && $live->getSessions(true)->count() === 2, 'Setting `sessions` from another event doesn’t add its disabled sessions.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks unsaved session capacity checks on PHP " . PHP_VERSION . ".\n";
