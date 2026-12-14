<?php

use craft\db\Query;
use craft\db\Table;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// Tickets stay in place when their event is trashed, so `resave/events-tickets` must cope with them.
// Runs the real console action inside a rolled-back transaction.

$appPath = getenv('VERBB_TEST_APP');
$database = getenv('VERBB_TEST_DISPOSABLE_DATABASE');

if (!$appPath || !$database) {
    throw new RuntimeException('Set VERBB_TEST_APP and VERBB_TEST_DISPOSABLE_DATABASE to a disposable, populated Craft installation.');
}

require $appPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

$checks = 0;
$check = static function(bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'An explicitly named disposable database is required.');
$check($app->plugins->isPluginEnabled('commerce'), 'Tickets need Craft Commerce.');
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$app->projectConfig->writeYamlAutomatically = false;
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);

// Runs `resave/events-tickets --element-id=<ids>` and returns its exit code.
$resave = static function(array $ids) use ($app): int {
    echo '$ craft resave/events-tickets --element-id=' . implode(',', $ids) . "\n";
    $exitCode = $app->runAction('resave/events-tickets', ['elementId' => implode(',', $ids), 'interactive' => false]);

    return (int)$exitCode;
};
$row = static fn(int $id) => (new Query())->select(['elements.enabled', 'elements.dateDeleted', 'purchasables.description'])
    ->from(['elements' => Table::ELEMENTS])
    ->innerJoin(['purchasables' => '{{%commerce_purchasables}}'], '[[purchasables.id]] = [[elements.id]]')
    ->where(['elements.id' => $id])
    ->one();

$transaction = $app->db->beginTransaction();

try {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Trashed event resave regression', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+40 days 10:00'), 'endDate' => new DateTime('+40 days 12:00')]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 10, 'capacity' => 5]));
    $event->updateTickets();
    $ticketId = (int)(Ticket::find()->eventId($event->id)->status(null)->ids()[0] ?? 0);
    $check($ticketId > 0, 'The fixture event generates a ticket.');
    $live = $row($ticketId);

    $check($resave([$ticketId]) === 0, 'Resaving a ticket of a live event succeeds.');

    $check($app->elements->deleteElement(Event::find()->id($event->id)->status(null)->one()), 'The fixture event can be trashed.');
    $check(Ticket::find()->id($ticketId)->status(null)->one()?->getEvent() === null, 'The ticket stays in place without an event once its event is trashed.');

    // A ticket whose event is trashed is skipped, so the command neither fails nor stores the placeholder state
    // (`Ticket::init()` disables such a ticket and titles it "Ticket <id>" while its event is missing).
    $check($resave([$ticketId]) === 0, 'Resaving tickets succeeds when one belongs to a trashed event.');
    $check($row($ticketId) == $live, 'Resaving leaves a trashed event’s ticket as it was.');

    // Once the event is restored, its ticket is purchasable again and resaves normally.
    $check($app->elements->restoreElement(Event::find()->id($event->id)->status(null)->trashed()->one()), 'The fixture event can be restored.');
    $ticket = Ticket::find()->id($ticketId)->status(null)->one();
    $check($ticket?->getEvent() !== null && $ticket->getIsAvailable(), 'The restored event’s ticket is available again.');
    $check($resave([$ticketId]) === 0, 'Resaving the restored event’s ticket succeeds.');
    $check((bool)$row($ticketId)['enabled'], 'The restored event’s ticket stays enabled after a resave.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks trashed event ticket resave checks on PHP " . PHP_VERSION . ".\n";
