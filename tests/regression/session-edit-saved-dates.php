<?php

use craft\helpers\Db;
use craft\helpers\StringHelper;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\fieldlayoutelements\SessionStartDateTimeField;

// The session editor's script counts changes from the saved dates. When a save is refused, the session's own page is shown
// again with the posted dates, so the page has to include the saved ones. Needs a disposable application with an event
// type and the America/Los_Angeles system time zone. Fixtures roll back.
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
$_SERVER['REQUEST_URI'] = '/' . (getenv('VERBB_TEST_CP_TRIGGER') ?: 'admin');
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_ACCEPT'] = 'application/json';

require $appPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';

$checks = 0;
$failures = [];
$check = static function(bool $condition, string $message) use (&$checks, &$failures): void {
    $checks++;
    if (!$condition) {
        $failures[] = $message;
    }
};
$require = static function(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$require($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'An explicitly named disposable database is required.');
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$require($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};

$systemTimeZone = $app->getTimeZone();
$require($systemTimeZone === 'America/Los_Angeles', 'The fixtures assume the America/Los_Angeles system time zone, not ' . $systemTimeZone . '.');
// What Craft does for a CP request by a user with a Time Zone preference.
$useTimeZone = static function(string $timeZone) use ($app): void {
    $app->setTimeZone($timeZone);
    $app->getFormatter()->timeZone = $timeZone;
};
$view = $app->getView();
$view->setTemplateMode($view::TEMPLATE_MODE_CP);
// The saved dates in the session's form, or `null` for each one the form already shows
$savedDates = static function(Session $session) use ($view): array {
    $view->startJsBuffer();
    $html = $session->getSidebarHtml(false);
    $view->clearJsBuffer();
    preg_match('/<div id="events-session-pane"[^>]*>/', $html, $pane);

    return array_map(static fn(string $name) => preg_match('/ data-saved-' . $name . '-date="([^"]*)"/', $pane[0] ?? '', $match) ? $match[1] : null, ['start', 'end']);
};
$same = static function(array $expected, Session $session, string $message) use ($check, $savedDates): void {
    $actual = $savedDates($session);
    $check($actual === $expected, $message . ' Expected ' . json_encode($expected) . ', got ' . json_encode($actual) . '.');
};
// A date as the form posts it. A blank date with a time is read as today.
$date = static fn(string $date, string $time, ?string $timeZone = null) => ['date' => $date, 'time' => $time, 'locale' => 'en-US', 'timezone' => $timeZone ?? Craft::$app->getTimeZone()];
// The session as the page shows it after posting these values
$post = static function(int $id, array $values) use ($siteId): Session {
    $session = Session::find()->id($id)->siteId($siteId)->status(null)->drafts(null)->one();
    $session->setAttributesFromRequest($values);
    $session->setScenario(Session::SCENARIO_LIVE);

    return $session;
};
$transaction = $app->db->beginTransaction();

try {
    $event = new Event(['title' => 'Saved dates', 'typeId' => $type->id, 'siteId' => $siteId, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $create = static function(string $start, string $end) use ($event, $siteId, $save): Session {
        $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'groupUid' => StringHelper::UUID(), 'startDate' => new DateTime($start), 'endDate' => new DateTime($end)]);
        $save($session);

        return $session;
    };
    $id = $create('2037-04-06 10:00', '2037-04-06 11:00')->id;
    $end = $date('4/6/2037', '11:00 AM');

    $same([null, null], $post($id, []), 'Opening a session shows the saved dates.');
    $same([null, null], $post($id, ['startDate' => $date('4/6/2037', '10:00 AM'), 'endDate' => $end]), 'Dates posted unchanged are the saved ones.');

    $session = $post($id, ['endDate' => $date('', '11:00 AM')]);
    $check(!$session->validate(), 'A blank end date with a time is refused, as today is before the start.');
    $same([null, '2037-04-06T11:00'], $session, 'The saved end date is given when a blank one was read as today.');
    $check($session->endDate?->format('Y-m-d') === (new DateTime())->format('Y-m-d'), 'The form still shows the posted end date.');

    $same(['2037-04-06T10:00', '2037-04-06T11:00'], $post($id, ['startDate' => $date('4/7/2037', '2:30 PM'), 'endDate' => $date('', '11:00 AM')]), 'Both saved dates are given when both changed.');
    $same([null, '2037-04-06T11:00'], $post($id, ['endDate' => $date('', '')]), 'The saved end date is given when it was cleared with its time.');
    $same(['2037-04-06T10:00', null], $post($id, ['startDate' => $date('', '')]), 'The saved start date is given when it was cleared with its time.');

    $past = $create('2021-11-09 10:00', '2021-11-09 11:00')->id;
    $session = $post($past, ['startDate' => $date('', '10:00 AM')]);
    $check(!$session->validate(), 'A blank start date with a time is refused in the past, as today is after the end.');
    $same(['2021-11-09T10:00', null], $session, 'The saved start date is given when a blank one was read as today.');

    // The form doesn't show seconds, so posting it drops them
    Db::update('{{%events_sessions}}', ['startDate' => '2037-04-06 17:00:45'], ['id' => $id]);
    $same([null, null], $post($id, ['startDate' => $date('4/6/2037', '10:00 AM')]), 'A start date that only lost its seconds hasn’t changed.');
    Db::update('{{%events_sessions}}', ['startDate' => '2037-04-06 17:00:00'], ['id' => $id]);

    // 10:00 to 11:00 on Monday in Los Angeles is 03:00 to 04:00 on Tuesday in Sydney
    $useTimeZone('Australia/Sydney');
    $same([null, null], $post($id, []), 'Opening a session in another time zone shows the saved dates.');
    $session = $post($id, ['startDate' => $date('4/8/2037', '3:00 AM'), 'endDate' => $date('', '4:00 AM')]);
    $same(['2037-04-07T03:00', '2037-04-07T04:00'], $session, 'The saved dates are in the time zone the form shows.');
    $useTimeZone($systemTimeZone);

    // Craft converts dates from the start date's own time zone picker to the editor's time zone
    $startDateField = $post($id, [])->getFieldLayout()?->getFirstElementByType(SessionStartDateTimeField::class);
    $require($startDateField !== null, 'The session field layout must have a start date field.');

    try {
        $startDateField->showTimeZone = true;
        $same(['2037-04-06T10:00', null], $post($id, ['startDate' => $date('4/6/2037', '10:00 AM', 'America/New_York')]), 'The same time in another time zone is a change.');
        $same([null, null], $post($id, ['startDate' => $date('4/6/2037', '1:00 PM', 'America/New_York')]), 'The same moment in another time zone isn’t a change.');
    } finally {
        $startDateField->showTimeZone = false;
    }

    // A session in an event draft has its own dates
    $draft = $app->drafts->createDraft($event);
    $draftSession = $app->elements->duplicateElement($post($id, []), ['canonicalId' => $id, 'primaryOwner' => $draft, 'owner' => $draft, 'startDate' => new DateTime('2037-04-13 10:00'), 'endDate' => new DateTime('2037-04-13 11:00')]);
    $same([null, null], $post($draftSession->id, []), 'Opening a session in an event draft shows its own saved dates.');
    $same([null, '2037-04-13T11:00'], $post($draftSession->id, ['endDate' => $date('', '11:00 AM')]), 'A session in an event draft is given its own saved date.');

    // Without saved dates, there's nothing to count from
    $new = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId]);
    $same([null, null], $new, 'A new session has no dates.');
    $new->setAttributesFromRequest(['startDate' => $date('4/6/2037', '10:00 AM'), 'endDate' => $end]);
    $same(['', ''], $new, 'A new session says that it has no saved dates.');
    $undated = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId]);
    $require($app->drafts->saveElementAsDraft($undated, markAsSaved: false), 'An unpublished session is required.');
    $same([null, null], $post($undated->id, []), 'An unpublished session has no dates.');
    $same(['', null], $post($undated->id, ['startDate' => $date('4/6/2037', '10:00 AM')]), 'An unpublished session says that it has no saved start date.');
} finally {
    $useTimeZone($systemTimeZone);

    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

foreach ($failures as $failure) {
    echo "FAIL $failure\n";
}

if ($failures) {
    echo count($failures) . " of $checks saved session date checks failed on PHP " . PHP_VERSION . ".\n";
    exit(1);
}

echo "Passed $checks saved session date checks on PHP " . PHP_VERSION . ".\n";
