<?php

use craft\elements\User;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;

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
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ACCEPT'] = 'application/json';
$_SERVER['REQUEST_URI'] = '/' . (getenv('VERBB_TEST_CP_TRIGGER') ?: 'admin') . '/actions/elements/apply-draft';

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
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$admin = User::find()->admin()->status(null)->one();
$check($admin !== null, 'An admin user is required.');
$app->user->setIdentity($admin);

// The slideout's "New session": an unpublished draft with start and end dates.
$newDraft = static function(Event $event) use ($app, $admin, $siteId): Session {
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('2027-03-01 10:00:00'), 'endDate' => new DateTime('2027-03-01 12:00:00')]);
    $session->setScenario(Session::SCENARIO_ESSENTIALS);

    if (!$app->drafts->saveElementAsDraft($session, $admin->id, null, null, false)) {
        throw new RuntimeException(json_encode($session->getErrors()));
    }

    return $session;
};
// Run a Craft elements controller action against the draft, as the slideout posts it.
$request = static function(Session $draft, string $action, array $params) use ($app, $siteId): array {
    $app->controller = null;
    $app->request->setQueryParams([]);
    $app->request->setBodyParams($params + [
        $app->request->csrfParam => $app->request->getCsrfToken(),
        'elementId' => $draft->id, 'elementType' => Session::class, 'draftId' => $draft->draftId,
        'siteId' => $siteId, 'ownerId' => $draft->getOwnerId(),
    ]);

    try {
        return ['response' => $app->runAction('elements/' . $action)?->data ?? []];
    } catch (Throwable $e) {
        return ['exception' => get_class($e) . ': ' . $e->getMessage()];
    }
};
$frequencyErrors = static fn(array $errors): array => array_values(array_filter(array_keys($errors), static fn(string $key) => str_starts_with($key, 'frequencyData.')));
$published = static fn(Session $draft): ?Session => Session::find()->id($draft->id)->siteId($siteId)->status(null)->one();
$cases = [
    'a Weekly with no day' => ['type' => 'weekly', 'weekly' => ['repeatCount' => 1, 'repeatDays' => [], 'repeatEnd' => ['type' => 'after', 'count' => 3]]],
    'b Daily until a blank date' => ['type' => 'daily', 'daily' => ['repeatCount' => 1, 'repeatEnd' => ['type' => 'until', 'date' => '']]],
    'c Daily until three years ahead' => ['type' => 'daily', 'daily' => ['repeatCount' => 1, 'repeatEnd' => ['type' => 'until', 'date' => '2030-03-01']]],
    'd Daily every 0 days' => ['type' => 'daily', 'daily' => ['repeatCount' => 0, 'repeatEnd' => ['type' => 'after', 'count' => 3]]],
];
$transaction = $app->db->beginTransaction();

try {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Disabled recurring session', 'postDate' => new DateTime('-1 day')]);
    $save($event);

    foreach ($cases as $label => $frequency) {
        $enabledErrors = null;

        foreach ([true, false] as $enabled) {
            $state = $enabled ? 'enabled' : 'disabled';
            $draft = $newDraft($event);
            $result = $request($draft, 'apply-draft', ['fresh' => 1, 'enabled' => $enabled ? 1 : 0, 'frequencyData' => $frequency]);
            $check(!isset($result['exception']), "$label, $state: creating the session must not throw: " . ($result['exception'] ?? ''));
            $errors = $frequencyErrors($result['response']['errors'] ?? []);
            $check($errors !== [], "$label, $state: the frequency must fail validation: " . json_encode($result['response']));
            $check($published($draft) === null, "$label, $state: the session must not be created.");
            $enabledErrors ??= $errors;
            $check($errors === $enabledErrors, "$label: a disabled session gets the same errors as an enabled one: " . json_encode([$enabledErrors, $errors]));
        }
    }

    // A valid disabled series is still created, disabled, with its occurrences.
    $draft = $newDraft($event);
    $result = $request($draft, 'apply-draft', ['fresh' => 1, 'enabled' => 0, 'frequencyData' => ['type' => 'daily', 'daily' => ['repeatCount' => 1, 'repeatEnd' => ['type' => 'after', 'count' => 3]]]]);
    $check(!isset($result['exception']) && !isset($result['response']['errors']), 'A valid disabled series must be created: ' . json_encode($result));
    $session = $published($draft);
    $check($session !== null && !$session->enabled && $session->groupUid !== null, 'The first session of a valid disabled series is created disabled.');
    $series = Session::find()->groupUid($session->groupUid)->siteId($siteId)->status(null)->all();
    $check(count($series) === 3 && !array_filter($series, static fn(Session $occurrence) => $occurrence->enabled), 'A valid disabled series generates its disabled occurrences: ' . count($series));

    // Draft autosaves keep incomplete recurrence settings.
    $draft = $newDraft($event);
    $result = $request($draft, 'save-draft', ['fresh' => 1, 'enabled' => 0, 'frequencyData' => $cases['b Daily until a blank date']]);
    $check(!isset($result['exception']) && !isset($result['response']['errors']), 'A draft autosave with incomplete recurrence still saves: ' . json_encode($result));

    // A new disabled session saved through PHP gets the same validation.
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'enabled' => false, 'startDate' => new DateTime('2027-04-01 10:00:00'), 'endDate' => new DateTime('2027-04-01 12:00:00')]);
    $session->setAttributesFromRequest(['frequencyData' => $cases['a Weekly with no day']]);
    $check(!$app->elements->saveElement($session) && $frequencyErrors($session->getErrors()) !== [], 'A new disabled session saved in PHP validates its frequency: ' . json_encode($session->getErrors()));

    // A new disabled recurring session without dates can't generate occurrences, so it needs its dates.
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'enabled' => false]);
    $session->setAttributesFromRequest(['frequencyData' => ['type' => 'daily', 'daily' => ['repeatCount' => 1, 'repeatEnd' => ['type' => 'after', 'count' => 3]]]]);

    try {
        $saved = $app->elements->saveElement($session);
    } catch (Throwable $e) {
        $saved = get_class($e) . ': ' . $e->getMessage();
    }

    $check($saved === false && $session->hasErrors('startDate') && $session->hasErrors('endDate'), 'A new disabled recurring session needs its dates: ' . json_encode([$saved, $session->getErrors()]));

    // A disabled session without recurrence still saves without dates.
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'enabled' => false]);
    $check($app->elements->saveElement($session), 'A disabled one-off session still saves without dates: ' . json_encode($session->getErrors()));
} finally {
    $transaction->rollBack();
}

echo "Passed $checks disabled recurring session checks on PHP " . PHP_VERSION . ".\n";
