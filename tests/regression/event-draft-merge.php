<?php

use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\helpers\ElementHelper;
use verbb\events\Events;
use verbb\events\elements\Event;

// Craft merges changes made to a live event into its drafts, for every attribute the draft didn't change itself. That
// relies on the event recording changes to its own columns. Uses every site of the event type.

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

$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0];
$siteIds = array_map('intval', array_keys($type->getSiteSettings()));
$app->getSites()->setCurrentSite($siteIds[0]);
$admin = User::find()->admin()->one();
$utc = new DateTimeZone('UTC');

$load = static fn(int $id, int $siteId): Event => Event::find()->id($id)->drafts(null)->provisionalDrafts(null)->siteId($siteId)->status(null)->one();
$change = static function(int $id, int $siteId, array $values) use ($app, $load): void {
    // Craft compares draft and live changes to the second
    sleep(1);
    $event = $load($id, $siteId);
    Craft::configure($event, $values);

    if (!$app->getElements()->saveElement($event)) {
        throw new RuntimeException(json_encode($event->getErrors()));
    }
};
$values = static fn(Event $event): array => [
    'title' => $event->title,
    'capacity' => $event->capacity,
    'postDate' => (clone $event->postDate)->setTimezone($utc)->format('Y-m-d H:i'),
    'expiryDate' => $event->expiryDate ? (clone $event->expiryDate)->setTimezone($utc)->format('Y-m-d H:i') : null,
];
$tracked = static fn(int $id): array => (new Query())->select(['attribute'])->distinct()->from(Table::CHANGEDATTRIBUTES)->where(['elementId' => $id])->orderBy('attribute')->column();
$date = static fn(string $value): DateTime => new DateTime($value, $utc);

$start = ['title' => 'Merge', 'capacity' => 100, 'postDate' => '2026-12-01 09:00', 'expiryDate' => '2031-01-01 00:00'];
$live = ['capacity' => 50, 'postDate' => $date('2026-12-10 09:00'), 'expiryDate' => $date('2030-12-31 00:00')];

// What the draft changes, what then changes on the live event, and what the live event has once the draft is applied.
$cases = [
    'a draft with a new title only' => [['title' => 'New title'], $live, ['title' => 'New title', 'capacity' => 50, 'postDate' => '2026-12-10 09:00', 'expiryDate' => '2030-12-31 00:00']],
    'live values that were cleared' => [['title' => 'New title'], ['capacity' => null, 'expiryDate' => null], ['title' => 'New title', 'capacity' => null, 'expiryDate' => null] + $start],
    'a draft with its own capacity' => [['capacity' => 75], $live, ['capacity' => 75, 'title' => 'Merge', 'postDate' => '2026-12-10 09:00', 'expiryDate' => '2030-12-31 00:00']],
    'a draft that clears its expiry date' => [['expiryDate' => null], $live, ['expiryDate' => null, 'title' => 'Merge', 'capacity' => 50, 'postDate' => '2026-12-10 09:00']],
    'a draft with no live changes' => [['capacity' => 75, 'postDate' => $date('2026-12-05 09:00')], [], ['capacity' => 75, 'postDate' => '2026-12-05 09:00'] + $start],
];

$transaction = $app->db->beginTransaction();

try {
    $app->getUser()->setIdentity($admin);

    foreach ($cases as $label => [$draftValues, $liveValues, $expected]) {
        foreach ([false, true] as $provisional) {
            // The live event is changed on each site in turn, as its capacity and dates are shared between sites
            foreach ($siteIds as $siteId) {
                $case = "$label" . ($provisional ? ', provisional' : ', named') . ", site $siteId";
                $event = new Event(['typeId' => $type->id, 'siteId' => $siteIds[0]] + ['postDate' => $date($start['postDate']), 'expiryDate' => $date($start['expiryDate'])] + $start);
                $check($app->getElements()->saveElement($event), 'The event saves.');
                $draft = $app->getDrafts()->createDraft($load($event->id, $siteIds[0]), $admin->id, null, null, [], $provisional);
                $change($draft->id, $siteIds[0], $draftValues);

                if ($liveValues) {
                    $change($event->id, $siteId, $liveValues);
                    $check(ElementHelper::isOutdated($load($draft->id, $siteIds[0])), "$case: the draft must be outdated.");
                }

                sleep(1);
                $app->getDrafts()->applyDraft($load($draft->id, $siteIds[0]));

                foreach ($siteIds as $appliedSiteId) {
                    $actual = $values($load($event->id, $appliedSiteId));

                    // Titles are per site, and only the first site's was changed
                    if ($appliedSiteId !== $siteIds[0]) {
                        unset($actual['title'], $expected['title']);
                    }

                    ksort($actual);
                    ksort($expected);
                    $check($actual === $expected, "$case: the applied event on site $appliedSiteId must have " . json_encode($expected) . ', got ' . json_encode($actual) . '.');
                }

                $expected = $cases[$label][2];
            }
        }
    }

    // Saving without changing anything records nothing, so it can't win over a later change.
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteIds[0]] + ['postDate' => $date($start['postDate']), 'expiryDate' => $date($start['expiryDate'])] + $start);
    $app->getElements()->saveElement($event);
    $change($event->id, $siteIds[0], []);
    $check(array_intersect($tracked($event->id), ['capacity', 'postDate', 'expiryDate', 'typeId', 'dateUpdated', 'ticketsCache']) === [], 'An unchanged save must record no changes: ' . json_encode($tracked($event->id)));
    $change($event->id, $siteIds[0], ['capacity' => 10]);
    $check(array_values(array_intersect($tracked($event->id), ['capacity', 'postDate', 'expiryDate', 'typeId', 'dateUpdated', 'ticketsCache'])) === ['capacity'], 'Only the changed column must be recorded: ' . json_encode($tracked($event->id)));
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks event draft merge checks on PHP " . PHP_VERSION . ".\n";
