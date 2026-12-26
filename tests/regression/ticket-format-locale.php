<?php

use craft\db\Query;
use craft\helpers\Session as SessionHelper;
use craft\i18n\Locale;
use craft\web\Session as WebSession;
use craft\web\View;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\Events;
use verbb\events\helpers\TicketDescriptions;
use verbb\events\helpers\TicketFormats;

// Ticket titles, SKUs and purchased ticket titles show dates in the site's language and the system time zone, whoever is
// signed in to the control panel. Craft switches control panel requests to the user's preferences, which includes the
// queue when a control panel tab runs it. It's simulated here by switching the same settings.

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
$typeId = Events::$plugin->getEventTypes()->getAllEventTypes()[0]?->id;
$check($typeId !== null, 'An event type is required.');
$site = $app->sites->getPrimarySite();
$app->sites->setCurrentSite($site);
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};

$systemTimeZone = $app->getTimeZone();
$siteLocale = $app->getLocale();
$definition = $app->getComponents()['formatter'];
$useSettings = static function(Locale $locale, string $timeZone) use ($app, $definition): void {
    $app->set('formattingLocale', $locale);
    $app->set('formatter', $definition);
    $app->setTimeZone($timeZone);
    $app->getFormatter()->timeZone = $timeZone;
};
$settings = static fn(): array => [$app->language, $app->getLocale()->id, $app->getFormattingLocale()->id, $app->getFormatter()->locale, $app->getTimeZone(), $app->getFormatter()->timeZone];

// Midday sessions, which fall on another day in the user's time zone
$date = static fn(int $day): DateTime => new DateTime("2027-03-$day 12:00", new DateTimeZone($systemTimeZone));
$otherDay = static fn(string $timeZone): string => $date(10)->setTimezone(new DateTimeZone($timeZone))->format('Y-m-d');
$userTimeZone = $otherDay('Pacific/Kiritimati') !== '2027-03-10' ? 'Pacific/Kiritimati' : 'Pacific/Pago_Pago';
$check($otherDay($userTimeZone) !== '2027-03-10', 'The fixture sessions are on another day in the user’s time zone.');
$userLocale = $app->getI18n()->getLocaleById(str_starts_with($site->language, 'sv') ? 'en-US' : 'sv');
$users = [
    'a user with a formatting locale' => [$userLocale, $systemTimeZone],
    'a user with a time zone' => [$siteLocale, $userTimeZone],
    'a user with both' => [$userLocale, $userTimeZone],
];
$siteDate = $siteLocale->getFormatter()->asDate($date(10), 'short');
$userDate = $userLocale->getFormatter()->asDate($date(10), 'short');
$check($siteDate !== $userDate, 'The fixture locales write dates differently.');

$app->request->setIsCpRequest(true);
$app->view->setTemplateMode(View::TEMPLATE_MODE_CP);
TicketFormats::$requestLanguage = $app->language;
$app->projectConfig->writeYamlAutomatically = false;
$transaction = $app->db->beginTransaction();

try {
    $type = Events::$plugin->getEventTypes()->getEventTypeById($typeId);
    $type->ticketTitleFormat = "{type.title} {session.startDate|date('short')} {session.startDate|date('Y-m-d H:i')}";
    $type->ticketSkuFormat = "{session.startDate|date('Ymd')}-{event.id}-{typeId}";
    $type->purchasedTicketTitleFormat = "{session.startDate|date('short')} {session.startDate|datetime('Y-m-d H:i')} / {ticket.title}";
    $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The event type can be saved.');
    $title = "Adult $siteDate 2027-03-10 12:00";
    $purchasedTitle = "$siteDate 2027-03-10 12:00 / $title";

    $addSession = static fn(Event $event, int $day) => $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $site->id, 'startDate' => $date($day), 'endDate' => $date($day)->modify('+2 hours')]));
    $createEvent = static function() use ($typeId, $site, $save, $addSession): array {
        $event = new Event(['title' => 'Ticket formats', 'typeId' => $typeId, 'siteId' => $site->id]);
        $save($event);
        $addSession($event, 10);
        $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $site->id, 'title' => 'Adult', 'price' => 10]);
        $save($ticketType);

        return [$event, $ticketType];
    };

    foreach ($users as $user => [$locale, $timeZone]) {
        $useSettings($siteLocale, $systemTimeZone);
        [$event, $ticketType] = $createEvent();
        $useSettings($locale, $timeZone);
        $before = $settings();
        $event->updateTickets();
        $load = static fn(): Ticket => Ticket::find()->eventId($event->id)->orderBy(['elements.id' => SORT_ASC])->status(null)->one();
        $description = static fn(int $id): string => (string)(new Query())->select('description')->from('{{%commerce_purchasables}}')->where(['id' => $id])->scalar();
        $ticket = $load();
        $check($ticket->sku === "20270310-$event->id-$ticketType->id", "A new ticket’s SKU has the site’s date for $user: $ticket->sku");
        $check($ticket->title === $title, "Its title does too for $user: $ticket->title");
        $check($description($ticket->id) === $title, "And its stored description for $user: " . $description($ticket->id));

        $app->db->createCommand()->update('{{%commerce_purchasables}}', ['description' => 'Old'], ['id' => $ticket->id])->execute();
        TicketDescriptions::sync(['eventId' => $event->id]);
        $check($description($ticket->id) === $title, "A description that’s updated has the site’s date for $user: " . $description($ticket->id));

        $ticket->resaving = true;
        $save($ticket);
        $check($ticket->sku === "20270310-$event->id-$ticketType->id", "Resaving a ticket keeps its SKU for $user: $ticket->sku");

        $purchased = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $ticket->sessionId, 'ticketId' => $ticket->id, 'ticketTypeId' => $ticketType->id, 'checkedIn' => false]);
        $save($purchased);
        $purchased = PurchasedTicket::find()->id($purchased->id)->one();
        $check($purchased->title === $purchasedTitle, "A purchased ticket’s title has the site’s date for $user: $purchased->title");
        $check($settings() === $before, "The request’s settings are left as they were for $user: " . json_encode($settings()));

        $type = $ticket->getEvent()->getType();
        $type->ticketTitleFormat = str_replace('{type.title}', '{order.email}', $format = $type->ticketTitleFormat);
        $ticket->getDescription();
        $type->ticketTitleFormat = $format;
        $check($settings() === $before, "They are after a format fails to render for $user: " . json_encode($settings()));
    }

    // Two sessions a day apart have different SKUs, even when different people generate their tickets
    $useSettings($siteLocale, $systemTimeZone);
    [$event] = $createEvent();
    $event->updateTickets();
    $addSession($event, $otherDay($userTimeZone) > '2027-03-10' ? 9 : 11);
    $useSettings($siteLocale, $userTimeZone);
    $event->updateTickets();
    $skus = Ticket::find()->eventId($event->id)->status(null)->select(['commerce_purchasables.sku'])->column();
    $check(count($skus) === 2 && count(array_unique($skus)) === 2, 'Sessions a day apart have different SKUs: ' . json_encode($skus));

    // Craft closes the session before a control panel tab's queue request runs its jobs, and it can't be read again
    $session = $app->getSession();
    $app->set('session', new class() extends WebSession {
        public function getHasSessionId(): bool
        {
            return true;
        }

        public function open(): void
        {
            throw new RuntimeException('The session is closed.');
        }
    });
    SessionHelper::reset();
    $useLanguage = static function(Locale $locale, string $timeZone) use ($app, $useSettings): void {
        $app->language = $locale->id;
        $app->set('locale', $locale);
        $useSettings($locale, $timeZone);
    };

    // An order email or PDF is a site template. It keeps its own language, with the system time zone
    $useLanguage($userLocale, $userTimeZone);
    $app->view->setTemplateMode(View::TEMPLATE_MODE_SITE);
    $before = $settings();
    $emailTicket = Ticket::find()->id($ticket->id)->status(null)->one();
    $check(str_contains($emailTicket->title, "Adult $userDate 2027-03-10 12:00"), "A title in an email keeps the email’s language: $emailTicket->title");
    TicketDescriptions::sync(['id' => $ticket->id]);
    $check($description($ticket->id) === $title, 'A description stored during that still has the site’s date: ' . $description($ticket->id));
    $check($settings() === $before, 'The email’s language is still set afterwards: ' . json_encode($settings()));

    // Send Email on the order page switches the language, then loads the order's tickets before it renders the email
    $app->view->setTemplateMode(View::TEMPLATE_MODE_CP);
    $check(str_contains($ticket->getDescription(), "Adult $userDate 2027-03-10 12:00"), 'A title loaded for an email keeps the email’s language: ' . $ticket->getDescription());

    // When it's the user's own language, titles in the control panel are in the site's
    TicketFormats::$requestLanguage = $app->language;
    $check(str_contains($ticket->getDescription(), "Adult $siteDate 2027-03-10 12:00"), 'A title in the control panel has the site’s date for a user with a language: ' . $ticket->getDescription());
    $check($settings() === $before, 'The user’s language is still set afterwards: ' . json_encode($settings()));
    TicketFormats::$requestLanguage = $siteLocale->id;
    $useLanguage($siteLocale, $systemTimeZone);

    // A ticket's date matches its event's site, as its event and session titles do, unless it's in an email
    foreach ($app->sites->getAllSites() as $otherSite) {
        $otherDate = $app->getI18n()->getLocaleById($otherSite->language)->getFormatter()->asDate($date(10), 'short');

        if ($otherDate !== $siteDate) {
            $otherEvent = clone $ticket->getEvent();
            $otherEvent->siteId = $otherSite->id;
            $otherTicket = new Ticket(['event' => $otherEvent, 'session' => $ticket->getSession(), 'type' => $ticket->getType()]);
            $check(str_contains($otherTicket->getDescription(), $otherDate), "A ticket for an event on $otherSite->name has that site’s date: " . $otherTicket->getDescription());
            $app->view->setTemplateMode(View::TEMPLATE_MODE_SITE);
            $check(str_contains($otherTicket->getDescription(), $siteDate), 'In an email, it has the email’s, even when that’s the user’s language too: ' . $otherTicket->getDescription());
            $app->view->setTemplateMode(View::TEMPLATE_MODE_CP);
        }
    }

    $app->set('session', $session);
    SessionHelper::reset();

    // Front-end requests keep the settings they have
    $app->request->setIsCpRequest(false);
    $useSettings($userLocale, $systemTimeZone);
    $check(str_contains($ticket->getDescription(), $userLocale->getFormatter()->asDate($date(10), 'short')), 'A front-end request’s own locale is still used.');
} finally {
    $transaction->rollBack();
}

echo "Passed $checks ticket format locale checks on PHP " . PHP_VERSION . ".\n";
