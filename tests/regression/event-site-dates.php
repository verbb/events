<?php

use craft\elements\User;
use craft\helpers\StringHelper;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\Events;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// With more than one site, the control panel disables a session for each site rather than globally. An event's dates on a
// site come from the sessions enabled there, as `Event::getSessions()` has them, wherever the dates are used. Needs a second
// site, and skips without one.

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
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$admin = User::find()->admin()->status(null)->one();
$check($admin !== null, 'An admin user is required.');
$app->projectConfig->writeYamlAutomatically = false;
[$siteA, $siteB] = [$app->sites->getPrimarySite(), current(array_filter($app->sites->getAllSites(), static fn($site) => !$site->primary)) ?: null];

if (!$siteB) {
    echo json_encode(['skipped' => 'A second site is required.']), "\n";
    exit;
}

$app->sites->setCurrentSite($siteA);
$year = (int)date('Y') + 5;
[$firstDate, $middleDate, $lastDate] = ["$year-01-10", "$year-02-10", "$year-03-10"];
$transaction = $app->db->beginTransaction();

try {
    $type = new EventType(['name' => 'Site dates', 'handle' => 'siteDates' . strtolower(StringHelper::randomString(8)), 'sessionTitleFormat' => '{startDate|date("Y-m-d")}', 'ticketTitleFormat' => '{type.title}', 'ticketSkuFormat' => '']);
    $type->setSiteSettings([
        $siteA->id => new EventTypeSite(['siteId' => $siteA->id, 'hasUrls' => false]),
        $siteB->id => new EventTypeSite(['siteId' => $siteB->id, 'hasUrls' => false]),
    ]);
    $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The fixture event type can be saved: ' . json_encode($type->getErrors()));

    $create = static function(string $title, array $sessions) use ($save, $siteA, $type): array {
        $event = new Event(['typeId' => $type->id, 'siteId' => $siteA->id, 'title' => $title, 'postDate' => new DateTime('-1 day')]);
        $save($event);
        $ids = [];

        foreach ($sessions as [$date, $allDay]) {
            $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteA->id, 'startDate' => new DateTime("$date 10:00"), 'endDate' => new DateTime("$date 12:00"), 'allDay' => $allDay]);
            $save($session);
            $ids[] = $session->id;
        }

        return [$event->id, $ids];
    };
    // As the control panel saves a session's status on an event type with more than one site
    $disable = static function(int $sessionId, array $siteIds) use ($save, $siteA, $siteB): void {
        $session = Session::find()->id($sessionId)->siteId($siteA->id)->status(null)->one();
        $session->setEnabledForSite([$siteA->id => !in_array($siteA->id, $siteIds), $siteB->id => !in_array($siteB->id, $siteIds)]);
        $save($session);
    };

    [$bothId, $bothSessions] = $create('Off on both', [[$firstDate, false], [$middleDate, false], [$lastDate, false]]);
    [$oneId, $oneSessions] = $create('Off on one', [[$firstDate, false], [$lastDate, false]]);
    [$noneId, $noneSessions] = $create('All off on one', [[$middleDate, false]]);
    [$allDayId, $allDaySessions] = $create('All-day on one', [[$firstDate, true], [$lastDate, false]]);
    $all = [$bothId, $oneId, $noneId, $allDayId];
    $day = static fn($date): ?string => $date?->format('Y-m-d');
    // Every way to get an event's dates: selected on their own, and joined for a filter, a sort or both sites at once
    $checkDates = static function(string $label, array $expected) use ($all, $check, $day, $siteA, $siteB): void {
        foreach ([$siteA->id, $siteB->id] as $index => $siteId) {
            $wanted = array_map(static fn($dates) => $dates[$index], $expected);
            $queries = [
                'a plain query' => Event::find()->siteId($siteId),
                'a query sorted by date' => Event::find()->siteId($siteId)->orderBy(['startDate' => SORT_ASC]),
                'a query for every site' => Event::find()->siteId('*'),
                'a sorted query for every site' => Event::find()->siteId('*')->orderBy(['endDate' => SORT_DESC, 'startDate' => SORT_ASC]),
                'a query with drafts' => Event::find()->siteId($siteId)->drafts(null),
                'a sorted query with revisions' => Event::find()->siteId($siteId)->revisions(null)->orderBy(['startDate' => SORT_ASC]),
            ];

            foreach ($queries as $name => $query) {
                $dates = [];

                foreach ($query->id($all)->status(null)->all() as $event) {
                    if ($event->siteId === $siteId) {
                        $check(!isset($dates[$event->id]), "$label: $name returns each event once per site.");
                        $dates[$event->id] = [$day($event->startDate), $day($event->endDate)];
                        $sessions = $event->getSessions()->map(static fn(Session $session) => $session->startDate->format('Y-m-d'))->sort()->values();
                        $check($dates[$event->id] === [$sessions->first(), $sessions->last()], "$label: $name has the dates of the sessions the event lists on site $siteId.");
                    }
                }

                ksort($dates);
                $check($dates === $wanted, "$label: $name has the right dates on site $siteId: " . json_encode($dates));
            }
        }
    };

    $full = [$firstDate, $lastDate];
    $checkDates('Before', [$bothId => [$full, $full], $oneId => [$full, $full], $noneId => [[$middleDate, $middleDate], [$middleDate, $middleDate]], $allDayId => [$full, $full]]);

    $disable($bothSessions[0], [$siteA->id, $siteB->id]);
    $disable($oneSessions[1], [$siteB->id]);
    $disable($noneSessions[0], [$siteA->id]);
    $disable($allDaySessions[1], [$siteB->id]);
    $check(Session::find()->id($bothSessions[0])->siteId($siteA->id)->status(null)->one()->enabled, 'A session disabled for both sites is still enabled globally.');
    $checkDates('Disabled', [
        $bothId => [[$middleDate, $lastDate], [$middleDate, $lastDate]],
        $oneId => [$full, [$firstDate, $firstDate]],
        $noneId => [[null, null], [$middleDate, $middleDate]],
        $allDayId => [$full, [$firstDate, $firstDate]],
    ]);

    // Filters and sorts use the same dates
    $ids = static fn($query): array => array_map('intval', $query->id($all)->status(null)->ids());
    $check($ids(Event::find()->siteId($siteA->id)->startDate("< $year-02-01")->orderBy(['elements.id' => SORT_ASC])) === [$oneId, $allDayId], 'A session disabled on both sites isn’t matched by start date.');
    $check($ids(Event::find()->siteId($siteB->id)->endDate(">= $year-03-01")->orderBy(['elements.id' => SORT_ASC])) === [$bothId], 'A session disabled on one site isn’t matched by end date there.');
    $check($ids(Event::find()->siteId($siteA->id)->endDate(">= $year-03-01")->orderBy(['elements.id' => SORT_ASC])) === [$bothId, $oneId, $allDayId], 'It’s still matched on the other site.');
    $check((int)Event::find()->siteId($siteB->id)->id($all)->status(null)->endDate(">= $year-03-01")->count() === 1, 'A count uses the same dates.');
    $check($ids(Event::find()->siteId($siteB->id)->orderBy(['startDate' => SORT_DESC, 'elements.id' => SORT_ASC])) === [$bothId, $noneId, $oneId, $allDayId], 'Events are sorted by the sessions enabled on the site.');
    $check($ids(Event::find()->siteId('*')->unique()->endDate(">= $year-03-01")->orderBy(['elements.id' => SORT_ASC])) === [$bothId, $oneId, $allDayId], 'A query for one row per event across sites uses each row’s own dates.');

    // The calendar export of the event
    $icsEvent = static fn(int $eventId, int $siteId) => Event::find()->id($eventId)->siteId($siteId)->one()->getIcsEvent();
    $check($icsEvent($allDayId, $siteB->id)?->isAllDay() === true, 'An event whose only enabled session on the site is all-day exports as all-day.');
    $check($icsEvent($allDayId, $siteA->id)?->isAllDay() === false, 'It’s still timed on the site with the timed session.');
    $check($icsEvent($noneId, $siteA->id) === null, 'An event with no enabled sessions on the site has nothing to export.');

    // Turning them back on restores the dates
    $session = Session::find()->id($bothSessions[0])->siteId($siteA->id)->status(null)->one();
    $session->setEnabledForSite([$siteA->id => true, $siteB->id => true]);
    $save($session);
    $event = Event::find()->id($bothId)->siteId($siteB->id)->one();
    $check($day($event->startDate) === $firstDate, 'Enabling the session again restores the event’s start date.');

    echo "Passed $checks event site date checks on PHP " . PHP_VERSION . ".\n";
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}
