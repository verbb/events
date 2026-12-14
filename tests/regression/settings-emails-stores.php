<?php

use craft\commerce\models\Email;
use craft\commerce\Plugin as Commerce;
use craft\helpers\StringHelper;
use craft\web\View;
use verbb\events\Events;

// Settings > Emails must list every store's Commerce emails, so PDF tickets can be attached to emails of any store.
// Needs a second store mapped to a second site (`seed/second-site.php store`).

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
$commerce = Commerce::getInstance();
$stores = $commerce->getStores()->getAllStores();
$check($stores->count() > 1, 'A second Commerce store is required (run seed/second-site.php store).');
$app->projectConfig->writeYamlAutomatically = false;
$render = static fn() => $app->view->renderTemplate('events/settings/_panes/emails', ['settings' => Events::$plugin->getSettings()], View::TEMPLATE_MODE_CP);
$transaction = $app->db->beginTransaction();

try {
    $emails = [];

    foreach ($stores as $store) {
        $email = new Email(['storeId' => $store->id, 'name' => "$store->name ticket email " . StringHelper::randomString(6), 'subject' => 'Order {{ order.reference }}', 'recipientType' => 'customer', 'templatePath' => 'shop/_emails/order', 'enabled' => true]);
        $check($commerce->getEmails()->saveEmail($email), 'Save a fixture email for ' . $store->handle . ': ' . json_encode($email->getErrors()));
        $emails[$store->id] = $email;
    }

    $html = $render();

    foreach ($stores as $store) {
        $email = $emails[$store->id];
        $check(str_contains($html, $email->name), "The pane lists {$store->handle}’s email.");
        $check(str_contains($html, 'attachPdfToEmails[' . $email->uid . ']'), "The pane has an Attach PDF switch for {$store->handle}’s email.");
    }

    foreach ($stores as $store) {
        $check(str_contains($html, '<td>' . $store->name . '</td>'), "The pane names $store->handle for its email.");
    }

    // With no emails in the primary store, the other stores' emails still show instead of the empty state.
    $primary = $commerce->getStores()->getPrimaryStore();

    foreach ($commerce->getEmails()->getAllEmails($primary->id) as $email) {
        $check($commerce->getEmails()->deleteEmailById($email->id), 'Remove the primary store’s emails.');
    }

    $html = $render();
    $check(!str_contains($html, 'No Commerce emails yet'), 'The empty state isn’t shown while another store has emails.');

    foreach ($stores as $store) {
        if ($store->id !== $primary->id) {
            $check(str_contains($html, $emails[$store->id]->name), "The pane still lists {$store->handle}’s email.");
        }
    }
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks Settings > Emails store checks on PHP " . PHP_VERSION . ".\n";
