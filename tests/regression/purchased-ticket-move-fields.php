<?php

use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Date;
use craft\fields\Dropdown;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\fields\Users;
use craft\models\EntryType;
use verbb\events\Events;
use verbb\events\controllers\PurchasedTicketsController;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// Moving a purchased ticket to an event of another event type on its edit page must keep the values of the fields that
// both ticket types have. Needs a disposable application. Fixtures roll back.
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
$_SERVER['REQUEST_URI'] = '/' . (getenv('VERBB_TEST_CP_TRIGGER') ?: 'admin') . '/actions/events/purchased-tickets/save';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ACCEPT'] = 'application/json';
require $appPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';
if ($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() !== $database) {
    throw new RuntimeException('An explicitly named disposable database is required.');
}
$app->getRequest()->enableCsrfValidation = false;
$app->user->setIdentity(User::find()->admin()->status(null)->one());
$checks = 0;
$check = static function(bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$siteId = $app->getSites()->getPrimarySite()->id;
$app->sites->setCurrentSite($siteId);
// Project config changes stay in memory: this script never ends a request, and the database rows roll back.
$app->projectConfig->writeYamlAutomatically = false;

$transaction = $app->db->beginTransaction();
try {
    $fields = [];
    foreach (['Name', 'Note', 'Old', 'New', 'Text'] as $name) {
        $fields[$name] = new PlainText(['name' => $name, 'handle' => "moveFields$name", 'charLimit' => $name === 'New' ? 5 : null]);
    }
    $fields['Choice'] = new Dropdown(['name' => 'Choice', 'handle' => 'moveFieldsChoice', 'options' => [['label' => 'Default', 'value' => 'default', 'default' => true], ['label' => 'Other', 'value' => 'other']]]);
    // Fields that store something other than text, including one that has nothing in the element's own content
    $entryType = new EntryType(['name' => 'Move fields', 'handle' => 'moveFieldsEntry', 'hasTitleField' => false]);
    $check($app->entries->saveEntryType($entryType), 'The fixture entry type must save.');
    $rich = [
        'Date' => new Date(['name' => 'Date', 'handle' => 'moveFieldsDate']),
        'Users' => new Users(['name' => 'Users', 'handle' => 'moveFieldsUsers']),
        'Matrix' => new Matrix(['name' => 'Matrix', 'handle' => 'moveFieldsMatrix', 'entryTypes' => [$entryType]]),
    ];
    $fields += $rich;
    foreach ($fields as $field) {
        $check($app->fields->saveField($field), 'The fixture field must save: ' . json_encode($field->getErrors()));
    }

    // Two event types. Each has its own field layout, so the same field has a different place in each.
    $makeType = static function(string $handle, array $elements) use ($check, $siteId): EventType {
        $type = new EventType(['name' => $handle, 'handle' => $handle]);
        $type->setSiteSettings([$siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false])]);
        $tab = $type->getTicketTypeFieldLayout()->getTabs()[0];
        $tab->setElements([...$tab->getElements(), ...$elements]);
        $check(Events::$plugin->getEventTypes()->saveEventType($type), "The $handle event type must save.");

        return $type;
    };
    $workshops = $makeType('moveFieldsWorkshops', [new CustomField($fields['Name']), new CustomField($fields['Note']), new CustomField($fields['Old']), new CustomField($fields['Text'], ['handle' => 'moveFieldsMixed']), ...array_map(fn($field) => new CustomField($field), array_values($rich))]);
    $talks = $makeType('moveFieldsTalks', [new CustomField($fields['Name']), new CustomField($fields['Note']), new CustomField($fields['New']), new CustomField($fields['Choice'], ['handle' => 'moveFieldsMixed']), ...array_map(fn($field) => new CustomField($field), array_values($rich))]);
    $tickets = static function(EventType $type, array $titles, ?int $capacity = null) use ($save, $siteId): array {
        $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => "Move fields $type->handle", 'postDate' => new DateTime('-1 day')]);
        $save($event);
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+1 month'), 'endDate' => new DateTime('+1 month +2 hours')]));
        foreach ($titles as $title) {
            $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => $title, 'price' => 10, 'capacity' => $capacity]));
        }
        $event->updateTickets();

        return Ticket::find()->eventId($event->id)->siteId($siteId)->status(null)->orderBy(['id' => SORT_ASC])->all();
    };
    [$standard, $premium] = $tickets($workshops, ['Standard', 'Premium']);
    [$seat] = $tickets($talks, ['Seat']);
    [$full] = $tickets($talks, ['Full'], 0);
    $values = ['moveFieldsName' => 'Sam', 'moveFieldsNote' => 'Aisle', 'moveFieldsOld' => 'Workshop only', 'moveFieldsMixed' => 'Free text'];
    $purchase = static function() use ($standard, $save, $values): int {
        $purchasedTicket = new PurchasedTicket(['eventId' => $standard->eventId, 'sessionId' => $standard->sessionId, 'ticketId' => $standard->id, 'ticketTypeId' => $standard->typeId]);
        $purchasedTicket->setFieldValues($values);
        $save($purchasedTicket);

        return (int)$purchasedTicket->id;
    };
    $load = static fn(int $id): PurchasedTicket => PurchasedTicket::find()->id($id)->status(null)->one();
    $content = static fn(int $id): string => (string)(new Query())->select('content')->from(Table::ELEMENTS_SITES)->where(['elementId' => $id])->scalar();
    $post = static function(int $id, ?Ticket $ticket, array $fields) use ($app): ?PurchasedTicket {
        $app->getRequest()->setIsCpRequest(true);
        $app->getUrlManager()->setRouteParams(['purchasedTicket' => null]);
        $app->getRequest()->setBodyParams(['id' => $id, 'fields' => $fields] + ($ticket ? ['ticketId' => [$ticket->id]] : []));
        (new PurchasedTicketsController('purchased-tickets', Events::$plugin))->runAction('save');

        // The purchased ticket is only handed back to the edit page when it couldn't be saved.
        return $app->getUrlManager()->getRouteParams()['purchasedTicket'] ?? null;
    };

    // Within an event type, everything is kept.
    $id = $purchase();
    $check($post($id, $premium, $values) === null, 'A move within an event type must save.');
    $moved = $load($id);
    $check($moved->ticketId === $premium->id && $moved->ticketTypeId === $premium->typeId, 'The purchased ticket must be on the other ticket type.');
    foreach ($values as $handle => $value) {
        $check($moved->getFieldValue($handle) === $value, "A move within an event type must keep $handle.");
    }

    // To another event type. The form posts what was typed, and `moveFieldsNote` stands in for a field that isn't on it.
    $id = $purchase();
    $check($post($id, $seat, ['moveFieldsName' => 'Sam Smith'] + array_diff_key($values, ['moveFieldsNote' => true])) === null, 'A move to another event type must save.');
    $moved = $load($id);
    $check($moved->eventId === $seat->eventId && $moved->sessionId === $seat->sessionId && $moved->ticketTypeId === $seat->typeId, 'The purchased ticket must be on the other event.');
    $check($moved->getFieldValue('moveFieldsName') === 'Sam Smith', 'A move to another event type must keep the posted attendee name: ' . $content($id));
    $check($moved->getFieldValue('moveFieldsNote') === 'Aisle', 'A move to another event type must keep a stored value that wasn’t posted: ' . $content($id));
    $check(!$moved->getFieldValue('moveFieldsMixed')->value && !str_contains($content($id), 'Free text'), 'A value must not go to a different type of field that has the same handle.');
    $check($moved->getFieldValue('moveFieldsNew') === null, 'A field only the new event type has must be empty.');

    $movedId = $id;

    // The same move once its ticket type was permanently deleted, which leaves the purchased ticket without one.
    foreach ([[$seat, 'another event type'], [$premium, 'the same event type']] as [$ticket, $label]) {
        $id = $purchase();
        $app->db->createCommand()->update('{{%events_purchased_tickets}}', ['ticketTypeId' => null, 'ticketId' => null], ['id' => $id])->execute();
        $check($load($id)->getFieldValue('moveFieldsName') === 'Sam', 'A purchased ticket without a ticket type must have its attendee details.');
        $check($post($id, $ticket, ['moveFieldsName' => 'Sam Smith'] + array_diff_key($values, ['moveFieldsNote' => true])) === null, "A move from a deleted ticket type to $label must save.");
        $deleted = $load($id);
        $check($deleted->eventId === $ticket->eventId && $deleted->sessionId === $ticket->sessionId && $deleted->ticketTypeId === $ticket->typeId, "A purchased ticket without a ticket type must be on the ticket from $label.");
        $check($deleted->getFieldValue('moveFieldsName') === 'Sam Smith' && $deleted->getFieldValue('moveFieldsNote') === 'Aisle', "A move from a deleted ticket type to $label must keep the attendee details: " . $content($id));
        $mixed = $deleted->getFieldValue('moveFieldsMixed');
        $check($ticket === $seat ? !$mixed->value && !str_contains($content($id), 'Free text') : $mixed === 'Free text', "A move from a deleted ticket type to $label must only keep a value in the same type of field: " . $content($id));
    }

    // Saving it again, and moving it back.
    $id = $movedId;
    $check($post($id, null, ['moveFieldsName' => 'Sam Smith', 'moveFieldsNew' => 'Tea']) === null, 'The moved ticket must save.');
    $check($load($id)->getFieldValue('moveFieldsName') === 'Sam Smith' && $load($id)->getFieldValue('moveFieldsNew') === 'Tea', 'Saving a moved ticket must keep its values.');
    $check($post($id, $standard, ['moveFieldsName' => 'Sam Smith', 'moveFieldsNote' => 'Aisle']) === null, 'The ticket must move back.');
    $check($load($id)->getFieldValue('moveFieldsName') === 'Sam Smith' && $load($id)->getFieldValue('moveFieldsNote') === 'Aisle', 'Moving a ticket back must keep the attendee details.');

    // Fields that aren't text.
    $id = $purchase();
    $purchasedTicket = $load($id);
    $userId = $app->user->getId();
    $purchasedTicket->setFieldValues(['moveFieldsDate' => new DateTime('2030-01-02 00:00:00'), 'moveFieldsUsers' => [$userId], 'moveFieldsMatrix' => ['new1' => ['type' => 'moveFieldsEntry']]]);
    $save($purchasedTicket);
    $rich = static function() use ($load, $id): array {
        $moved = $load($id);

        return [$moved->getFieldValue('moveFieldsDate')?->format('Y-m-d'), $moved->getFieldValue('moveFieldsUsers')->status(null)->ids(), $moved->getFieldValue('moveFieldsMatrix')->status(null)->ids()];
    };
    $before = $rich();
    $check($before[0] === '2030-01-02' && $before[1] === [$userId] && count($before[2]) === 1, 'The fixture values must save: ' . json_encode($before));
    foreach ([$seat, $standard] as $ticket) {
        $check($post($id, $ticket, ['moveFieldsName' => 'Sam']) === null, 'A move with other field types must save.');
        $check($rich() === $before, "A move to the $ticket->title ticket must keep date, relation and Matrix values: " . json_encode($rich()));
    }

    // The form posts Matrix fields too.
    $entryId = $before[2][0];
    $check($post($id, $seat, ['moveFieldsName' => 'Sam', 'moveFieldsMatrix' => ['sortOrder' => [$entryId], 'entries' => [$entryId => ['type' => 'moveFieldsEntry', 'enabled' => '1']]]]) === null, 'A move with a posted Matrix field must save.');
    $check($rich() === $before, 'A move must keep the entries posted for a Matrix field: ' . json_encode($rich()));

    // A cleared field stays cleared.
    $id = $purchase();
    $post($id, $seat, ['moveFieldsName' => ''] + $values);
    $check(!$load($id)->getFieldValue('moveFieldsName'), 'A value cleared in the same save as a move must stay cleared.');

    // A move that can't be saved hands back the new ticket type's fields, and what's then posted for them is saved.
    $id = $purchase();
    $returned = $post($id, $full, $values);
    $check($returned !== null && $returned->hasErrors('ticketId') && $returned->getFieldValue('moveFieldsName') === 'Sam', 'A refused move must keep the attendee name on the form.');
    $check($returned->getEvent()->id === $full->eventId && $returned->getSession()->id === $full->sessionId && $returned->getTicketType()->id === $full->typeId, 'A refused move must show the chosen ticket’s event, session and ticket type.');
    $check($load($id)->ticketId === $standard->id && $load($id)->getFieldValue('moveFieldsName') === 'Sam', 'A refused move must leave the stored ticket alone.');
    $returned = $post($id, $seat, ['moveFieldsName' => 'Sam', 'moveFieldsNew' => 'Too long']);
    $check($returned !== null && $returned->hasErrors('moveFieldsNew'), 'Fields of the new event type must be validated.');
    $check($post($id, $seat, ['moveFieldsName' => 'Sam', 'moveFieldsNew' => 'Tea']) === null, 'The corrected move must save.');
    $check($load($id)->getFieldValue('moveFieldsName') === 'Sam' && $load($id)->getFieldValue('moveFieldsNew') === 'Tea', 'Values posted for the new event type’s own fields must be saved: ' . $content($id));

    // Moving to another session of the same event keeps the ticket type.
    $workshop = $standard->getEvent();
    $save(new Session(['primaryOwner' => $workshop, 'owner' => $workshop, 'siteId' => $siteId, 'startDate' => new DateTime('+2 months'), 'endDate' => new DateTime('+2 months +2 hours'), 'capacity' => 0]));
    Event::find()->id($workshop->id)->siteId($siteId)->status(null)->one()->updateTickets();
    $later = Ticket::find()->eventId($workshop->id)->siteId($siteId)->typeId($standard->typeId)->id(['not', $standard->id])->status(null)->one();
    $check($later !== null && $later->sessionId !== $standard->sessionId, 'The second session must have its own ticket.');
    $id = $purchase();
    $returned = $post($id, $later, $values);
    $check($returned !== null && $returned->hasErrors('ticketId'), 'A move to a full session must be refused.');
    $check($returned->getSession()->id === $later->sessionId && $returned->getEvent()->id === $workshop->id, 'A refused move to another session must show the chosen session.');
    $check($load($id)->sessionId === $standard->sessionId, 'A refused move to another session must leave the stored ticket alone.');
    $app->db->createCommand()->update('{{%events_sessions}}', ['capacity' => null], ['id' => $later->sessionId])->execute();
    $check($post($id, $later, $values) === null && $load($id)->getSession()->id === $later->sessionId && $load($id)->getFieldValue('moveFieldsName') === 'Sam', 'A move to another session must save and keep the attendee name.');
} finally {
    $transaction->rollBack();
}
echo "Passed $checks purchased ticket move field checks on PHP " . PHP_VERSION . ".\n";
