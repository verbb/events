<?php

use craft\db\Query;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Dropdown;
use craft\fields\PlainText;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// Tickets use the session's field layout. A session field with the handle of one of a ticket's own properties, such as
// `type`, must not replace it, as ticket titles are rendered from them.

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
$_SERVER['REQUEST_URI'] = '/' . (getenv('VERBB_TEST_CP_TRIGGER') ?: 'admin') . '/actions/events/event-types/save';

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
$types = Events::$plugin->getEventTypes();
$fields = $app->getFields();
$siteId = $app->getSites()->getPrimarySite()->id;
$app->getSites()->setCurrentSite($siteId);

// Keep the fixtures out of the project config files
$app->getProjectConfig()->writeYamlAutomatically = false;
$transaction = $app->db->beginTransaction();

try {
    $app->getUser()->setIdentity(User::find()->admin()->one());

    // Each handle, and how a session field and a generated field with it are made
    $workshop = [['label' => 'Workshop', 'value' => 'workshop', 'default' => true], ['label' => 'Talk', 'value' => 'talk', 'default' => false]];
    $cases = [
        'audience' => new PlainText(),
        'type' => new Dropdown(['options' => $workshop]),
        'description' => new PlainText(),
        'price' => new PlainText(),
        'session' => new PlainText(),
        'sku' => new PlainText(),
        'minQty' => new PlainText(),
        // Tickets have a private method called `getSessionRemainingStock()`, which isn't a property
        'sessionRemainingStock' => new PlainText(),
        'generated type' => null,
    ];

    foreach ($cases as $case => $field) {
        $handle = str_replace('generated ', '', $case);
        $type = new EventType(['name' => "Handle $case", 'handle' => 'handle' . str_replace(' ', '', ucwords($case))]);
        $type->setSiteSettings([$siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false])]);
        $layout = $type->getSessionFieldLayout();

        if ($field) {
            $field->name = ucfirst($handle);
            $field->handle = $handle;
            $check($fields->saveField($field), "The $case field saves: " . json_encode($field->getErrors()));
            $tab = $layout->getTabs()[0];
            $tab->setElements([...$tab->getElements(), new CustomField($field)]);
        } else {
            $layout->setGeneratedFields([['name' => 'Type', 'handle' => $handle, 'template' => 'generated value']]);
        }

        $check($types->saveEventType($type), "An event type with the $case field saves: " . json_encode($type->getErrors()));

        $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => "Handles $case", 'postDate' => new DateTime('-1 day')]);
        $save($event);
        $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+40 days 10:00'), 'endDate' => new DateTime('+40 days 12:00')]);

        if ($field) {
            $session->setFieldValue($handle, $handle === 'type' ? 'talk' : 'my value');
        }

        $save($session);
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 25]));
        $event->updateTickets();

        $ticket = Ticket::find()->eventId($event->id)->one();
        $session = Session::find()->id($session->id)->one();
        $name = "Handles $case - Adult - $session->title";
        $check($ticket->title === $name, "With the $case field, the ticket is called “{$name}”, got “{$ticket->title}”.");
        $check($ticket->description === $name, "With the $case field, a ticket’s description is its name, got " . json_encode($ticket->description));
        $check($ticket->type instanceof TicketType && $ticket->type->title === 'Adult', "With the $case field, `ticket.type` is the ticket type, got " . get_debug_type($ticket->type));
        $check($ticket->session instanceof Session && $ticket->session->id === $session->id, "With the $case field, `ticket.session` is the session, got " . get_debug_type($ticket->session));
        $check((float)$ticket->price === 25.0, "With the $case field, `ticket.price` is its price, got " . json_encode($ticket->price));

        // Saving a ticket again must not give it another SKU, as the field is always blank on a ticket
        $sku = (new Query())->select(['sku'])->from('{{%commerce_purchasables}}')->where(['id' => $ticket->id]);
        $original = $sku->scalar();
        $check($original && $ticket->sku === $original, "With the $case field, `ticket.sku` is its SKU, got " . json_encode($ticket->sku));

        for ($i = 0; $i < 2; $i++) {
            $save(Ticket::find()->id($ticket->id)->one());
            $check($sku->scalar() === $original, "With the $case field, a ticket keeps its SKU when it’s saved, got {$sku->scalar()} instead of $original.");
        }

        $snapshot = $ticket->getSnapshot();
        $check((float)($snapshot['price'] ?? 0) === 25.0 && ($snapshot['sku'] ?? null) === $original && array_key_exists('minQty', $snapshot), "With the $case field, an order’s snapshot has the ticket’s own values, got " . json_encode(array_intersect_key($snapshot, ['price' => 1, 'sku' => 1, 'minQty' => 1])));

        if (in_array($handle, ['audience', 'sessionRemainingStock'], true)) {
            $check($ticket->$handle === null && !array_key_exists($handle, $snapshot), "The $case field is still read as a field, and left out of the snapshot.");
        }

        // Fields keep their values on the session, which is where they're set
        if ($field) {
            $check((string)$session->$handle === ($handle === 'type' ? 'talk' : 'my value'), "`session.$handle` is the $case field’s value, got " . json_encode($session->$handle));
        }
    }
} finally {
    $transaction->rollBack();
}

echo "Passed $checks ticket field handle checks on PHP " . PHP_VERSION . ".\n";
