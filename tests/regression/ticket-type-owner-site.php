<?php

use craft\db\Query;
use craft\db\Table;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;
use verbb\events\Events;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// The `owner` and `primaryOwner` ticket type params use the event's site, as the session ones do. Otherwise the content
// comes from the current site, and saving a ticket type found with `owner` writes it over the event's site.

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

$siteA = $app->sites->getPrimarySite();
$siteB = null;

foreach ($app->sites->getAllSites() as $site) {
    if (!$site->primary) {
        $siteB = $site;
        break;
    }
}

if (!$siteB) {
    echo json_encode(['skipped' => 'A second site is required.']), "\n";
    return;
}

$app->projectConfig->writeYamlAutomatically = false;
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$service = Events::$plugin->getEventTypes();
$newType = static function(string $name, array $sites) use ($service, $check): EventType {
    $handle = 'ownerSite' . $name . random_int(1000, 9999);
    $eventType = new EventType(['name' => $handle, 'handle' => $handle]);
    $eventType->setSiteSettings(array_combine(array_column($sites, 'id'), array_map(static fn($site) => new EventTypeSite(['siteId' => $site->id, 'hasUrls' => false]), $sites)));
    $check($service->saveEventType($eventType), "The $name event type can be saved.");

    return $service->getEventTypeByHandle($handle);
};
// Creates an event with a session and a ticket type, titled by site, and returns the event and ticket type IDs.
$newEvent = static function(EventType $eventType, array $sites) use ($save): array {
    $event = new Event(['title' => 'Owner site', 'typeId' => $eventType->id, 'siteId' => $sites[0]->id, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $sites[0]->id, 'startDate' => new DateTime('+1 month 10:00'), 'endDate' => new DateTime('+1 month 12:00')]));
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $sites[0]->id, 'title' => "Type on {$sites[0]->handle}", 'price' => 25, 'capacity' => 20]);
    $save($ticketType);

    foreach (array_slice($sites, 1) as $site) {
        $other = TicketType::find()->id($ticketType->id)->siteId($site->id)->status(null)->one();
        $other->title = "Type on $site->handle";
        $save($other);
    }

    return [$event->id, $ticketType->id];
};
$titles = static fn($query): array => array_map(static fn(TicketType $type) => "$type->title/$type->siteId", $query->all());
$transaction = $app->db->beginTransaction();

try {
    [$both, $bothTicketType] = $newEvent($newType('Both', [$siteA, $siteB]), [$siteA, $siteB]);
    [$onlyB] = $newEvent($newType('OnlyB', [$siteB]), [$siteB]);

    foreach ([$siteA, $siteB] as $current) {
        foreach ([$siteA, $siteB] as $site) {
            $app->sites->setCurrentSite($current);
            $event = Event::find()->id($both)->siteId($site->id)->one();
            $expected = ["Type on $site->handle/$site->id"];
            $label = "with an event from $site->handle, on $current->handle";

            foreach (['owner', 'primaryOwner'] as $param) {
                $got = $titles(TicketType::find()->$param($event));
                $check($got === $expected, "`$param()` $label: " . json_encode($got));
                $got = $titles(Craft::configure(TicketType::find(), [$param => $event]));
                $check($got === $expected, "The `$param` criteria $label: " . json_encode($got));
                $twig = $app->view->renderString("{{ craft.events.ticketTypes().$param(event).all()|map(t => t.title)|join }}", ['event' => $event]);
                $check($twig === "Type on $site->handle", "Twig `$param` $label: $twig");
                $check(Session::find()->$param($event)->one()?->siteId === $site->id, "Sessions do the same for `$param` $label.");
            }
        }
    }

    // An event type that isn't on the current site.
    $app->sites->setCurrentSite($siteA);
    $event = Event::find()->id($onlyB)->siteId($siteB->id)->one();
    $check($titles(TicketType::find()->owner($event)) === ["Type on $siteB->handle/$siteB->id"], '`owner()` finds the ticket types of an event that’s only on the second site.');
    $check($titles(TicketType::find()->primaryOwner($event)) === ["Type on $siteB->handle/$siteB->id"], '`primaryOwner()` finds them too.');

    // IDs don't carry a site, so the current one is used. A site that's set afterwards wins.
    $event = Event::find()->id($both)->siteId($siteB->id)->one();
    $check($titles(TicketType::find()->owner($both)) === ["Type on $siteA->handle/$siteA->id"] && $titles(TicketType::find()->primaryOwner($both)) === ["Type on $siteA->handle/$siteA->id"], 'An event ID keeps the current site.');
    $check($titles(TicketType::find()->event($event)) === ["Type on $siteA->handle/$siteA->id"], '`event()` only matches the ID, as documented.');
    $check($titles(TicketType::find()->primaryOwner($event)->siteId($siteA->id)) === ["Type on $siteA->handle/$siteA->id"], 'A site set after the event is used.');

    // Saving what `owner()` found keeps each site's own title.
    foreach (['owner', 'primaryOwner'] as $param) {
        foreach (TicketType::find()->$param($event)->all() as $ticketType) {
            $ticketType->capacity = 30;
            $save($ticketType);
        }

        $stored = (new Query())->from(Table::ELEMENTS_SITES)->where(['elementId' => $bothTicketType])->indexBy('siteId')->orderBy(['siteId' => SORT_ASC])->select(['title', 'siteId'])->column();
        $check($stored == [$siteA->id => "Type on $siteA->handle", $siteB->id => "Type on $siteB->handle"], "Saving a ticket type found with `$param()` keeps both titles: " . json_encode($stored));
    }
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks ticket type owner site checks on PHP " . PHP_VERSION . ".\n";
