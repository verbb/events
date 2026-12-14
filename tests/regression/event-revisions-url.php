<?php

use craft\helpers\App;
use verbb\events\Events;
use verbb\events\elements\Event;

// An event's "View all revisions" link (`getCpRevisionsUrl()`) must resolve to Craft's revisions screen, as entries'
// does, rather than 404. Runs as a CP request, so the CP URL rules apply.

$appPath = getenv('VERBB_TEST_APP');
$database = getenv('VERBB_TEST_DISPOSABLE_DATABASE');

if (!$appPath || !$database) {
    throw new RuntimeException('Set VERBB_TEST_APP and VERBB_TEST_DISPOSABLE_DATABASE to a disposable, populated Craft installation.');
}

$cpTrigger = getenv('CRAFT_CP_TRIGGER') ?: 'admin';
$_SERVER['SCRIPT_FILENAME'] = $appPath . '/web/index.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_PORT'] = 80;
$_SERVER['REQUEST_URI'] = "/$cpTrigger/dashboard";
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_ACCEPT'] = 'application/json';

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
$check($app->getRequest()->getIsCpRequest(), "The script runs as a CP request (set CRAFT_CP_TRIGGER if the CP trigger isn't “admin”).");
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());

// Resolves a CP URL the way a request for it would be routed. PHP's CLI makes Yii treat requests as console requests,
// which get no URL rules, so that's turned off for the app's request (which decides the rules) and the routed one.
$app->getRequest()->setIsConsoleRequest(false);
$route = static function(string $url) use ($app) {
    $_SERVER['REQUEST_URI'] = parse_url($url, PHP_URL_PATH);
    $request = Craft::createObject(App::webRequestConfig());
    $request->setIsConsoleRequest(false);

    return $app->getUrlManager()->parseRequest($request);
};

// Only the URL matters here, so the event isn't saved.
$event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Revisions route', 'slug' => 'revisions-route']);
$event->id = 4242;
$url = $event->getCpRevisionsUrl();
$check(is_string($url) && str_contains($url, '/revisions'), 'The event has a revisions URL: ' . var_export($url, true));

// The edit URL the revisions URL extends routes to the edit screen (a control for the routing below).
$result = $route($event->getCpEditUrl());
$check(is_array($result) && $result[0] === 'elements/edit' && (int)($result[1]['elementId'] ?? 0) === 4242, 'The edit URL still routes to the edit screen (got ' . json_encode($result) . ').');

$result = $route($url);
$check(is_array($result) && $result[0] === 'elements/revisions', 'The revisions URL routes to Craft’s revisions screen (got ' . json_encode($result) . ' for ' . parse_url($url, PHP_URL_PATH) . ').');
$check((int)($result[1]['elementId'] ?? 0) === 4242, 'The route passes the event’s ID.');

echo "Passed $checks event revisions URL checks on PHP " . PHP_VERSION . ".\n";
