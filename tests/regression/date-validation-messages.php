<?php

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;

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
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$app->language = 'en-US';
$transaction = $app->db->beginTransaction();

try {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Date validation messages', 'postDate' => new DateTime('-1 day')]);
    $check($app->elements->saveElement($event), 'Save the fixture event.');

    // End before start: both errors must state the rule the validation enforces.
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('2027-01-10 18:00'), 'endDate' => new DateTime('2027-01-10 17:00')]);
    $session->setScenario(Session::SCENARIO_LIVE);
    $check(!$session->validate(), 'A session ending before it starts must not validate.');
    $check($session->getErrors('startDate') === ['Start Date must be before End Date'], 'Start Date error: ' . json_encode($session->getErrors('startDate')));
    $check($session->getErrors('endDate') === ['End Date must be after Start Date'], 'End Date error: ' . json_encode($session->getErrors('endDate')));

    $session->endDate = new DateTime('2027-01-10 19:00');
    $session->clearErrors();
    $session->validate();
    $check(!$session->hasErrors('startDate') && !$session->hasErrors('endDate'), 'A session ending after it starts has no date errors.');

    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'General', 'price' => 10, 'availableFrom' => new DateTime('2027-02-01'), 'availableTo' => new DateTime('2027-01-01')]);
    $ticketType->setScenario(TicketType::SCENARIO_LIVE);
    $check(!$ticketType->validate(), 'A ticket type available to before available from must not validate.');
    $check($ticketType->getErrors('availableFrom') === ['Available From must be before Available To'], 'Available From error: ' . json_encode($ticketType->getErrors('availableFrom')));
    $check($ticketType->getErrors('availableTo') === ['Available To must be after Available From'], 'Available To error: ' . json_encode($ticketType->getErrors('availableTo')));

    $ticketType->availableTo = new DateTime('2027-03-01');
    $ticketType->clearErrors();
    $ticketType->validate();
    $check(!$ticketType->hasErrors('availableFrom') && !$ticketType->hasErrors('availableTo'), 'A valid availability window has no date errors.');

    // The source strings are translatable: the English translation file must define the corrected keys.
    $translations = require Events::getInstance()->getBasePath() . '/translations/en/events.php';
    $check(($translations['End Date must be after Start Date'] ?? null) === 'End Date must be after Start Date' && ($translations['Available To must be after Available From'] ?? null) === 'Available To must be after Available From', 'The English translations must define the corrected messages.');
} finally {
    $transaction->rollBack();
}

echo "Date validation message regression checks passed: $checks\n";
