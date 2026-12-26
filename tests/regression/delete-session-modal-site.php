<?php

use craft\elements\User;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\actions\DeleteSessions;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// "Delete session" on a recurring session's edit page has to look for the session on the site it was opened on, and say so
// when nothing was deleted. Runs the request the modal sends. Needs a second site.

$appPath = getenv('VERBB_TEST_APP');
$userId = getenv('VERBB_TEST_CP_USER_ID');
$database = getenv('VERBB_TEST_DISPOSABLE_DATABASE');

if (!$appPath || !$userId || !$database) {
    throw new RuntimeException('Set VERBB_TEST_APP, VERBB_TEST_CP_USER_ID and VERBB_TEST_DISPOSABLE_DATABASE to a disposable, populated Craft test installation.');
}

$_SERVER['SCRIPT_FILENAME'] = $appPath . '/web/index.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_PORT'] = 80;
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ACCEPT'] = 'application/json';
$_SERVER['REQUEST_URI'] = '/' . (getenv('VERBB_TEST_CP_TRIGGER') ?: 'admin') . '/actions/element-indexes/perform-action';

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
$user = User::find()->id($userId)->one();
$check($user !== null && !$user->admin && $user->can('accessCp'), 'Use a non-admin CP user.');
$primarySite = $app->sites->getPrimarySite();
$otherSite = null;

foreach ($app->sites->getAllSites() as $site) {
    if (!$site->primary) {
        $otherSite = $site;
        break;
    }
}

if (!$otherSite) {
    echo json_encode(['skipped' => 'A second site is required.']), "\n";
    return;
}

$app->projectConfig->writeYamlAutomatically = false;
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
// An event type on the given sites, with a series of three
$build = static function(array $sites) use ($save, $check): array {
    $service = Events::$plugin->getEventTypes();
    $handle = 'modalSite' . random_int(1000, 99999);
    $type = new EventType(['name' => $handle, 'handle' => $handle]);
    $type->setSiteSettings(array_combine(array_column($sites, 'id'), array_map(static fn($site) => new EventTypeSite(['siteId' => $site->id, 'hasUrls' => false]), $sites)));
    $check($service->saveEventType($type), 'The event type can be saved.');
    $type = $service->getEventTypeByHandle($handle);
    $siteId = $sites[0]->id;
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Delete modal', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $ids = [];

    foreach ([1, 2, 3] as $day) {
        $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'groupUid' => $handle, 'startDate' => new DateTime("2031-05-$day 10:00"), 'endDate' => new DateTime("2031-05-$day 12:00")]);
        $save($session);
        $ids[] = $session->id;
    }

    return [$type, $ids];
};
// Gives the user the event type's permissions, and only the given sites.
$allow = static function(EventType $type, array $sites) use ($app, $user): void {
    $permissions = ['accessCp', 'accessPlugin-events'];

    foreach (['viewEvents', 'editEvents', 'deleteEvents', 'viewSessions', 'editSessions', 'deleteSessions'] as $permission) {
        $permissions[] = "events-$permission:$type->uid";
    }

    $app->userPermissions->saveUserPermissions($user->id, array_merge($permissions, array_map(static fn($site) => "editSite:$site->uid", $sites)));
    $app->user->setIdentity(User::find()->id($user->id)->one());
};
// What the modal posts for a session opened on a site, using the site the edit page gave it
$delete = static function(int $sessionId, $site, string $range) use ($app): array {
    $session = Session::find()->id($sessionId)->siteId($site->id)->status(null)->one();
    $view = $app->getView();
    $view->startJsBuffer();
    $session->getActionMenuItems();
    $js = (string)$view->clearJsBuffer(false);
    preg_match('/siteId: (\d+)/', $js, $match);
    $app->controller = null;
    $app->request->setQueryParams([]);
    $app->request->setBodyParams([
        'elementType' => Session::class, 'elementAction' => DeleteSessions::class, 'source' => '*', 'context' => 'index', 'elementIds' => [$sessionId],
        'criteria' => ['id' => $sessionId, 'status' => ''] + ($match ? ['siteId' => $match[1]] : []),
        'viewState' => ['mode' => 'table', 'static' => 1], 'contentAction' => $range,
        $app->request->csrfParam => $app->request->getCsrfToken(),
    ]);
    $response = $app->runAction('element-indexes/perform-action');
    $status = $app->response->getStatusCode();
    $app->response->setStatusCode(200);

    return [$status, $response->data['message'] ?? null];
};
$left = static fn(array $ids): array => array_values(array_intersect($ids, Session::find()->id($ids)->siteId('*')->unique()->status(null)->ids()));
$transaction = $app->db->beginTransaction();

try {
    // Craft lists the permissions once per request, so every event type has to exist first
    [$otherType, $otherIds] = $build([$otherSite]);
    [$limitedType, $limitedIds] = $build([$primarySite, $otherSite]);
    [$bothType, $bothIds] = $build([$primarySite, $otherSite]);

    // An event type that's only on the second site
    [$type, $ids] = [$otherType, $otherIds];
    $allow($type, [$primarySite, $otherSite]);
    $result = $delete($ids[1], $otherSite, 'single');
    $check($left($ids) === [$ids[0], $ids[2]], 'One occurrence is deleted: ' . json_encode([$result, $ids, $left($ids)]));
    $check($result === [200, 'Sessions deleted.'], 'The delete is reported: ' . json_encode($result));
    $result = $delete($ids[0], $otherSite, 'all');
    $check($left($ids) === [] && $result === [200, 'Sessions deleted.'], 'All occurrences are deleted: ' . json_encode([$result, $left($ids)]));

    // Someone who can only edit the second site, with an event type on both
    [$type, $ids] = [$limitedType, $limitedIds];
    $allow($type, [$otherSite]);
    $result = $delete($ids[1], $otherSite, 'future');
    $check($left($ids) === [$ids[0]] && $result === [200, 'Sessions deleted.'], 'This and future occurrences are deleted: ' . json_encode([$result, $ids, $left($ids)]));

    // From the primary site
    [$type, $ids] = [$bothType, $bothIds];
    $allow($type, [$primarySite, $otherSite]);
    $result = $delete($ids[1], $primarySite, 'single');
    $check($left($ids) === [$ids[0], $ids[2]] && $result === [200, 'Sessions deleted.'], 'An occurrence is deleted from the primary site: ' . json_encode([$result, $ids, $left($ids)]));

    // Nothing found, such as a session someone else has just deleted, and a custom range without any sessions
    $action = new DeleteSessions(['contentAction' => 'single']);
    $check(!$action->performAction(Session::find()->id($ids[1])->status(null)), 'Finding no sessions isn’t a success.');
    $check($action->getMessage() === 'Couldn’t delete sessions.', 'Finding no sessions says so: ' . $action->getMessage());
    $action = new DeleteSessions(['contentAction' => 'custom', 'contentActionStartDate' => new DateTime('2032-01-01'), 'contentActionEndDate' => new DateTime('2032-01-02')]);
    $check(!$action->performAction(Session::find()->id($ids[0])->status(null)) && $action->getMessage() === 'Couldn’t delete sessions.', 'A custom range without sessions says so: ' . $action->getMessage());
    $check($left($ids) === [$ids[0], $ids[2]], 'The other sessions are kept.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks delete session site checks on PHP " . PHP_VERSION . ".\n";
