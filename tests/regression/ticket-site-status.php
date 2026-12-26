<?php

use craft\db\Query;
use craft\db\Table;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\Events;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// Applying ticket updates disables the tickets of a session or ticket type that's off on every site. On an event type with
// several sites, the control panel stores a status for each site and leaves the shared one on.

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
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};

$primary = $app->sites->getPrimarySite();
$other = array_values(array_filter($app->sites->getAllSites(), static fn($site) => !$site->primary))[0] ?? null;

if (!$other) {
    echo "Skipped the ticket site status checks, as the installation has a single site.\n";
    return;
}

$app->sites->setCurrentSite($primary);
$app->projectConfig->writeYamlAutomatically = false;
$transaction = $app->db->beginTransaction();

try {
    $createEvent = static function(string $handle, array $siteIds) use ($check, $save): Event {
        $type = new EventType(['name' => $handle, 'handle' => $handle]);
        $type->setSiteSettings(array_combine($siteIds, array_map(static fn($siteId) => new EventTypeSite(['siteId' => $siteId, 'hasUrls' => false]), $siteIds)));
        $check(Events::$plugin->getEventTypes()->saveEventType($type), "The $handle event type can be saved.");
        $siteId = $siteIds[0];
        $event = new Event(['title' => $handle, 'typeId' => $type->id, 'siteId' => $siteId, 'postDate' => new DateTime('-1 day')]);
        $save($event);

        foreach (['+30 days', '+31 days'] as $day) {
            $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime("$day 10:00"), 'endDate' => new DateTime("$day 12:00")]));
        }

        foreach (['Adult', 'Child'] as $title) {
            $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => $title, 'price' => 10]));
        }

        return $event;
    };
    $load = static fn(Event $event): Event => Event::find()->id($event->id)->siteId($event->siteId)->status(null)->one();
    $enabledTickets = static fn(array $where): int => (int)(new Query())->from(['events_tickets' => '{{%events_tickets}}'])->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[events_tickets.id]]')->where(['elements.enabled' => true, 'elements.dateDeleted' => null, ...$where])->count();
    // As the slideout does for an event type with several sites
    $setSites = static function($element, array $statuses) use ($save): void {
        $element = $element::find()->id($element->id)->siteId($element->siteId)->status(null)->one();
        $element->setEnabledForSite($statuses);
        $save($element);
    };
    $setShared = static function($element, bool $enabled) use ($save): void {
        $element = $element::find()->id($element->id)->siteId($element->siteId)->status(null)->one();
        $element->enabled = $enabled;
        $save($element);
    };

    $event = $createEvent('bothSites', [$primary->id, $other->id]);
    $event->updateTickets();
    [$adult, $child] = TicketType::find()->eventId($event->id)->siteId($primary->id)->status(null)->orderBy(['elements.id' => SORT_ASC])->all();
    $session = Session::find()->eventId($event->id)->siteId($primary->id)->status(null)->one();
    $check($enabledTickets(['events_tickets.eventId' => $event->id]) === 4 && !$load($event)->hasPendingTicketChanges(), 'Four tickets are enabled to start with.');

    foreach (['ticket type' => [$child, ['events_tickets.typeId' => $child->id]], 'session' => [$session, ['events_tickets.sessionId' => $session->id]]] as $name => [$element, $where]) {
        $setSites($element, [$primary->id => false, $other->id => false]);
        $check($load($event)->hasPendingTicketChanges(), "Turning a $name off on every site makes ticket updates pending.");
        $load($event)->updateTickets();
        $check($enabledTickets($where) === 0, "Its tickets are disabled when the $name is off on every site, and " . $enabledTickets($where) . ' are enabled.');
        $check($enabledTickets(['events_tickets.eventId' => $event->id]) === 2, 'The other tickets are still enabled.');
        $check(count(Ticket::find()->eventId($event->id)->all()) === 2, 'Ticket queries leave the disabled ones out.');
        $check(!$load($event)->hasPendingTicketChanges(), "Nothing is pending once they’re disabled ($name).");

        // Back on for the other site only, which doesn't change what's enabled on the primary site
        $setSites($element, [$primary->id => false, $other->id => true]);
        $check($load($event)->hasPendingTicketChanges(), "Turning a $name on for another site makes ticket updates pending.");
        $load($event)->updateTickets();
        $check($enabledTickets($where) === 2, "Its tickets are enabled again when the $name is on for another site.");
        $app->sites->setCurrentSite($other);
        $check(Ticket::find()->andWhere($where)->one()?->getStatus() !== Ticket::STATUS_DISABLED, 'They’re live on that site.');
        $app->sites->setCurrentSite($primary);
        $check(Ticket::find()->andWhere($where)->one()?->getStatus() === Ticket::STATUS_DISABLED, 'They’re disabled on the primary site.');
        $setSites($element, [$primary->id => true, $other->id => true]);
        $load($event)->updateTickets();
        $check($enabledTickets(['events_tickets.eventId' => $event->id]) === 4 && !$load($event)->hasPendingTicketChanges(), 'Every ticket is enabled again once it’s on for both.');
    }

    // A session and ticket type that are never on together
    $setSites($child, [$primary->id => false, $other->id => true]);
    $setSites($session, [$primary->id => true, $other->id => false]);
    $load($event)->updateTickets();
    $check($enabledTickets(['events_tickets.sessionId' => $session->id, 'events_tickets.typeId' => $child->id]) === 0, 'A ticket is disabled when its session and ticket type aren’t on for the same site.');
    $check($enabledTickets(['events_tickets.eventId' => $event->id]) === 3, 'The rest stay enabled.');

    // The shared status still counts, as code and event types with one site use it
    $setShared($adult, false);
    $load($event)->updateTickets();
    $check($enabledTickets(['events_tickets.typeId' => $adult->id]) === 0, 'Turning the shared status off disables the tickets.');

    // Removing a site from the event type resaves its events, but not their sessions and ticket types, so those keep a
    // status for that site. It no longer counts, as the event isn't on that site.
    $event = $createEvent('removedSite', [$primary->id, $other->id]);
    $event->updateTickets();
    $child = TicketType::find()->eventId($event->id)->siteId($primary->id)->status(null)->orderBy(['elements.id' => SORT_DESC])->one();
    $setSites($child, [$primary->id => false, $other->id => true]);
    $load($event)->updateTickets();
    $check($enabledTickets(['events_tickets.typeId' => $child->id]) === 2, 'The ticket type is still on for the other site.');
    $type = $event->getType();
    $type->setSiteSettings(array_intersect_key($type->getSiteSettings(), [$primary->id => true]));
    $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The event type can be taken off the other site.');
    $save($load($event));
    $check($load($event)->hasPendingTicketChanges(), 'Removing the only site a ticket type is on for makes ticket updates pending.');
    $load($event)->updateTickets();
    $check($enabledTickets(['events_tickets.typeId' => $child->id]) === 0, 'Its tickets are disabled, and ' . $enabledTickets(['events_tickets.typeId' => $child->id]) . ' are enabled.');
    $check($enabledTickets(['events_tickets.eventId' => $event->id]) === 2 && !$load($event)->hasPendingTicketChanges(), 'The other tickets stay enabled, and nothing is pending.');

    foreach (['primaryOnly' => $primary, 'otherOnly' => $other] as $handle => $site) {
        $event = $createEvent($handle, [$site->id]);
        $event->updateTickets();
        $child = TicketType::find()->eventId($event->id)->siteId($site->id)->status(null)->orderBy(['elements.id' => SORT_DESC])->one();
        $session = Session::find()->eventId($event->id)->siteId($site->id)->status(null)->one();
        $check($enabledTickets(['events_tickets.eventId' => $event->id]) === 4, "Four tickets are enabled to start with ($handle).");

        foreach ([$child, $session] as $element) {
            $setShared($element, false);
            $check($load($event)->hasPendingTicketChanges(), "Turning it off makes ticket updates pending ($handle).");
            $load($event)->updateTickets();
            $check($enabledTickets(['events_tickets.eventId' => $event->id]) === 2, "Applying them disables its tickets ($handle), and " . $enabledTickets(['events_tickets.eventId' => $event->id]) . ' are enabled.');
            $check(!$load($event)->hasPendingTicketChanges(), "Nothing is pending afterwards ($handle).");
            $setShared($element, true);
            $check($load($event)->hasPendingTicketChanges(), "Turning it on again makes them pending ($handle).");
            $load($event)->updateTickets();
            $check($enabledTickets(['events_tickets.eventId' => $event->id]) === 4 && !$load($event)->hasPendingTicketChanges(), "And applying them enables its tickets ($handle).");
        }
    }
} finally {
    $transaction->rollBack();
}

echo "Passed $checks ticket site status checks on PHP " . PHP_VERSION . ".\n";
