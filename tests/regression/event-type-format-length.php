<?php

use verbb\events\Events;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// An event type's title and SKU formats are stored in columns that hold 255 characters, so a longer one gives a validation
// message rather than a database error.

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
// Project config changes stay in memory: this script never ends a request, and the database rows roll back.
$app->projectConfig->writeYamlAutomatically = false;

$service = Events::$plugin->getEventTypes();
$siteId = $app->sites->getPrimarySite()->id;
$handle = 'formatLength' . random_int(1000, 9999);
$labels = [
    'sessionTitleFormat' => 'Session Title Format',
    'ticketTitleFormat' => 'Ticket Title Format',
    'ticketSkuFormat' => 'Ticket SKU Format',
    'purchasedTicketTitleFormat' => 'Purchased Ticket Title Format',
];
// The limit is in characters, not bytes, so this pads the format with a multibyte one.
$format = static fn(int $length): string => '{id}' . str_repeat('–', $length - 4);
$transaction = $app->db->beginTransaction();

try {
    $type = new EventType(['name' => 'Format length', 'handle' => $handle]);
    $type->setSiteSettings([$siteId => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false])]);
    $check($service->saveEventType($type), 'An event type saves.');

    foreach ($labels as $attribute => $label) {
        $type = $service->getEventTypeByHandle($handle);
        $type->$attribute = $format(256);

        try {
            $saved = $service->saveEventType($type);
        } catch (Throwable $e) {
            throw new RuntimeException("A $label with 256 characters gives a database error: " . $e->getMessage());
        }

        $check(!$saved && $type->getErrors($attribute) === ["$label should contain at most 255 characters."], "A $label with 256 characters gives a validation message: " . json_encode($type->getErrors()));

        // The refused value is still on the cached model
        $type->clearErrors();
        $type->$attribute = $format(255);
        $check($service->saveEventType($type), "A $label with 255 characters saves: " . json_encode($type->getErrors()));
        $check($service->getEventTypeByHandle($handle)->$attribute === $format(255), "All 255 characters of the $label are stored.");
    }
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks event type format length checks on PHP " . PHP_VERSION . ".\n";
