<?php

use craft\db\Query;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// Re-saving tickets (`resave/events-tickets`) must apply the current Ticket SKU Format to existing tickets, as the docs
// describe. Ordinary saves keep a ticket's SKU.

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
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$storedSku = static fn(int $id) => (new Query())->select(['sku'])->from('{{%commerce_purchasables}}')->where(['id' => $id])->scalar();
$load = static fn(int $id) => Ticket::find()->id($id)->siteId($siteId)->status(null)->one();
$transaction = $app->db->beginTransaction();

try {
    $check(Events::$plugin->getEventTypes()->getEventTypeById($type->id) === $type, 'The event type instance is shared.');
    $type->ticketSkuFormat = '';
    $event = new Event(['title' => 'SKU format fixture', 'slug' => 'sku-format-fixture', 'typeId' => $type->id, 'siteId' => $siteId, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+1 day'), 'endDate' => new DateTime('+1 day +1 hour')]);
    $save($session);
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Standard', 'price' => 25, 'capacity' => 20]);
    $save($ticketType);
    $event->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->siteId($siteId)->status(null)->one();
    $check($ticket !== null, 'Ticket generation succeeds.');
    $randomSku = $storedSku($ticket->id);
    $check(is_string($randomSku) && strlen($randomSku) === 10, 'Without a format, the ticket gets a random SKU.');

    // Resaving with no format keeps the SKU.
    $app->elements->resaveElements(Ticket::find()->id($ticket->id)->siteId($siteId)->status(null), false, true);
    $check($storedSku($ticket->id) === $randomSku, 'Resaving without a format keeps the SKU.');

    // Set a format, then save the ticket normally: the SKU stays.
    $type->ticketSkuFormat = 'EV-{session.id}-{type.id}';
    $expected = "EV-$session->id-$ticketType->id";
    $save($load($ticket->id));
    $check($storedSku($ticket->id) === $randomSku, 'An ordinary save keeps the SKU.');

    // The documented resave applies the format.
    $app->elements->resaveElements(Ticket::find()->id($ticket->id)->siteId($siteId)->status(null), false, true);
    $check($storedSku($ticket->id) === $expected, 'Resaving applies the current SKU format: ' . $storedSku($ticket->id));
    $check($load($ticket->id)->sku === $expected, 'The ticket returns the new SKU.');

    // A changed format reaches tickets on the next resave.
    $type->ticketSkuFormat = '{event.slug}-{type.id}';
    $app->elements->resaveElements(Ticket::find()->id($ticket->id)->siteId($siteId)->status(null), false, true);
    $check($storedSku($ticket->id) === "sku-format-fixture-$ticketType->id", 'Resaving after editing the format applies it: ' . $storedSku($ticket->id));

    // A format that fails to render for the ticket keeps its SKU, as `init()` does, rather than failing the resave.
    $type->ticketSkuFormat = '{{ [1]|merge(1) }}';
    $error = null;

    try {
        $app->elements->resaveElements(Ticket::find()->id($ticket->id)->siteId($siteId)->status(null), false, true);
    } catch (Throwable $e) {
        $error = $e;
    }

    $check($error === null, 'Resaving with a format that fails to render doesn’t fail (got ' . ($error ? get_class($error) . ': ' . $error->getMessage() : 'no error') . ').');
    $check($storedSku($ticket->id) === "sku-format-fixture-$ticketType->id", 'A format that fails to render keeps the SKU: ' . $storedSku($ticket->id));
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks ticket SKU format resave checks on PHP " . PHP_VERSION . ".\n";
