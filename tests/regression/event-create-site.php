<?php

use craft\elements\User;
use verbb\events\Events;
use verbb\events\controllers\EventsController;
use verbb\events\elements\Event;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;
use yii\web\ForbiddenHttpException;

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
$_SERVER['REQUEST_URI'] = '/' . (getenv('VERBB_TEST_CP_TRIGGER') ?: 'admin') . '/actions/events/events/create';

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

$admin = User::find()->admin()->status(null)->one();
$staff = User::find()->id($userId)->status(null)->one();
$check($admin !== null, 'An admin user is required.');
$check($staff !== null && !$staff->admin, 'Use a non-admin CP user.');
$app->projectConfig->writeYamlAutomatically = false;

// Runs the "New event" action as the CP index menu does, and returns the created event (or the exception).
$create = static function(string $typeHandle, int $siteId) use ($app): Event|Throwable {
    $app->controller = null;
    $app->request->setQueryParams([]);
    $app->request->setBodyParams([
        $app->request->csrfParam => $app->request->getCsrfToken(),
        'eventType' => $typeHandle,
        'siteId' => $siteId,
    ]);

    try {
        $data = (new EventsController('events', Events::$plugin))->runAction('create')?->data ?? [];
    } catch (Throwable $e) {
        return $e;
    }

    // The response names the site the draft was created in.
    $id = $data['event']['id'] ?? null;
    $siteId = $data['event']['siteId'] ?? null;

    return ($id && $siteId ? Event::find()->id($id)->siteId($siteId)->drafts(null)->status(null)->one() : null) ?? new RuntimeException('No event created: ' . json_encode(array_keys($data)) . json_encode($data['event'] ?? null));
};

$transaction = $app->db->beginTransaction();

try {
    $types = Events::$plugin->getEventTypes();
    $otherOnly = new EventType(['name' => 'Create site regression', 'handle' => 'createSiteRegression']);
    $otherOnly->setSiteSettings([$otherSite->id => new EventTypeSite(['siteId' => $otherSite->id, 'hasUrls' => false])]);
    $check($types->saveEventType($otherOnly), 'An event type can be saved for a non-primary site only.');

    $both = new EventType(['name' => 'Create site regression both', 'handle' => 'createSiteRegressionBoth']);
    $both->setSiteSettings([
        $primarySite->id => new EventTypeSite(['siteId' => $primarySite->id, 'hasUrls' => false]),
        $otherSite->id => new EventTypeSite(['siteId' => $otherSite->id, 'hasUrls' => false]),
    ]);
    $check($types->saveEventType($both), 'An event type can be saved for both sites.');

    $app->user->setIdentity($admin);

    // The index's site menu is on the primary site, but the type isn't enabled there.
    $result = $create($otherOnly->handle, $primarySite->id);
    $check($result instanceof Event, 'Creating an event for a type that isn’t on the selected site doesn’t fail (got ' . ($result instanceof Throwable ? $result::class . ': ' . $result->getMessage() : '') . ').');
    $check($result->siteId === $otherSite->id && $result->getIsDraft(), 'The new event draft is created on a site the type is enabled for.');

    // Controls: the selected site is used when the type supports it.
    $result = $create($otherOnly->handle, $otherSite->id);
    $check($result instanceof Event && $result->siteId === $otherSite->id, 'The selected site is used when the type is enabled for it.');
    $result = $create($both->handle, $primarySite->id);
    $check($result instanceof Event && $result->siteId === $primarySite->id, 'The primary site is used for a type enabled for it.');
    $result = $create($both->handle, $otherSite->id);
    $check($result instanceof Event && $result->siteId === $otherSite->id, 'The other site is used for a type enabled for it.');

    // A user who can create events of the type, but can only edit a site the type isn't on, is refused.
    $app->userPermissions->saveUserPermissions($staff->id, [
        'accessCp', 'accessPlugin-events', 'editSite:' . $primarySite->uid,
        'events-viewEvents:' . $otherOnly->uid, 'events-editEvents:' . $otherOnly->uid, 'events-createEvents:' . $otherOnly->uid,
    ]);
    $app->user->setIdentity(User::find()->id($staff->id)->status(null)->one());
    $result = $create($otherOnly->handle, $primarySite->id);
    $check($result instanceof ForbiddenHttpException, 'A user who can’t edit any of the type’s sites is refused (got ' . ($result instanceof Throwable ? $result::class : 'an event') . ').');

    echo "Passed $checks event creation site checks on PHP " . PHP_VERSION . ".\n";
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}
