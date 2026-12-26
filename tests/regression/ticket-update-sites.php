<?php

use craft\helpers\StringHelper;
use craft\models\Site;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// An event type can be on several sites without being on the current one, such as the primary site the control panel and queue run on.
// Whichever site its event is opened on, the pending ticket notice has to compare what the ticket update used.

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
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_ACCEPT'] = 'application/json';
$_SERVER['REQUEST_URI'] = '/';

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
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$sites = [$app->sites->getPrimarySite(), ...array_filter($app->sites->getAllSites(), static fn($site) => !$site->primary)];

if (count($sites) < 2) {
    echo json_encode(['skipped' => 'A second site is required.']), "\n";
    return;
}

[$siteA, $siteB] = [$sites[0]->id, $sites[1]->id];
$app->sites->setCurrentSite($siteA);
$app->projectConfig->writeYamlAutomatically = false;
$newType = static function(string $name, array $siteIds, array $config = [], ?callable $layout = null) use ($check): EventType {
    $type = new EventType(['name' => $name, 'handle' => lcfirst($name) . strtolower(StringHelper::randomString(8)), ...$config]);
    $type->setSiteSettings(array_combine($siteIds, array_map(static fn(int $id) => new EventTypeSite(['siteId' => $id, 'hasUrls' => false]), $siteIds)));

    if ($layout) {
        $layout($type->getFieldLayout());
    }

    $check(Events::$plugin->getEventTypes()->saveEventType($type), "The $name event type can be saved: " . json_encode($type->getErrors()));

    return $type;
};
$transaction = $app->db->beginTransaction();

try {
    $third = new Site(['groupId' => $app->sites->getPrimarySite()->groupId, 'name' => 'Third site', 'handle' => 'third' . strtolower(StringHelper::randomString(6)), 'language' => 'fr', 'hasUrls' => false]);
    $check($app->sites->saveSite($third), 'A third site can be added: ' . json_encode($third->getErrors()));
    $siteC = $third->id;

    foreach (['on two other sites' => [$siteB, $siteC], 'on two other sites, in the other order' => [$siteC, $siteB], 'on every site' => [$siteA, $siteB, $siteC], 'on one other site' => [$siteB]] as $label => $siteIds) {
        $type = $newType('UpdateSites', $siteIds);
        $save($event = new Event(['typeId' => $type->id, 'siteId' => $siteIds[0], 'title' => $label, 'postDate' => new DateTime('-1 day')]));
        $sessions = [];

        foreach ([1, 2] as $day) {
            $save($sessions[] = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteIds[0], 'startDate' => new DateTime("2040-01-0$day 10:00"), 'endDate' => new DateTime("2040-01-0$day 12:00")]));
        }

        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteIds[0], 'title' => 'General', 'price' => 10, 'capacity' => 5]));
        // The way the queue loads it
        $update = static fn() => Event::find()->id($event->id)->site('*')->unique()->status(null)->one()->updateTickets();
        $pending = static fn(): array => array_map(static fn(int $id) => Event::find()->id($event->id)->siteId($id)->status(null)->one()->hasPendingTicketChanges(), $siteIds);
        $enabled = static fn(): int => (int)Ticket::find()->eventId($event->id)->status('enabled')->count();
        $check(!in_array(false, $pending(), true), "An event $label is pending on each of its sites at first.");
        $update();
        $check(!in_array(true, $pending(), true) && $enabled() === 2, "An event $label isn’t pending on any of its sites after an update: " . json_encode($pending()));

        foreach ($siteIds as $siteId) {
            $setSession = static function(bool $on) use ($save, $sessions, $siteId, $siteIds): void {
                $session = Session::find()->id($sessions[0]->id)->siteId($siteId)->status(null)->one();

                // Craft disables the session itself when it's only on one site
                if ($on) {
                    $session->enabled = true;
                }

                $session->setEnabledForSite(array_combine($siteIds, array_map(static fn(int $id) => $on || $id !== $siteId, $siteIds)));
                $save($session);
            };
            $setSession(false);
            $check(count(array_unique($pending())) === 1, "With a session off on site $siteId, every page of an event $label agrees: " . json_encode($pending()));
            $update();
            $check(!in_array(true, $pending(), true), "Updating an event $label clears its notice on each site, with a session off on site $siteId: " . json_encode($pending()));
            $check((int)Ticket::find()->eventId($event->id)->status(null)->count() === 2, 'Both tickets are kept.');
            $setSession(true);
            $update();
            $check(!in_array(true, $pending(), true) && $enabled() === 2, "Turning the session on again and updating clears it too, for an event $label: " . json_encode([$pending(), $enabled()]));
        }
    }
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks ticket update site checks on PHP " . PHP_VERSION . ".\n";
