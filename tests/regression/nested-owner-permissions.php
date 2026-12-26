<?php

use craft\base\NestedElementInterface;
use craft\elements\User;
use craft\events\AuthorizationCheckEvent;
use craft\services\Elements;
use craft\services\UserPermissions;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;

// Craft 5.12.8 refuses to save or delete a session or ticket type for someone who can't also save the event. The
// permission checks have to agree, so the control panel doesn't offer what will be refused. Earlier versions go by the
// session and ticket type permissions alone.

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
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/' . (getenv('VERBB_TEST_CP_TRIGGER') ?: 'admin');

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
$check($user !== null && !$user->admin, 'Use a non-admin user.');
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_keys($type->getSiteSettings())[0];
$app->sites->setCurrentSite($siteId);
$app->request->setIsCpRequest(true);
$app->user->setIdentity($user);
$elements = $app->elements;
$required = version_compare($app->getVersion(), '5.12.8', '>=');

$save = static function($element) use ($elements): void {
    if (!$elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$allow = static function(array $permissions) use ($app, $user, $type, $siteId): void {
    $names = array_map(static fn(string $name): string => "events-$name:$type->uid", ['viewEvents', 'viewSessions', 'viewTicketTypes', ...$permissions]);
    $app->userPermissions->saveUserPermissions($user->id, ['accessCp', 'accessPlugin-events', 'editSite:' . $app->sites->getSiteById($siteId)->uid, ...$names]);
};
$config = static fn(string $class): array => $class === Session::class
    ? ['startDate' => new DateTime('+10 days'), 'endDate' => new DateTime('+11 days')]
    : ['title' => 'Adult', 'price' => 25, 'capacity' => 20];
$make = static fn(string $class, Event $owner) => new $class(['primaryOwner' => $owner, 'owner' => $owner, 'siteId' => $siteId] + $config($class));
$load = static fn(string $class, int $id, ?int $ownerId = null) => $class::find()->id($id)->ownerId($ownerId)->siteId($siteId)->status(null)->drafts(null)->one();

// What Craft itself allows from 5.12.8. Earlier versions have no such methods.
$agrees = static function(NestedElementInterface $element, string $where) use ($elements, $user, $required, $check): void {
    if (!$required) {
        return;
    }

    $canSave = $elements->canSave($element, $user);
    $check($canSave === $elements->canSaveCanonical($element, $user), "$where: Save is offered only when Craft accepts it.");

    if (!$element->getIsDraft() && $element->getIsCanonical()) {
        $check($canSave === $elements->canSaveWithOwners($element, $user), "$where: Craft agrees about saving the element itself.");

        if ($element->getOwnerId() === $element->getPrimaryOwnerId() && $elements->canDelete($element, $user)) {
            $check($elements->canSaveCanonical($element, $user), "$where: Delete is offered only when Craft accepts it.");
        }
    }
};

$transaction = $app->db->beginTransaction();

try {
    $live = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Owner permission regression', 'postDate' => new DateTime('-1 day')]);
    $save($live);
    $new = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Owner permission draft']);
    $check($app->drafts->saveElementAsDraft($new, $user->id, null, null, false), 'A new event draft is created.');

    foreach ([Session::class => 'Sessions', TicketType::class => 'TicketTypes'] as $class => $suffix) {
        $saved = $make($class, $live);
        $save($saved);
        $inNew = $make($class, $new);
        $save($inNew);
        $unpublished = $make($class, $live);
        $check($app->drafts->saveElementAsDraft($unpublished, $user->id + 1, null, null, false), "An unpublished draft is created ($suffix).");
        $canCreate = "canCreate$suffix";
        $all = ["create$suffix", "edit$suffix", "delete$suffix"];

        // Without Edit events
        $allow($all);
        $element = $load($class, $saved->id);
        $check($elements->canView($element, $user), "$suffix can still be viewed without Edit events.");
        $check($elements->canSave($element, $user) === !$required, "$suffix of a live event can be saved without Edit events only before Craft 5.12.8.");
        $check($elements->canDelete($element, $user) === !$required, "$suffix of a live event can be deleted without Edit events only before Craft 5.12.8.");
        $check($elements->canDuplicate($element, $user) === !$required, "$suffix of a live event can be duplicated without Edit events only before Craft 5.12.8.");
        $check($elements->canDuplicateAsDraft($element, $user) === !$required, "$suffix of a live event can be duplicated as a draft without Edit events only before Craft 5.12.8.");
        $check($elements->canSave($make($class, $live), $user) === !$required, "$suffix can be started on a live event without Edit events only before Craft 5.12.8.");
        $check($live->$canCreate() === !$required, "Creating $suffix on a live event is offered without Edit events only before Craft 5.12.8.");
        $agrees($element, "$suffix, no Edit events");
        $agrees($load($class, $unpublished->id), "Unpublished $suffix, no Edit events");
        $check($elements->canDelete($load($class, $unpublished->id), $user), "An unpublished draft can still be discarded ($suffix).");

        // An event that hasn't been created yet belongs to no live event
        $element = $load($class, $inNew->id);
        $check($elements->canSave($element, $user), "$suffix of a new event can be saved without Edit events.");
        $check($elements->canDelete($element, $user), "$suffix of a new event can be deleted without Edit events.");
        $check($new->$canCreate(), "Creating $suffix on a new event is offered without Edit events.");
        $agrees($element, "$suffix of a new event");

        // With Edit events
        $allow(['editEvents', ...$all]);
        $element = $load($class, $saved->id);

        foreach (['canSave', 'canDelete', 'canDuplicate', 'canDuplicateAsDraft'] as $method) {
            $check($elements->$method($element, $user), "$method works with Edit events ($suffix).");
        }

        $check($live->$canCreate(), "Creating $suffix is offered with Edit events.");
        $agrees($element, "$suffix, Edit events");

        // Craft asks for permission to save what's deleted
        $allow(['editEvents', "delete$suffix"]);
        $element = $load($class, $saved->id);
        $check(!$elements->canSave($element, $user), "$suffix still need their own edit permission.");
        $check($elements->canDelete($element, $user) === !$required, "$suffix can be deleted without their own edit permission only before Craft 5.12.8.");
        $agrees($element, "$suffix, delete only");

        // A module can answer for the edit permission, as Craft goes by its answer too
        $authorize = static function(AuthorizationCheckEvent $event) use ($class): void {
            if ($event->element instanceof $class) {
                $event->authorized = true;
            }
        };
        yii\base\Event::on(Elements::class, Elements::EVENT_AUTHORIZE_SAVE, $authorize);
        $element = $load($class, $saved->id);
        $check($elements->canSave($element, $user) && $elements->canDelete($element, $user), "A module's save permission counts when deleting $suffix.");
        $agrees($element, "$suffix, authorised by a module");
        yii\base\Event::off(Elements::class, Elements::EVENT_AUTHORIZE_SAVE, $authorize);

        // Edit events isn't enough by itself
        $allow(['editEvents']);
        $element = $load($class, $saved->id);
        $check(!$elements->canSave($element, $user) && !$elements->canDelete($element, $user) && !$live->$canCreate(), "Edit events doesn't give the $suffix permissions.");

        // A draft of the event shares the live event's sessions and ticket types
        $draft = $app->drafts->createDraft(Event::find()->id($live->id)->siteId($siteId)->one(), $user->id, "Shared $suffix");
        $allow($all);
        $element = $load($class, $saved->id, $draft->id);
        $check($element !== null && $element->getOwnerId() === $draft->id && $element->getPrimaryOwnerId() === $live->id, "The draft shares the live event's $suffix.");
        $check($elements->canSave($element, $user) === !$required, "Shared $suffix can be saved without Edit events only before Craft 5.12.8.");
        $agrees($element, "Shared $suffix, no Edit events");
        $allow(['editEvents', ...$all]);
        $element = $load($class, $saved->id, $draft->id);
        $check($elements->canSave($element, $user) && $elements->canDelete($element, $user), "Shared $suffix can be saved and removed with Edit events.");
        $agrees($element, "Shared $suffix, Edit events");
    }

    $contains = static fn(int $id): bool => in_array($id, array_map(static fn(TicketType $ticketType): int => $ticketType->id, Events::$plugin->getTicketTypes()->getEditableTicketTypes()), true);
    $allow(['editTicketTypes']);
    $check($contains($saved->id) === !$required, 'getEditableTicketTypes() leaves out ticket types that Craft would refuse.');
    $allow(['editEvents', 'editTicketTypes']);
    $check($contains($saved->id), 'getEditableTicketTypes() includes ticket types with both permissions.');

    // The permission screen says so where it applies
    $info = [];
    (new UserPermissions())->trigger(UserPermissions::EVENT_REGISTER_PERMISSIONS, $registered = new craft\events\RegisterUserPermissionsEvent());

    foreach ($registered->permissions as $group) {
        $nested = $group['permissions']["events-viewEvents:$type->uid"]['nested'] ?? [];

        foreach (["events-viewSessions:$type->uid", "events-viewTicketTypes:$type->uid"] as $name) {
            isset($nested[$name]) && $info[] = (bool)($nested[$name]['info'] ?? null);
        }
    }

    $check($info === [$required, $required], 'The permission screen mentions Edit events only where Craft asks for it.');
} finally {
    $transaction->rollBack();
}

echo "Passed $checks nested owner permission checks on PHP " . PHP_VERSION . ' and Craft ' . $app->getVersion() . ".\n";
