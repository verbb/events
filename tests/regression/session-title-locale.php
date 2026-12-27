<?php

use craft\db\Query;
use craft\db\Table;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// Each site's session titles use that site's date format and month names, whichever site the session is saved on. Needs
// a second site in a language that writes dates differently.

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

$date = new DateTime('2027-03-10 10:00', new DateTimeZone('UTC'));
$format = static fn(string $language, string $width): string => $app->getI18n()->getLocaleById($language)->getFormatter()->asDate($date, $width);
$siteA = $app->sites->getPrimarySite();
$siteB = null;

foreach ($app->sites->getAllSites() as $site) {
    if ($format($site->language, 'short') !== $format($siteA->language, 'short') && $format($site->language, 'php:F') !== $format($siteA->language, 'php:F')) {
        $siteB = $site;
        break;
    }
}

if (!$siteB) {
    echo json_encode(['skipped' => 'A second site with its own date format and month names is required.']), "\n";
    return;
}

$app->projectConfig->writeYamlAutomatically = false;
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$titles = static fn(int $id): array => (new Query())->select(['title', 'siteId'])->from(Table::ELEMENTS_SITES)->where(['elementId' => $id, 'siteId' => [$siteA->id, $siteB->id]])->orderBy('siteId')->indexBy('siteId')->column();
// A new request, before anything has formatted a date
$definition = $app->getComponents()['formatter'];
$newRequest = static fn() => $app->set('formatter', $definition);
$transaction = $app->db->beginTransaction();

try {
    $service = Events::$plugin->getEventTypes();
    $handle = 'titleLocale' . random_int(1000, 9999);
    $type = new EventType(['name' => $handle, 'handle' => $handle, 'sessionTitleFormat' => "{startDate|date('short')} {startDate|date('F')}"]);
    $type->setSiteSettings([
        $siteA->id => new EventTypeSite(['siteId' => $siteA->id, 'hasUrls' => false]),
        $siteB->id => new EventTypeSite(['siteId' => $siteB->id, 'hasUrls' => false]),
    ]);
    $check($service->saveEventType($type), 'The event type can be saved.');
    $typeId = $service->getEventTypeByHandle($handle)->id;
    $expected = static fn($site): string => $format($site->language, 'short') . ' ' . $format($site->language, 'php:F');

    $event = new Event(['title' => 'Workshop', 'typeId' => $typeId, 'siteId' => $siteA->id, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $newRequest();
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteA->id, 'startDate' => clone $date, 'endDate' => (clone $date)->modify('+2 hours')]);
    $save($session);
    $check($titles($session->id)[$siteA->id] === $expected($siteA), 'A new session has the first site’s format there: ' . json_encode($titles($session->id)));
    $check($titles($session->id)[$siteB->id] === $expected($siteB), 'A new session has the second site’s format there: ' . json_encode($titles($session->id)));

    // Rescheduled on each site, the last time by someone whose own dates are in the first site's format
    $formattingLocale = $app->getFormattingLocale();

    foreach ([[$siteA, $formattingLocale], [$siteB, $formattingLocale], [$siteB, $app->getI18n()->getLocaleById($siteA->language)]] as [$site, $userLocale]) {
        $date->modify('+2 months +5 days');
        $app->set('formattingLocale', $userLocale);
        $newRequest();
        // A control panel request has often formatted a date for the user before a session is saved
        $app->getFormatter();
        $moved = Session::find()->id($session->id)->siteId($site->id)->status(null)->one();
        $moved->startDate = clone $date;
        $moved->endDate = (clone $date)->modify('+2 hours');
        $save($moved);
        $check($titles($session->id)[$siteA->id] === $expected($siteA), "Saving on $site->handle keeps the first site’s format there: " . json_encode($titles($session->id)));
        $check($titles($session->id)[$siteB->id] === $expected($siteB), "Saving on $site->handle keeps the second site’s format there: " . json_encode($titles($session->id)));
    }

    $app->set('formattingLocale', $formattingLocale);

    // The default format's date summary, for every session at once
    $type = $service->getEventTypeById($typeId);
    $type->sessionTitleFormat = '{dateSummary}';
    $service->saveEventType($type);
    $summary = static function($site) use ($app, $date): string {
        $formatter = $app->getI18n()->getLocaleById($site->language)->getFormatter();

        return $formatter->asDate($date, 'short') . ' ' . $formatter->asTime($date, 'short');
    };
    $resave = static function() use ($app, $session, $newRequest): void {
        $newRequest();
        $app->elements->resaveElements(Session::find()->id($session->id)->siteId('*')->status(null), false, true);
    };
    $resave();
    $check(str_starts_with($titles($session->id)[$siteA->id], $summary($siteA)), 'The date summary has the first site’s format there: ' . json_encode($titles($session->id)));
    $check(str_starts_with($titles($session->id)[$siteB->id], $summary($siteB)), 'The date summary has the second site’s format there: ' . json_encode($titles($session->id)));

    // A title that was stored in the first site's format is corrected
    $correct = $titles($session->id);
    $app->db->createCommand()->update(Table::ELEMENTS_SITES, ['title' => $correct[$siteA->id]], ['elementId' => $session->id, 'siteId' => $siteB->id])->execute();
    $check($titles($session->id)[$siteB->id] !== $correct[$siteB->id], 'The second site has the first site’s title.');
    $resave();
    $check($titles($session->id) === $correct, 'Saving it again corrects the title: ' . json_encode($titles($session->id)));

    // Saving a session leaves the request's own formatter alone
    $newRequest();
    $formatter = $app->getFormatter();
    $save(Session::find()->id($session->id)->siteId($siteB->id)->status(null)->one());
    $check($app->getFormatter() === $formatter, 'The request keeps its formatter after a session is saved.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks session title locale checks on PHP " . PHP_VERSION . ".\n";
