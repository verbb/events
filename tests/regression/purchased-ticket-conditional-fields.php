<?php

use craft\elements\User;
use craft\elements\conditions\TitleConditionRule;
use craft\elements\conditions\users\AdminConditionRule;
use craft\fieldlayoutelements\CustomField;
use craft\fields\PlainText;
use craft\fields\conditions\TextFieldConditionRule;
use craft\models\FieldLayoutTab;
use craft\web\View;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// Conditions on a ticket type's fields say which ticket types have them, such as an age field for Child tickets. A purchased
// ticket's edit page shows every field, so it has to save every field too, whatever those conditions make of the purchased
// ticket. Conditions about the user still apply, and those fields show as read-only.

$appPath = getenv('VERBB_TEST_APP');
$database = getenv('VERBB_TEST_DISPOSABLE_DATABASE');
$userId = (int)getenv('VERBB_TEST_CP_USER_ID');

if (!$appPath || !$database || !$userId) {
    throw new RuntimeException('Set VERBB_TEST_APP, VERBB_TEST_DISPOSABLE_DATABASE and VERBB_TEST_CP_USER_ID (an active, non-admin user) to a disposable, populated Craft installation.');
}

$_SERVER['SCRIPT_FILENAME'] = $appPath . '/web/index.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_PORT'] = 80;
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ACCEPT'] = 'application/json';
$_SERVER['REQUEST_URI'] = '/' . (getenv('VERBB_TEST_CP_TRIGGER') ?: 'admin') . '/actions/events/purchased-tickets/save';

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
$user = $app->users->getUserById($userId);
$check($user !== null && !$user->admin, 'VERBB_TEST_CP_USER_ID is a non-admin user.');

$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$siteId = $app->sites->getPrimarySite()->id;
$app->sites->setCurrentSite($siteId);
// Project config changes stay in memory: this script never ends a request, and the database rows roll back.
$app->projectConfig->writeYamlAutomatically = false;
// The plugin picks its console controllers when PHP runs from the command line, so point it at the web ones.
Events::$plugin->controllerNamespace = 'verbb\\events\\controllers';
$load = static fn(int $id): PurchasedTicket => PurchasedTicket::find()->id($id)->status(null)->one();
$suffix = random_int(1000, 9999);

// Saves the edit page with the given field values, through the controller, and returns the stored values.
$cpSave = static function(PurchasedTicket $purchasedTicket, array $values) use ($app, $load, $suffix): array {
    $fields = [];

    foreach ($values as $name => $value) {
        $fields[$name . $suffix] = $value;
    }

    $app->controller = null;
    $app->request->setQueryParams([]);
    $app->request->setBodyParams([
        $app->request->csrfParam => $app->request->getCsrfToken(),
        'id' => $purchasedTicket->id,
        'enabled' => '1',
        'ticketId' => [$purchasedTicket->ticketId],
        'fields' => $fields,
    ]);
    $app->runAction('events/purchased-tickets/save');
    $stored = $load($purchasedTicket->id);

    return array_map(static fn(string $name) => $stored->getFieldValue($name . $suffix), array_combine(array_keys($values), array_keys($values)));
};
$transaction = $app->db->beginTransaction();

try {
    $app->user->setIdentity(User::find()->admin()->one());
    $fields = [];

    foreach (['age', 'nickname', 'meal', 'diet', 'guardian', 'staffNote'] as $name) {
        $fields[$name] = new PlainText(['name' => ucfirst($name), 'handle' => $name . $suffix]);
        $check($app->fields->saveField($fields[$name]), "The $name field saves.");
    }

    $type = new EventType(['name' => 'Conditional fields', 'handle' => 'conditionalFields' . $suffix]);
    $type->setSiteSettings([$siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false])]);
    $layout = $type->getTicketTypeFieldLayout();
    $elements = array_map(static fn(PlainText $field) => new CustomField($field), $fields);

    // Age is for Child tickets, and Guardian can only be edited for them. Diet is for people whose Meal is Special. Only admins
    // can edit Staff Note.
    $condition = TicketType::createCondition();
    $condition->addConditionRule(new TitleConditionRule(['operator' => '=', 'value' => 'Child']));
    $elements['age']->setElementCondition($condition);
    $elements['guardian']->setElementEditCondition(clone $condition);
    $tab = $layout->getTabs()[0] ?? new FieldLayoutTab(['name' => 'Content', 'layout' => $layout]);
    $tab->setElements([...$tab->getElements(), ...array_values($elements)]);
    $layout->setTabs([$tab]);
    $condition = TicketType::createCondition();
    $condition->fieldLayouts = [$layout];
    $condition->addConditionRule($condition->createConditionRule(['class' => TextFieldConditionRule::class, 'fieldUid' => $elements['meal']->getFieldUid(), 'layoutElementUid' => $elements['meal']->uid, 'operator' => '=', 'value' => 'Special']));
    $elements['diet']->setElementCondition($condition);
    $condition = User::createCondition();
    $condition->addConditionRule(new AdminConditionRule(['value' => true]));
    $elements['staffNote']->setEditCondition($condition);
    $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The event type saves: ' . json_encode($type->getErrors()));

    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Conditional fields']);
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+80 days 10:00'), 'endDate' => new DateTime('+80 days 12:00')]);
    $save($session);
    $child = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Child', 'price' => 5, 'capacity' => 20]);
    $save($child);
    $event->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->status(null)->one();
    $purchased = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $session->id, 'ticketId' => $ticket->id, 'ticketTypeId' => $child->id, 'checkedIn' => false]);
    $purchased->setFieldValues(['age' . $suffix => '16', 'nickname' . $suffix => 'Sam', 'staffNote' . $suffix => 'Paid cash']);
    $save($purchased);
    $check($load($purchased->id)->title !== 'Child', 'The purchased ticket’s own title doesn’t match the Child condition: ' . $load($purchased->id)->title);

    $app->user->setIdentity($user);
    $stored = $cpSave($load($purchased->id), ['age' => '12', 'nickname' => 'Sammy']);
    $check($stored === ['age' => '12', 'nickname' => 'Sammy'], 'An age is saved when its condition is about the ticket type’s title: ' . json_encode($stored));
    $stored = $cpSave($load($purchased->id), ['meal' => 'Vegan', 'diet' => 'No nuts']);
    $check($stored === ['meal' => 'Vegan', 'diet' => 'No nuts'], 'A field that depends on another field is saved whatever the other field says: ' . json_encode($stored));
    $stored = $cpSave($load($purchased->id), ['guardian' => 'Alex']);
    $check($stored === ['guardian' => 'Alex'], 'A field is saved when the condition for editing it is about the ticket type’s title: ' . json_encode($stored));
    $stored = $cpSave($load($purchased->id), ['age' => '']);
    $check($stored === ['age' => null], 'A value can be cleared: ' . json_encode($stored));
    $stored = $cpSave($load($purchased->id), ['nickname' => 'Samuel']);
    $check($stored === ['nickname' => 'Samuel'] && $load($purchased->id)->getFieldValue('diet' . $suffix) === 'No nuts', 'Fields that aren’t posted keep their values.');

    // Staff Note can only be edited by admins, so it shows as read-only for anyone else and isn't saved.
    $render = static function() use ($app, $load, $purchased): string {
        $purchasedTicket = $load($purchased->id);

        return $app->view->renderTemplate('events/purchased-tickets/_edit', ['purchasedTicket' => $purchasedTicket, 'fieldLayout' => $purchasedTicket->getFieldLayout()], View::TEMPLATE_MODE_CP);
    };
    $stored = $cpSave($load($purchased->id), ['staffNote' => 'Changed']);
    $check($stored === ['staffNote' => 'Paid cash'], 'A field the user can’t edit isn’t saved: ' . json_encode($stored));
    $html = $render();
    $check(str_contains($html, "name=\"fields[age$suffix]\"") && str_contains($html, "name=\"fields[diet$suffix]\"") && preg_match('/<input(?=[^>]*name="fields\[guardian' . $suffix . '\]")(?![^>]*disabled)[^>]*>/', $html), 'The edit page has inputs for the conditional fields.');
    $check(str_contains($html, 'Paid cash') && !preg_match('/<input(?=[^>]*name="fields\[staffNote' . $suffix . '\]")(?![^>]*disabled)[^>]*>/', $html), 'A field the user can’t edit shows its value without an input to change it.');

    $app->user->setIdentity(User::find()->admin()->one());
    $stored = $cpSave($load($purchased->id), ['staffNote' => 'Changed']);
    $check($stored === ['staffNote' => 'Changed'], 'An admin can still edit it: ' . json_encode($stored));
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks purchased ticket conditional field checks on PHP " . PHP_VERSION . ".\n";
