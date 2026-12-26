<?php

use craft\elements\User;
use craft\helpers\Cp;
use verbb\events\controllers\IcsController;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\Events;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;
use verbb\events\services\Ics;
use yii\web\NotFoundHttpException;

// Calendar links return the event for the site they were made on, whichever site their URL resolves to. Links made before
// they carried a site keep using the site of their URL.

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

$siteA = $app->sites->getPrimarySite();
$siteB = null;

foreach ($app->sites->getAllSites() as $site) {
    if (!$site->primary) {
        $siteB = $site;
        break;
    }
}

if (!$siteB) {
    echo json_encode(['skipped' => 'A second site is required.']), "\n";
    return;
}

$app->projectConfig->writeYamlAutomatically = false;
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$service = Events::$plugin->getEventTypes();
$newType = static function(string $name, array $sites) use ($service, $check): EventType {
    $handle = 'icsSites' . $name . random_int(1000, 9999);
    $eventType = new EventType(['name' => $handle, 'handle' => $handle]);
    $eventType->setSiteSettings(array_combine(array_column($sites, 'id'), array_map(static fn($site) => new EventTypeSite(['siteId' => $site->id, 'hasUrls' => true, 'uriFormat' => "$handle/{slug}", 'template' => 'events/_event']), $sites)));
    $check($service->saveEventType($eventType), "The $name event type can be saved.");

    return $service->getEventTypeByHandle($handle);
};
// Creates an event with a session, titled by site.
$newEvent = static function(string $name, EventType $eventType, array $sites) use ($save): array {
    $event = new Event(['title' => "$name on {$sites[0]->handle}", 'typeId' => $eventType->id, 'siteId' => $sites[0]->id, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $sites[0]->id, 'startDate' => new DateTime('+1 month 10:00'), 'endDate' => new DateTime('+1 month 12:00')]);
    $save($session);

    if (isset($sites[1])) {
        $other = Event::find()->id($event->id)->siteId($sites[1]->id)->status(null)->one();
        $other->title = "$name on {$sites[1]->handle}";
        $save($other);
    }

    return [$event->id, $session->id];
};
$onSite = static fn(string $class, int $id, $site) => $class::find()->id($id)->siteId($site->id)->status(null)->one();

// The actions print the file and end the request, so stop them where the calendar is built and keep its titles.
Events::$plugin->set('ics', new class() extends Ics {
    public ?array $titles = null;

    public function getCalendar(array $events): string
    {
        parent::getCalendar($events);
        $this->titles = array_map(static fn($element) => ($element instanceof Session ? $element->getEvent() : $element)->title, $events);
        sort($this->titles);

        throw new LogicException('Calendar built.');
    }
});
// Follows a link whose URL resolves to `$urlSite`, and returns the titles in the file, or null for a 404.
$follow = static function(string $url, $urlSite) use ($app): ?array {
    parse_str((string)parse_url($url, PHP_URL_QUERY), $params);
    $app->sites->setCurrentSite($urlSite);
    $app->request->setQueryParams($params);
    Events::$plugin->getIcs()->titles = null;

    try {
        (new IcsController('ics', Events::$plugin))->runAction(str_contains($url, 'event-type') ? 'event-type' : 'index');
    } catch (LogicException $e) {
        if ($e->getMessage() !== 'Calendar built.') {
            throw $e;
        }
    } catch (NotFoundHttpException) {
        return null;
    }

    return Events::$plugin->getIcs()->titles;
};
// The same link as it was before links carried a site.
$withoutSite = static fn(string $url): string => preg_replace('/&eventSite=[^&]*/', '', $url);
$transaction = $app->db->beginTransaction();

try {
    $bothType = $newType('Both', [$siteA, $siteB]);
    $onlyBType = $newType('OnlyB', [$siteB]);
    $onlyAType = $newType('OnlyA', [$siteA]);
    [$both, $bothSession] = $newEvent('Both', $bothType, [$siteA, $siteB]);
    [$hidden, $hiddenSession] = $newEvent('Hidden', $bothType, [$siteB, $siteA]);
    [$onlyB, $onlyBSession] = $newEvent('OnlyB', $onlyBType, [$siteB]);
    [$onlyA] = $newEvent('OnlyA', $onlyAType, [$siteA]);
    $hiddenOnA = $onSite(Event::class, $hidden, $siteA);
    $hiddenOnA->setEnabledForSite(false);
    $save($hiddenOnA);

    // Sites that share a host all make links that resolve to the primary site.
    foreach (['Both' => [$both, $bothSession], 'Hidden' => [$hidden, $hiddenSession], 'OnlyB' => [$onlyB, $onlyBSession]] as $name => [$eventId, $sessionId]) {
        foreach ([Event::class => $eventId, Session::class => $sessionId] as $class => $id) {
            $app->sites->setCurrentSite($siteB);
            $url = $onSite($class, $id, $siteB)->getIcsUrl();
            $titles = $follow($url, $siteA);
            $check($titles === ["$name on $siteB->handle"], "A $name link from the second site has that site’s event (" . $class::lowerDisplayName() . '): ' . json_encode($titles));
        }
    }

    $app->sites->setCurrentSite($siteB);
    $bothFeed = $bothType->getIcsUrl();
    $titles = $follow($bothFeed, $siteA);
    $check($titles === ["Both on $siteB->handle", "Hidden on $siteB->handle"], 'An event type feed from the second site has that site’s events: ' . json_encode($titles));
    $app->sites->setCurrentSite($siteB);
    $titles = $follow($onlyBType->getIcsUrl(), $siteA);
    $check($titles === ["OnlyB on $siteB->handle"], 'The feed of an event type that’s only on the second site has its events: ' . json_encode($titles));

    // An event keeps its own site, whichever site the page is on.
    $app->sites->setCurrentSite($siteA);
    $check($follow($onSite(Event::class, $both, $siteB)->getIcsUrl(), $siteA) === ["Both on $siteB->handle"], 'A second-site event linked from the primary site keeps its site.');
    $app->sites->setCurrentSite($siteA);
    $check($follow($onSite(Event::class, $both, $siteA)->getIcsUrl(), $siteA) === ["Both on $siteA->handle"], 'A primary-site link has the primary site’s event.');
    $app->sites->setCurrentSite($siteA);
    $check($follow($bothType->getIcsUrl(), $siteA) === ["Both on $siteA->handle"], 'A primary-site feed has the primary site’s events.');

    // Links saved before they carried a site use the site their URL resolves to.
    $old = $withoutSite($onSite(Event::class, $both, $siteB)->getIcsUrl());
    $check($follow($old, $siteA) === ["Both on $siteA->handle"] && $follow($old, $siteB) === ["Both on $siteB->handle"], 'An event link without a site uses its URL’s site.');
    $check($follow($withoutSite($bothFeed), $siteA) === ["Both on $siteA->handle"], 'A feed link without a site uses its URL’s site.');
    $check($follow("$old&eventSite=missing", $siteA) === ["Both on $siteA->handle"], 'A link with a site that’s gone uses its URL’s site.');

    // Craft adds its own `site` to links made in the control panel, with the site that's selected there. Commerce emails
    // are often sent by an open control panel page, so customers have saved links like these.
    $onlyAFeed = $withoutSite($onlyAType->getIcsUrl());
    $check($follow("$old&site=$siteB->handle", $siteA) === ["Both on $siteA->handle"], 'An event link with only Craft’s `site` uses its URL’s site.');
    $check($follow($withoutSite($bothFeed) . "&site=$siteB->handle", $siteA) === ["Both on $siteA->handle"], 'A feed link with only Craft’s `site` uses its URL’s site.');
    $check($follow("$onlyAFeed&site=$siteB->handle", $siteA) === ["OnlyA on $siteA->handle"], 'A feed link with only Craft’s `site`, for an event type that isn’t on it, keeps its events.');

    // Links made in a control panel request with the second site selected, while an email renders on either site.
    $app->user->setIdentity(User::find()->admin()->one());
    // Craft ignores the selected site in console requests, which Yii takes this process for.
    $app->request->setIsConsoleRequest(false);
    $app->request->setIsCpRequest(true);
    $app->request->setQueryParams(['site' => $siteB->handle]);
    // Craft keeps the selected site for the whole request, and this process has already looked it up.
    (new ReflectionProperty(Cp::class, '_requestedSite'))->setValue(null, null);
    $check(Cp::requestedSite()?->id === $siteB->id, 'The second site is selected in the control panel.');
    $links = [];

    foreach (['a' => $siteA, 'b' => $siteB] as $key => $site) {
        $app->sites->setCurrentSite($site);
        $links[$key] = [$onSite(Event::class, $both, $site)->getIcsUrl(), $bothType->getIcsUrl(), $onlyAType->getIcsUrl()];
    }

    $app->request->setIsCpRequest(false);
    $app->request->setIsConsoleRequest(true);
    $check(count(preg_grep("/[?&]site=$siteB->handle(&|$)/", array_merge(...array_values($links)))) === 6, 'Craft adds the selected site to links made in the control panel: ' . json_encode($links));
    $check(array_map(static fn($url) => $follow($url, $siteA), $links['a']) === [["Both on $siteA->handle"], ["Both on $siteA->handle"], ["OnlyA on $siteA->handle"]], 'Control panel links for the primary site have its events, whichever site is selected.');
    $check(array_map(static fn($url) => $follow($url, $siteA), $links['b']) === [["Both on $siteB->handle"], ["Both on $siteB->handle", "Hidden on $siteB->handle"], ["OnlyA on $siteA->handle"]], 'Control panel links for the second site have its events, and a feed for an event type that isn’t on it keeps its URL’s site.');

    // Links that used to find an event through the primary site still do, such as for a purchased ticket's session.
    $app->sites->setCurrentSite($siteA);
    $check($follow($onSite(Event::class, $hidden, $siteA)->getIcsUrl(), $siteB) === ["Hidden on $siteB->handle"], 'A link from a site where the event is disabled falls back to its URL’s site.');
    $app->sites->setCurrentSite($siteB);
    $check($follow($onlyAType->getIcsUrl(), $siteA) === ["OnlyA on $siteA->handle"], 'A feed linked from a site the event type isn’t on keeps its URL’s site.');
    $hiddenOnB = $onSite(Event::class, $hidden, $siteB);
    $hiddenOnB->setEnabledForSite(false);
    $save($hiddenOnB);
    $check($follow($onSite(Event::class, $hidden, $siteB)->getIcsUrl(), $siteA) === null, 'An event that isn’t live on either site isn’t found.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks calendar link site checks on PHP " . PHP_VERSION . ".\n";
