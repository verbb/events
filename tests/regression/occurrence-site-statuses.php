<?php

use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;
use verbb\events\models\OccurrenceRange;

// The status switches for each site apply to every occurrence in the chosen range, whichever site the session is edited
// on. A site whose switch didn't change keeps each occurrence's own status. Needs a second site.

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

$siteId = $app->getSites()->getPrimarySite()->id;
$otherSiteId = null;

foreach ($app->getSites()->getAllSiteIds() as $id) {
    if ($id !== $siteId) {
        $otherSiteId = $id;
        break;
    }
}

if (!$otherSiteId) {
    echo json_encode(['skipped' => 'A second site is required.']), "\n";
    return;
}

$app->projectConfig->writeYamlAutomatically = false;
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
// What the switches show for each of an event's sessions on both sites, such as `['11', '10']`. A session that's off
// overall shows off for every site, whatever its sites' own statuses are.
$statuses = static function(int $eventId) use ($siteId, $otherSiteId): array {
    $rows = (new Query())
        ->select(['s.id', 'es.siteId', 'es.enabled', 'sessionEnabled' => 'e.enabled'])
        ->from(['s' => '{{%events_sessions}}'])
        ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[s.id]]')
        ->innerJoin(['es' => Table::ELEMENTS_SITES], '[[es.elementId]] = [[s.id]]')
        ->innerJoin(['eo' => Table::ELEMENTS_OWNERS], '[[eo.elementId]] = [[s.id]]')
        ->where(['eo.ownerId' => $eventId, 'e.dateDeleted' => null, 'e.revisionId' => null])
        ->orderBy(['s.startDate' => SORT_ASC])
        ->all();
    $statuses = [];

    foreach ($rows as $row) {
        $statuses[$row['id']][(int)$row['siteId']] = (int)($row['sessionEnabled'] && $row['enabled']);
    }

    return array_values(array_map(static fn(array $sites): string => $sites[$siteId] . $sites[$otherSiteId], $statuses));
};
// Saves a session the way its edit form does, with a switch for each site. Turning any on also turns the session on overall.
$edit = static function(Session $session, string $range, bool $primary, bool $other, array $rangeData = []) use ($save, $siteId, $otherSiteId): void {
    $session->setScenario(Session::SCENARIO_LIVE);
    $session->setAttributesFromRequest(['occurrenceRange' => ['type' => $range] + $rangeData]);
    $session->setScenario(Session::SCENARIO_DEFAULT);
    $session->enabled = $primary || $other || $session->enabled;
    $session->setEnabledForSite([$siteId => $primary, $otherSiteId => $other]);
    $save($session);
};
$transaction = $app->db->beginTransaction();

try {
    $app->getUser()->setIdentity(User::find()->admin()->one());
    $service = Events::$plugin->getEventTypes();
    $handle = 'siteStatuses' . random_int(1000, 9999);
    $type = new EventType(['name' => $handle, 'handle' => $handle]);
    $type->setSiteSettings([
        $siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false]),
        $otherSiteId => new EventTypeSite(['siteId' => $otherSiteId, 'hasUrls' => false]),
    ]);
    $check($service->saveEventType($type), 'The event type can be saved.');
    $typeId = $service->getEventTypeByHandle($handle)->id;

    // A daily series of four, on both sites
    $series = static function(string $title) use ($typeId, $siteId, $save, $statuses, $check): array {
        $event = new Event(['typeId' => $typeId, 'siteId' => $siteId, 'title' => $title]);
        $save($event);
        $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('2031-03-01 10:00:00 UTC'), 'endDate' => new DateTime('2031-03-01 12:00:00 UTC')]);
        $session->setScenario(Session::SCENARIO_LIVE);
        $session->setAttributesFromRequest(['frequencyData' => ['type' => 'daily', 'daily' => ['repeatCount' => 1, 'repeatEnd' => ['type' => 'after', 'count' => 4]]]]);
        $session->setScenario(Session::SCENARIO_DEFAULT);
        $session->setIsFresh(true);
        $save($session);
        $check($statuses($event->id) === ['11', '11', '11', '11'], "$title starts on for both sites: " . json_encode($statuses($event->id)));

        return [$event->id, Session::find()->ownerId($event->id)->siteId($siteId)->status(null)->orderBy('startDate')->ids()];
    };
    $load = static fn(int $id, int $site): Session => Session::find()->id($id)->siteId($site)->status(null)->one();

    // Only the site that isn't being edited
    [$eventId, $ids] = $series('Other site');
    $edit($load($ids[1], $siteId), 'all', true, false);
    $check($statuses($eventId) === ['10', '10', '10', '10'], '"All occurrences" turns off the other site: ' . json_encode($statuses($eventId)));
    $edit($load($ids[1], $siteId), 'all', true, true);
    $check($statuses($eventId) === ['11', '11', '11', '11'], '"All occurrences" turns the other site back on: ' . json_encode($statuses($eventId)));
    $edit($load($ids[1], $otherSiteId), 'all', false, true);
    $check($statuses($eventId) === ['01', '01', '01', '01'], '"All occurrences" from the second site turns off the primary one: ' . json_encode($statuses($eventId)));

    // Both sites
    [$eventId, $ids] = $series('Both sites');
    $edit($load($ids[1], $siteId), 'all', false, false);
    $check($statuses($eventId) === ['00', '00', '00', '00'], '"All occurrences" turns off both sites: ' . json_encode($statuses($eventId)));

    // The other ranges
    [$eventId, $ids] = $series('Future');
    $edit($load($ids[1], $siteId), 'future', false, false);
    $check($statuses($eventId) === ['11', '00', '00', '00'], '"This and all future occurrences" leaves earlier ones on: ' . json_encode($statuses($eventId)));
    [$eventId, $ids] = $series('Custom');
    $edit($load($ids[1], $siteId), 'custom', true, false, ['startDate' => ['date' => '2031-03-02', 'timezone' => 'UTC'], 'endDate' => ['date' => '2031-03-04', 'timezone' => 'UTC']]);
    $check($statuses($eventId) === ['11', '10', '10', '11'], 'A custom range only changes the sessions in it: ' . json_encode($statuses($eventId)));
    [$eventId, $ids] = $series('Single');
    $edit($load($ids[1], $siteId), 'single', false, false);
    $check($statuses($eventId) === ['11', '00', '11', '11'], '"This occurrence" leaves the others on: ' . json_encode($statuses($eventId)));

    // A site whose switch didn't change keeps each occurrence's own status
    [$eventId, $ids] = $series('Unchanged site');
    $edit($load($ids[2], $siteId), 'single', true, false);
    $edit($load($ids[0], $siteId), 'all', false, true);
    $check($statuses($eventId) === ['01', '01', '00', '01'], 'Turning off one site keeps the other site’s statuses: ' . json_encode($statuses($eventId)));
    $session = $load($ids[0], $siteId);
    $session->capacity = 5;
    $edit($session, 'all', false, true);
    $check($statuses($eventId) === ['01', '01', '00', '01'], 'Changing something else keeps every status: ' . json_encode($statuses($eventId)));
    $check(array_map('intval', Session::find()->ownerId($eventId)->siteId($siteId)->status(null)->collect()->pluck('capacity')->all()) === [5, 5, 5, 5], 'The other change reaches every occurrence.');

    // Sessions that are off overall while each site's own status is still on, such as one disabled before its event type
    // was added to the second site
    $disable = static function(int ...$ids) use ($load, $siteId, $save): void {
        foreach ($ids as $id) {
            $session = $load($id, $siteId);
            $session->enabled = false;
            $save($session);
        }
    };
    [$eventId, $ids] = $series('Off overall');
    $disable($ids[1]);
    $edit($load($ids[2], $siteId), 'single', true, false);
    $check($statuses($eventId) === ['11', '00', '10', '11'], 'Only the second session is off overall: ' . json_encode($statuses($eventId)));
    $session = $load($ids[1], $siteId);
    $session->capacity = 5;
    $edit($session, 'all', false, false);
    $check($statuses($eventId) === ['11', '00', '10', '11'], 'Changing something else on a session that’s off overall keeps every status: ' . json_encode($statuses($eventId)));

    foreach ([$siteId, $otherSiteId] as $editSiteId) {
        [$eventId, $ids] = $series("Both sites on from site $editSiteId");
        $disable($ids[1], $ids[3]);
        $edit($load($ids[2], $siteId), 'single', true, false);
        $edit($load($ids[1], $editSiteId), 'all', true, true);
        $check($statuses($eventId) === ['11', '11', '11', '11'], "Turning a session on for both sites from site $editSiteId turns them all on: " . json_encode($statuses($eventId)));

        [$eventId, $ids] = $series("One site on from site $editSiteId");
        $disable($ids[1], $ids[3]);
        $edit($load($ids[2], $siteId), 'single', false, true);
        $edit($load($ids[1], $editSiteId), 'all', true, false);
        $check($statuses($eventId) === ['11', '10', '11', '10'], "Turning a session on for one site from site $editSiteId leaves the other site alone: " . json_encode($statuses($eventId)));

        // The edited session is on overall, and another one isn't
        [$eventId, $ids] = $series("Mixed from site $editSiteId");
        $disable($ids[1]);
        $edit($load($ids[0], $editSiteId), 'single', true, false);
        $edit($load($ids[0], $editSiteId), 'all', true, true);
        $check($statuses($eventId) === ['11', '01', '11', '11'], "Turning on one site from site $editSiteId only turns it on for a session that’s off overall: " . json_encode($statuses($eventId)));
    }

    // Turning a session off or on overall, without site statuses
    [$eventId, $ids] = $series('Overall status');
    $edit($load($ids[2], $siteId), 'single', true, false);

    foreach ([[false, ['00', '00', '00', '00']], [true, ['11', '11', '10', '11']]] as [$enabled, $expected]) {
        $session = $load($ids[0], $siteId);
        $session->enabled = $enabled;
        $session->occurrenceRange = new OccurrenceRange(['type' => OccurrenceRange::TYPE_ALL]);
        $save($session);
        $check($statuses($eventId) === $expected, 'The overall status leaves an occurrence that’s off on another site off there: ' . json_encode($statuses($eventId)));
    }

    // Someone who can only edit the primary site, whose form has no switch for the other one
    $editPrimary = static function(Session $session) use ($save, $siteId): void {
        $session->enabled = true;
        $session->setEnabledForSite([$siteId => true]);
        $session->occurrenceRange = new OccurrenceRange(['type' => OccurrenceRange::TYPE_ALL]);
        $save($session);
    };
    [$eventId, $ids] = $series('One switch');
    $disable($ids[1]);
    $edit($load($ids[2], $siteId), 'single', true, false);
    $edit($load($ids[0], $siteId), 'single', false, true);
    $editPrimary($load($ids[0], $siteId));
    $check($statuses($eventId) === ['11', '10', '10', '11'], 'A site without a switch keeps every status: ' . json_encode($statuses($eventId)));

    // In an event draft, whose sessions are copied as they're changed
    $startDraft = static function(int $eventId, int $sessionId) use ($app, $siteId): array {
        $draft = $app->drafts->createDraft(Event::find()->id($eventId)->siteId($siteId)->status(null)->one(), User::find()->admin()->one()->id);
        $shared = Session::find()->id($sessionId)->ownerId($draft->id)->siteId($siteId)->status(null)->drafts(null)->one();
        $copy = $app->elements->duplicateElement($shared, ['canonicalId' => $shared->id, 'primaryOwner' => $draft, 'owner' => $draft]);
        $app->db->createCommand()->delete(Table::ELEMENTS_OWNERS, ['elementId' => $shared->id, 'ownerId' => $draft->id])->execute();

        return [$draft, Session::find()->id($copy->id)->ownerId($draft->id)->siteId($siteId)->status(null)->drafts(null)->one()];
    };
    [$eventId, $ids] = $series('Off overall in a draft');
    $disable($ids[1], $ids[3]);
    [$draft, $copy] = $startDraft($eventId, $ids[1]);
    $edit($copy, 'all', true, false);
    $check($statuses($draft->id) === ['11', '10', '11', '10'], 'In a draft, turning a session on for one site leaves the other site alone: ' . json_encode($statuses($draft->id)));
    $check($statuses($eventId) === ['11', '00', '11', '00'], 'The live sessions keep their statuses: ' . json_encode($statuses($eventId)));

    [$eventId, $ids] = $series('Draft');
    [$draft, $copy] = $startDraft($eventId, $ids[1]);
    $edit($copy, 'all', false, false);
    $check($statuses($draft->id) === ['00', '00', '00', '00'], 'In a draft, "All occurrences" turns off both sites: ' . json_encode($statuses($draft->id)));
    $check($statuses($eventId) === ['11', '11', '11', '11'], 'The live sessions stay on until the draft is applied: ' . json_encode($statuses($eventId)));
    $draft = Event::find()->id($draft->id)->drafts(null)->siteId($siteId)->status(null)->one();
    $draft->setDirtyAttributes(['sessions', 'allSessions']);
    $save($draft);
    $app->drafts->applyDraft($draft);
    $check($statuses($eventId) === ['00', '00', '00', '00'], 'Applying the draft turns off the live sessions on both sites: ' . json_encode($statuses($eventId)));
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks occurrence site status checks on PHP " . PHP_VERSION . ".\n";
