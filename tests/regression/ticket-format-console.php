<?php

use craft\db\Query;
use craft\db\Table;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\Events;
use verbb\events\helpers\TicketDescriptions;

// Craft runs console commands and queue workers in `en-US`, whatever the primary site's language is. Ticket descriptions
// and SKUs that are stored there must still have the site's dates. Titles that aren't stored keep the current language, as
// a worker switches to the order's language to send its emails. Runs inside a rolled-back transaction.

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
$typeId = Events::$plugin->getEventTypes()->getAllEventTypes()[0]?->id;
$check($typeId !== null, 'An event type is required.');
$site = $app->sites->getPrimarySite();
$app->sites->setCurrentSite($site);

$date = new DateTime('2027-03-05 12:00', new DateTimeZone($app->getTimeZone()));
$dates = static function(string $language) use ($app, $date): array {
    $formatter = $app->getI18n()->getLocaleById($language)->getFormatter();

    return [$formatter->asDate($date, 'short'), $formatter->asDate($date, 'php:F')];
};
$settings = static fn(): array => [$app->language, $app->getLocale()->id, $app->getFormattingLocale()->id, $app->getFormatter()->locale, $app->getTimeZone(), $app->getFormatter()->timeZone];
$description = static fn(int $id): string => (string)(new Query())->select('description')->from('{{%commerce_purchasables}}')->where(['id' => $id])->scalar();
$sku = static fn(int $id): string => (string)(new Query())->select('sku')->from('{{%commerce_purchasables}}')->where(['id' => $id])->scalar();
$keywords = static fn(int $id, string $attribute): string => (string)(new Query())->select('keywords')->from(Table::SEARCHINDEX)->where(['elementId' => $id, 'attribute' => $attribute])->scalar();
$normalize = static fn(string $text): string => trim(craft\helpers\Search::normalizeKeywords($text));

$app->projectConfig->writeYamlAutomatically = false;
$transaction = $app->db->beginTransaction();

try {
    $type = Events::$plugin->getEventTypes()->getEventTypeById($typeId);
    $type->ticketTitleFormat = "{type.title} {session.startDate|date('short')}";
    $type->ticketSkuFormat = "{title}-{session.startDate|date('F')}-{event.id}-{typeId}";
    $type->purchasedTicketTitleFormat = '{ticket.title}';
    $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The event type can be saved.');

    foreach (['de', 'en-US'] as $language) {
        $site->language = $language;
        [$shortDate, $month] = $dates($language);
        $check($app->language === 'en-US', 'The command runs in Craft’s source language.');
        $before = $settings();

        $event = new Event(['typeId' => $typeId, 'siteId' => $site->id, 'title' => 'Console formats', 'postDate' => new DateTime('-1 day')]);
        $save($event);
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $site->id, 'startDate' => clone $date, 'endDate' => (clone $date)->modify('+2 hours')]));
        $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $site->id, 'title' => 'Adult', 'price' => 10]);
        $save($ticketType);
        Event::find()->id($event->id)->status(null)->one()->updateTickets();
        $load = static fn(): Ticket => Ticket::find()->eventId($event->id)->status(null)->one();
        $ticket = $load();
        $expectedSku = "Adult $shortDate-$month-$event->id-$ticketType->id";

        $check($description($ticket->id) === "Adult $shortDate", "A new ticket’s description has the site’s date ($language): " . $description($ticket->id));
        $check($sku($ticket->id) === $expectedSku, "Its SKU has the site’s date and month ($language): " . $sku($ticket->id));

        $app->db->createCommand()->update('{{%commerce_purchasables}}', ['description' => 'Old'], ['id' => $ticket->id])->execute();
        TicketDescriptions::sync(['eventId' => $event->id]);
        $check($description($ticket->id) === "Adult $shortDate", "A description that’s updated has the site’s date ($language): " . $description($ticket->id));

        $app->db->createCommand()->update('{{%commerce_purchasables}}', ['description' => 'Old', 'sku' => 'old'], ['id' => $ticket->id])->execute();
        $ticket = $load();
        $ticket->resaving = true;
        $save($ticket);
        $check($description($ticket->id) === "Adult $shortDate" && $sku($ticket->id) === $expectedSku, "So do a resaved ticket’s description and SKU ($language): " . $description($ticket->id) . ', ' . $sku($ticket->id));

        $purchased = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $ticket->sessionId, 'ticketId' => $ticket->id, 'ticketTypeId' => $ticketType->id, 'checkedIn' => false]);
        $save($purchased);
        $app->search->indexElementAttributes($load(), []);
        $app->search->indexElementAttributes(PurchasedTicket::find()->id($purchased->id)->one(), []);
        $check(trim($keywords($ticket->id, 'description')) === $normalize("Adult $shortDate"), "A ticket is indexed by the same text ($language): " . $keywords($ticket->id, 'description'));
        $check(trim($keywords($purchased->id, 'ticket')) === $normalize("Adult $shortDate"), "So is a purchased ticket ($language): " . $keywords($purchased->id, 'ticket'));
        $check($settings() === $before, "The command’s own settings are left as they were ($language): " . json_encode($settings()));

        // Titles that aren't stored, as in an order email
        $check($load()->getDescription() === 'Adult ' . $dates('en-US')[0], 'A title that isn’t stored keeps the command’s language: ' . $load()->getDescription());
        $app->language = 'fr';
        $app->set('formattingLocale', $app->getI18n()->getLocaleById('fr'));
        $app->set('formatter', $definition = $app->getComponents()['formatter']);
        $check($load()->getDescription() === 'Adult ' . $dates('fr')[0], 'Or the order’s language: ' . $load()->getDescription());
        $app->language = 'en-US';
        $app->set('formattingLocale', $app->getI18n()->getLocaleById('en-US'));
        $app->set('formatter', $definition);
    }
} finally {
    $transaction->rollBack();
}

echo "Passed $checks console ticket format checks on PHP " . PHP_VERSION . ".\n";
