<?php

use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fields\PlainText;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\migrations\m261227_000000_purchased_ticket_event_types;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// Updating must give existing purchased tickets their event type, including those whose event has already been permanently
// deleted, where their stored values say which one it was. Fixtures roll back.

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
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$siteId = $app->sites->getPrimarySite()->id;
$app->sites->setCurrentSite($siteId);
$app->user->setIdentity(User::find()->admin()->status(null)->one());
// Project config changes stay in memory: this script never ends a request, and the database rows roll back.
$app->projectConfig->writeYamlAutomatically = false;
$logger = Yii::getLogger();
$logger->flushInterval = PHP_INT_MAX;
$handle = 'eventTypesMigration' . random_int(1000, 999999);
$table = '{{%events_purchased_tickets}}';
// Only sites from Events 2 have these. Changing tables commits on MySQL, so do it before the fixtures.
$legacyTable = '{{%events_legacy_ticket_types}}';
$createdLegacyTable = !$app->db->tableExists($legacyTable);
$addedLegacyColumn = !$app->db->columnExists($table, 'legacyTicketId');

if ($createdLegacyTable) {
    $app->db->createCommand()->createTable($legacyTable, ['id' => 'pk', 'fieldLayoutId' => 'integer'])->execute();
}

if ($addedLegacyColumn) {
    $app->db->createCommand()->addColumn($table, 'legacyTicketId', 'string(20)')->execute();
}

$app->db->getSchema()->refresh();

$transaction = $app->db->beginTransaction();

try {
    $fields = [];

    foreach (['Name', 'Note'] as $name) {
        $fields[$name] = new PlainText(['name' => "$handle$name", 'handle' => "$handle$name"]);
        $check($app->fields->saveField($fields[$name]), "The $name field can be saved.");
    }

    // An event type that was copied in project config has the same field IDs, as Shared and Similar have for their name.
    $sharedUid = StringHelper::UUID();

    // Fields from Events 2, where two ticket types had a name each. The upgrade only kept one of those per event type.
    [$legacyUid, $otherLegacyUid] = [StringHelper::UUID(), StringHelper::UUID()];
    $now = Db::prepareDateForDb(new DateTime());

    foreach ([$legacyUid, $otherLegacyUid] as $uid) {
        $layout = new FieldLayout(['type' => TicketType::class]);
        $layoutTab = new FieldLayoutTab(['name' => 'Content', 'layout' => $layout]);
        $layoutTab->setElements([new CustomField($fields['Name'], ['uid' => $uid])]);
        $layout->setTabs([$layoutTab]);
        $check($app->fields->saveLayout($layout), 'An Events 2 field layout can be saved.');
        $legacyRow = ['fieldLayoutId' => $layout->id, 'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => StringHelper::UUID(), 'handle' => "$handle$layout->id"];
        $app->db->createCommand()->insert($legacyTable, array_intersect_key($legacyRow, $app->db->getTableSchema($legacyTable)->columns))->execute();
    }

    $types = $tickets = [];

    foreach ([
        'Talks' => [new CustomField($fields['Name'])],
        'Shared' => [new CustomField($fields['Name'], ['uid' => $sharedUid])],
        'Similar' => [new CustomField($fields['Name'], ['uid' => $sharedUid]), new CustomField($fields['Note'])],
        'Upgraded' => [new CustomField($fields['Name'], ['uid' => $legacyUid]), new CustomField($fields['Note'])],
    ] as $name => $elements) {
        $type = new EventType(['name' => "$handle$name", 'handle' => "$handle$name"]);
        $type->setSiteSettings([$siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false])]);
        $tab = $type->getTicketTypeFieldLayout()->getTabs()[0];
        $tab->setElements([...$tab->getElements(), ...$elements]);
        $check(Events::$plugin->getEventTypes()->saveEventType($type), "The $name event type can be saved: " . json_encode($type->getErrors()));
        $types[$name] = $type->id;

        $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $name, 'postDate' => new DateTime('-1 day')]);
        $save($event);
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+1 month'), 'endDate' => new DateTime('+1 month +2 hours')]));
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 10, 'capacity' => 50]));
        $event->updateTickets();
        $tickets[$name] = Ticket::find()->eventId($event->id)->one();
    }

    $uids = array_unique(array_map(static fn(int $id) => array_column(Events::$plugin->getEventTypes()->getEventTypeById($id)->getTicketTypeFieldLayout()->getCustomFieldElements(), 'uid')[0], $types));
    $check(count($uids) === 3, 'Two of the event types share a field’s ID: ' . json_encode($uids));

    $buy = static function(string $name, array $values, bool $isPurged = true) use ($app, $handle, $save, $table, $tickets): int {
        $ticket = $tickets[$name];
        $purchase = new PurchasedTicket(['eventId' => $ticket->eventId, 'sessionId' => $ticket->sessionId, 'ticketTypeId' => $ticket->typeId, 'ticketId' => $ticket->id, 'checkedIn' => false]);

        foreach ($values as $field => $value) {
            $purchase->setFieldValue("$handle$field", $value);
        }

        $save($purchase);

        // What the database does when it's purged, before this column was added
        $app->db->createCommand()->update($table, ['eventTypeId' => null] + ($isPurged ? ['eventId' => null, 'sessionId' => null, 'ticketTypeId' => null, 'ticketId' => null] : []), ['id' => $purchase->id])->execute();

        return $purchase->id;
    };

    $ids = [
        'live' => $buy('Talks', ['Name' => 'Jane'], false),
        'trashed' => $buy('Shared', ['Name' => 'Jane'], false),
        'purged' => $buy('Talks', ['Name' => 'Jane']),
        'purgedShared' => $buy('Shared', ['Name' => 'Jane']),
        'purgedSimilar' => $buy('Similar', ['Name' => 'Jane', 'Note' => 'Aisle']),
        'purgedEmpty' => $buy('Talks', []),
        'purgedRemoved' => $buy('Talks', ['Name' => 'Jane']),
        'purgedDeleted' => $buy('Talks', ['Name' => 'Jane']),
        'known' => $buy('Talks', ['Name' => 'Jane']),
        'legacy' => $buy('Upgraded', ['Name' => 'Jane']),
        'legacyNote' => $buy('Upgraded', ['Name' => 'Jane', 'Note' => 'Aisle']),
        'legacyHidden' => $buy('Upgraded', ['Note' => 'Aisle']),
        'sinceUpgrade' => $buy('Upgraded', ['Name' => 'Jane']),
    ];
    Db::update($table, ['legacyTicketId' => '123'], ['id' => [$ids['legacy'], $ids['legacyNote'], $ids['legacyHidden']]], updateTimestamp: false);
    $check($app->elements->deleteElement(Event::find()->id($tickets['Shared']->eventId)->one()), 'An event can be deleted.');
    $check($app->elements->deleteElement(PurchasedTicket::find()->id($ids['purgedDeleted'])->status(null)->one()), 'A purchased ticket can be deleted.');
    Db::update(Table::ELEMENTS_SITES, ['content' => null], ['elementId' => [$ids['purgedEmpty'], $ids['purgedDeleted']]]);
    Db::update(Table::ELEMENTS_SITES, ['content' => [array_values($uids)[0] => 'Jane']], ['elementId' => $ids['purgedDeleted']]);
    // A field that's been taken out of the field layout since
    Db::update(Table::ELEMENTS_SITES, ['content' => [StringHelper::UUID() => 'Jane']], ['elementId' => $ids['purgedRemoved']]);
    // One that was sold with the ticket type whose field the upgrade left out
    $noteUid = array_column(Events::$plugin->getEventTypes()->getEventTypeById($types['Upgraded'])->getTicketTypeFieldLayout()->getCustomFieldElements(), 'uid')[1];
    Db::update(Table::ELEMENTS_SITES, ['content' => [$noteUid => 'Aisle', $otherLegacyUid => 'Jane']], ['elementId' => $ids['legacyHidden']]);
    $app->db->createCommand()->update($table, ['eventTypeId' => $types['Similar']], ['id' => $ids['known']])->execute();

    $expected = [
        'live' => $types['Talks'],
        'trashed' => $types['Shared'],
        'purged' => $types['Talks'],
        'purgedShared' => null,
        'purgedSimilar' => $types['Similar'],
        'purgedEmpty' => null,
        'purgedRemoved' => null,
        'purgedDeleted' => $types['Talks'],
        'known' => $types['Similar'],
        // Another event type may have had this field too, before the upgrade left it out
        'legacy' => null,
        'legacyNote' => $types['Upgraded'],
        'legacyHidden' => $types['Upgraded'],
        // One sold since the upgrade can only have the fields its event type kept
        'sinceUpgrade' => $types['Upgraded'],
    ];

    // More than one batch of them, with some that can't be told apart mixed in
    $rows = static fn(string $dbTable, array $columns, array $values) => $app->db->createCommand()->batchInsert($dbTable, $columns, $values)->execute();
    $firstId = (int)(new Query())->from(Table::ELEMENTS)->max('[[id]]') + 1000;
    $bulkIds = range($firstId, $firstId + 1199);
    $rows(Table::ELEMENTS, ['id', 'type', 'enabled', 'dateCreated', 'dateUpdated', 'uid'], array_map(static fn(int $id) => [$id, PurchasedTicket::class, true, $now, $now, StringHelper::UUID()], $bulkIds));
    $rows($table, ['id', 'reservationStatus', 'dateCreated', 'dateUpdated', 'uid'], array_map(static fn(int $id) => [$id, 'active', $now, $now, StringHelper::UUID()], $bulkIds));
    $rows(Table::ELEMENTS_SITES, ['elementId', 'siteId', 'enabled', 'content', 'dateCreated', 'dateUpdated', 'uid'], array_map(static fn(int $id) => [$id, $siteId, true, [$id % 3 ? array_values($uids)[0] : $sharedUid => "Attendee $id"], $now, $now, StringHelper::UUID()], $bulkIds));

    $stored = static fn(): array => array_map(static fn($value) => $value === null ? null : (int)$value, (new Query())->select(['eventTypeId', 'id'])->from($table)->where(['id' => array_values($ids)])->indexBy('id')->column());
    $state = static fn(): array => [
        (new Query())->from($table)->where(['id' => [...array_values($ids), ...$bulkIds]])->orderBy(['id' => SORT_ASC])->all(),
        (new Query())->select(['elements.id', 'elements.dateUpdated', 'sites.content', 'sites.title'])->from(['elements' => Table::ELEMENTS])->innerJoin(['sites' => Table::ELEMENTS_SITES], '[[sites.elementId]] = [[elements.id]]')->where(['elements.id' => [...array_values($ids), ...$bulkIds]])->orderBy(['elements.id' => SORT_ASC])->all(),
    ];
    $withoutType = static fn(array $state): array => [array_map(static fn(array $row) => array_diff_key($row, ['eventTypeId' => true]), $state[0]), $state[1]];
    $before = $state();
    $logger->messages = [];
    ob_start();
    $check((new m261227_000000_purchased_ticket_event_types())->safeUp(), 'The migration runs.');
    ob_end_clean();
    $result = $stored();

    foreach ($expected as $name => $eventTypeId) {
        $check($result[$ids[$name]] === $eventTypeId, "The $name purchased ticket has the right event type: " . json_encode($result[$ids[$name]]) . ', expected ' . json_encode($eventTypeId));
    }

    $found = array_map('intval', (new Query())->select(['id'])->from($table)->where(['id' => $bulkIds, 'eventTypeId' => $types['Talks']])->orderBy(['id' => SORT_ASC])->column());
    $check($found === array_values(array_filter($bulkIds, static fn(int $id) => $id % 3 !== 0)), 'Every batch is gone through: ' . count($found));
    $check($withoutType($state()) === $withoutType($before), 'Nothing else about the purchased tickets changes.');

    // The ones it can't tell are listed, unless there's nothing to lose.
    $warnings = implode("\n", array_map(static fn(array $message) => is_string($message[0]) ? $message[0] : '', array_filter($logger->messages, static fn(array $message) => str_contains((string)$message[2], 'm261227_000000'))));
    preg_match_all('/\d+/', $warnings, $listed);
    $listed = array_map('intval', $listed[0]);
    $check(!array_diff([$ids['purgedShared'], $ids['purgedRemoved'], $ids['legacy'], $ids['legacyHidden']], $listed), "The ones that can’t be told apart, or would still lose something, are logged: $warnings");
    $check(!array_intersect([$ids['live'], $ids['trashed'], $ids['purged'], $ids['purgedSimilar'], $ids['purgedEmpty'], $ids['purgedDeleted'], $ids['known'], $ids['legacyNote'], $ids['sinceUpgrade']], $listed), 'The others aren’t logged.');

    // The details show again, and stay.
    foreach (['purged' => 'Name', 'purgedSimilar' => 'Note', 'legacyNote' => 'Name', 'sinceUpgrade' => 'Name'] as $name => $field) {
        $purchase = PurchasedTicket::find()->id($ids[$name])->status(null)->one();
        $value = $purchase->getFieldValue("$handle$field");
        $save($purchase);
        $check($value && PurchasedTicket::find()->id($ids[$name])->status(null)->one()->getFieldValue("$handle$field") === $value, "The $name purchased ticket’s details can be read, and stay after a resave.");
    }

    $after = $state();
    ob_start();
    (new m261227_000000_purchased_ticket_event_types())->safeUp();
    ob_end_clean();
    $check($state() === $after, 'A second run changes nothing.');
} finally {
    $transaction->rollBack();

    if ($createdLegacyTable) {
        $app->db->createCommand()->dropTable($legacyTable)->execute();
    }

    if ($addedLegacyColumn) {
        $app->db->createCommand()->dropColumn($table, 'legacyTicketId')->execute();
    }
}

echo "Passed $checks purchased ticket event type migration checks on PHP " . PHP_VERSION . ".\n";
