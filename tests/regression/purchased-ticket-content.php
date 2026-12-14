<?php

use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fields\PlainText;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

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
$primarySite = $app->sites->getPrimarySite();
$app->sites->setCurrentSite($primarySite);
$admin = User::find()->admin()->status(null)->one();
$check($admin !== null, 'An admin user is required.');
$app->user->setIdentity($admin);
$app->projectConfig->writeYamlAutomatically = false;

$transaction = $app->db->beginTransaction();

try {
    // An attendee field on the ticket type layout, as the docs' line item options example uses.
    $field = new PlainText(['name' => 'Purchased ticket content regression', 'handle' => 'purchasedTicketContentRegression']);
    $check($app->fields->saveField($field), 'A Plain Text field can be saved.');

    $makeType = static function(string $handle, array $siteIds) use ($field, $check): EventType {
        $type = new EventType(['name' => $handle, 'handle' => $handle]);
        $type->setSiteSettings(array_combine($siteIds, array_map(fn($siteId) => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false]), $siteIds)));
        $tab = $type->getTicketTypeFieldLayout()->getTabs()[0];
        $tab->setElements([...$tab->getElements(), new CustomField($field)]);
        $check(Events::$plugin->getEventTypes()->saveEventType($type), "Event type $handle can be saved.");

        return $type;
    };

    // An event with one session and the given ticket types, and one purchased ticket per ticket type holding an
    // attendee name.
    $fixture = static function(EventType $type, int $siteId, array $ticketTypeTitles, bool $withTickets = true) use ($save, $field): array {
        $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Purchased ticket content regression', 'postDate' => new DateTime('-1 day')]);
        $save($event);
        $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+1 month'), 'endDate' => new DateTime('+1 month +2 hours')]);
        $save($session);
        $ticketTypes = [];

        foreach ($ticketTypeTitles as $title) {
            $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => $title, 'price' => 10]);
            $save($ticketType);
            $ticketTypes[$title] = $ticketType;
        }

        if ($withTickets) {
            Event::find()->id($event->id)->siteId($siteId)->status(null)->one()->updateTickets();
        }

        $purchases = [];

        foreach ($ticketTypes as $title => $ticketType) {
            $ticket = $withTickets ? Ticket::find()->eventId($event->id)->typeId($ticketType->id)->status(null)->one() : null;
            $purchase = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $session->id, 'ticketTypeId' => $ticketType->id, 'ticketId' => $ticket?->id, 'checkedIn' => false]);
            $purchase->setFieldValue($field->handle, "$title attendee");
            $save($purchase);
            $purchases[$title] = $purchase->id;
        }

        return [$event, $ticketTypes, $purchases];
    };

    // Runs what `resave/events-purchased-tickets` runs, then reads the stored content back.
    $resave = static function(int $id) use ($app): void {
        $app->elements->resaveElements(PurchasedTicket::find()->id($id)->status(null), true);
    };
    $stored = static fn(int $id) => (new Query())->select('content')->from(Table::ELEMENTS_SITES)->where(['elementId' => $id])->scalar();
    $value = static function(int $id) use ($field): ?string {
        return PurchasedTicket::find()->id($id)->status(null)->one()->getFieldValue($field->handle);
    };

    $type = $makeType('purchasedTicketContentRegression', [$primarySite->id]);

    // The whole event is trashed, which trashes its ticket types with it.
    [$event, $ticketTypes, $purchases] = $fixture($type, $primarySite->id, ['Adult']);
    $id = $purchases['Adult'];
    $check($value($id) === 'Adult attendee', 'The purchased ticket stores its attendee name.');
    $check($app->elements->deleteElement($event), 'The event can be trashed.');
    $resave($id);
    $check($stored($id) !== null, 'Resaving keeps the stored content while the ticket type is in the trash (stored content: ' . var_export($stored($id), true) . ').');
    $check($value($id) === 'Adult attendee', 'The attendee name can still be read while the event is in the trash.');
    $check($app->elements->restoreElement(Event::find()->id($event->id)->status(null)->trashed()->one()), 'The event can be restored.');
    $check($value($id) === 'Adult attendee', 'The attendee name is still there after restoring the event.');

    // Only one ticket type is removed from a live event. The other purchased ticket is the control.
    [$event, $ticketTypes, $purchases] = $fixture($type, $primarySite->id, ['Keep', 'Drop']);
    $check($app->elements->deleteElement($ticketTypes['Drop']), 'A ticket type can be trashed on its own.');
    $resave($purchases['Keep']);
    $resave($purchases['Drop']);
    $check($stored($purchases['Drop']) !== null, 'Resaving keeps the stored content of a purchased ticket whose ticket type is in the trash.');
    $check($value($purchases['Keep']) === 'Keep attendee', 'A purchased ticket of a live ticket type keeps its attendee name.');
    $check($value($purchases['Drop']) === 'Drop attendee', 'A purchased ticket of a trashed ticket type keeps its attendee name.');

    // A purchased ticket whose ticket type isn't on the primary site, where console commands run.
    $otherSite = null;

    foreach ($app->sites->getAllSites() as $site) {
        if (!$site->primary) {
            $otherSite = $site;

            break;
        }
    }

    if ($otherSite) {
        $otherType = $makeType('purchasedTicketContentRegressionOther', [$otherSite->id]);
        // Tickets can't be generated for such types on this release, so the purchased ticket is saved without one.
        [$event, $ticketTypes, $purchases] = $fixture($otherType, $otherSite->id, ['Regional'], false);
        $id = $purchases['Regional'];
        $check($stored($id) !== null, 'The other-site purchased ticket stores its attendee name.');
        $resave($id);
        $check($stored($id) !== null && $value($id) === 'Regional attendee', 'Resaving on the primary site keeps the attendee name of a ticket type on another site.');
    } else {
        echo "Skipped the non-primary site check, as the installation has a single site.\n";
    }
} finally {
    $transaction->rollBack();
}

echo "Purchased ticket content checks passed: $checks\n";
