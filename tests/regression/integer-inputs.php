<?php

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;

// Capacity, Allowed Qty and Seats Per Ticket are typed integer properties, so posted text is cast as it's set. Text
// that isn't a whole number ("1,000", "12.5", "unlimited") must fail validation instead of saving another number.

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
$transaction = $app->db->beginTransaction();

try {
    $event = new Event(['title' => 'Integer input fixture', 'typeId' => $type->id, 'siteId' => $siteId, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+1 day'), 'endDate' => new DateTime('+1 day +1 hour')]);
    $save($session);
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Standard', 'price' => 25, 'capacity' => 20]);
    $save($ticketType);

    $elements = [
        'event' => [fn() => Event::find()->id($event->id)->siteId($siteId)->status(null)->one(), ['capacity']],
        'session' => [fn() => Session::find()->id($session->id)->siteId($siteId)->status(null)->one(), ['capacity']],
        'ticket type' => [fn() => TicketType::find()->id($ticketType->id)->siteId($siteId)->status(null)->one(), ['capacity', 'minQty', 'maxQty', 'seatsPerTicket']],
    ];

    foreach ($elements as $name => [$load, $attributes]) {
        foreach ($attributes as $attribute) {
            foreach (['1,000', '1.000', '1 000', '12.5', 'unlimited', 'n/a'] as $input) {
                $element = $load();
                $element->setAttributes([$attribute => $input], false);
                $element->validate([$attribute]);
                $check($element->hasErrors($attribute), "$name $attribute \"$input\" fails validation, rather than saving " . var_export($element->$attribute, true) . '.');
            }

            foreach (['250' => 250, ' 40 ' => 40, '0' => 0] as $input => $expected) {
                $element = $load();
                $element->setAttributes([$attribute => (string)$input], false);
                $element->validate([$attribute]);
                $check(!$element->hasErrors($attribute) && $element->$attribute === $expected, "$name $attribute \"$input\" is accepted as $expected: " . json_encode($element->getErrors($attribute)));
            }

            // A later valid value clears an earlier invalid one.
            $element = $load();
            $element->setAttributes([$attribute => 'unlimited'], false);
            $element->setAttributes([$attribute => '5'], false);
            $element->validate([$attribute]);
            $check(!$element->hasErrors($attribute) && $element->$attribute === 5, "$name $attribute accepts a corrected value.");
        }

        // Blank capacity still means unlimited.
        $element = $load();
        $element->setAttributes(['capacity' => ''], false);
        $element->validate(['capacity']);
        $check(!$element->hasErrors('capacity') && $element->capacity === null, "$name blank capacity is accepted as unlimited.");
    }

    // A full save reports the error and keeps the stored value.
    $element = TicketType::find()->id($ticketType->id)->siteId($siteId)->status(null)->one();
    $element->setAttributes(['capacity' => '1,000'], false);
    $check(!$app->elements->saveElement($element), 'Saving a ticket type with capacity "1,000" fails.');
    $check(TicketType::find()->id($ticketType->id)->siteId($siteId)->status(null)->one()->capacity === 20, 'The stored capacity is unchanged.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks integer input checks on PHP " . PHP_VERSION . ".\n";
