<?php

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\TicketType;

// The ticket type price is one value for every store. The control panel shows it rounded to the edited site's store
// currency, so posting that rounded value back unchanged must not replace the stored price.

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
$failures = [];
$check = static function(bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }

    $checks++;
};
$case = static function(string $name, callable $test) use (&$failures): void {
    try {
        $test();
        echo "PASS $name\n";
    } catch (Throwable $e) {
        $failures[] = $name;
        echo "FAIL $name: " . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n";
    }
};
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'An explicitly named disposable database is required.');

$site = $app->sites->getPrimarySite();
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0];
$app->sites->setCurrentSite($site);
$priced = static fn(float $price): TicketType => new TicketType(['siteId' => $site->id, 'price' => $price]);

$case('an unchanged rounded price keeps the stored price', function() use ($check, $priced) {
    $ticketType = $priced(25.5);
    $ticketType->setPrice(['value' => '26', 'currency' => 'JPY', 'locale' => 'en-US']);
    $check($ticketType->price === 25.5, 'Posting the JPY-rounded value back must keep 25.5, got ' . var_export($ticketType->price, true) . '.');

    $ticketType = $priced(10.505);
    $ticketType->setPrice(['value' => '10.51', 'currency' => 'USD', 'locale' => 'en-US']);
    $check($ticketType->price === 10.505, 'Posting the USD-rounded value back must keep 10.505, got ' . var_export($ticketType->price, true) . '.');

    $ticketType = $priced(25.5);
    $ticketType->setPrice(['value' => '25,50', 'currency' => 'USD', 'locale' => 'de-DE']);
    $check($ticketType->price === 25.5, 'A localized unchanged value must keep 25.5.');
});

$case('a changed price is still saved', function() use ($check, $priced) {
    $ticketType = $priced(25.5);
    $ticketType->setPrice(['value' => '30', 'currency' => 'JPY', 'locale' => 'en-US']);
    $check($ticketType->price === 30.0, 'A new JPY value must be used, got ' . var_export($ticketType->price, true) . '.');

    $ticketType = $priced(10.505);
    $ticketType->setPrice(['value' => '10.50', 'currency' => 'USD', 'locale' => 'en-US']);
    $check($ticketType->price === 10.5, 'A new USD value must be used.');

    $ticketType = $priced(25.5);
    $ticketType->setPrice(['value' => '', 'currency' => 'USD']);
    $check($ticketType->price === null, 'An empty value must clear the price.');

    $ticketType = new TicketType(['siteId' => Craft::$app->getSites()->getPrimarySite()->id]);
    $ticketType->setPrice(['value' => '12.34', 'currency' => 'USD', 'locale' => 'en-US']);
    $check($ticketType->price === 12.34, 'A new ticket type must take the posted price.');
});

$case('the control panel input, which posts no currency, keeps the stored price', function() use ($check, $priced) {
    // Craft's money input posts only the value and locale, so the currency comes from the ticket type's site store.
    $ticketType = $priced(10.505);
    $shown = $ticketType->getPriceForInput();
    $check($shown !== null && (float)$shown !== 10.505, 'The fixture needs the input to show a rounded value, got ' . var_export($shown, true) . '.');
    $ticketType->setPrice(['value' => $shown, 'locale' => 'en-US']);
    $check($ticketType->price === 10.505, "Posting the shown value ($shown) back without a currency must keep 10.505, got " . var_export($ticketType->price, true) . '.');

    $ticketType = $priced(10.505);
    $ticketType->setPrice(['value' => '12', 'locale' => 'en-US']);
    $check($ticketType->price === 12.0, 'A new value posted without a currency must be used, got ' . var_export($ticketType->price, true) . '.');
});

$case('saving with the rounded input keeps the stored price', function() use ($app, $check, $site, $type) {
    $transaction = $app->db->beginTransaction();

    try {
        $event = new Event([
            'typeId' => $type->id, 'siteId' => $site->id,
            'title' => 'Ticket type price input regression', 'postDate' => new DateTime('-2 days'),
        ]);
        $check($app->elements->saveElement($event), 'The event fixture must save.');
        $ticketType = new TicketType([
            'primaryOwner' => $event, 'owner' => $event, 'siteId' => $site->id,
            'title' => 'Standard ticket', 'price' => 25.5, 'capacity' => 20,
        ]);
        $check($app->elements->saveElement($ticketType), 'The ticket type fixture must save.');

        // As the control panel posts it from a site whose store uses JPY, with only the capacity changed.
        $ticketType = TicketType::find()->id($ticketType->id)->siteId($site->id)->status(null)->one();
        $ticketType->setPrice(['value' => '26', 'currency' => 'JPY', 'locale' => 'en-US']);
        $ticketType->capacity = 21;
        $check($app->elements->saveElement($ticketType), 'The ticket type must save.');
        $stored = (new craft\db\Query())->select('price')->from('{{%events_ticket_types}}')->where(['id' => $ticketType->id])->scalar();
        $check((float)$stored === 25.5, "The stored price must stay 25.5, got $stored.");
    } finally {
        $transaction->rollBack();
    }
});

echo count($failures) ? 'FAILED ' . count($failures) . " case(s)\n" : "OK ($checks checks)\n";
exit(count($failures) ? 1 : 0);
