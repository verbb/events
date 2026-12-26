<?php

use craft\helpers\StringHelper;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// A session or ticket type query with `hasEvent` looks for events on the sites the query is for, unless the event criteria name
// their own. An event that’s only live on one site must not bring in its sessions on another.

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
    $type = $newType('HasEventSites', [$siteA, $siteB]);
    $create = static function(string $title, array $disabledOn = []) use ($save, $siteA, $siteB, $type): int {
        $event = new Event(['typeId' => $type->id, 'siteId' => $siteA, 'title' => $title, 'postDate' => new DateTime('-1 day')]);
        $event->setEnabledForSite([$siteA => !in_array($siteA, $disabledOn), $siteB => !in_array($siteB, $disabledOn)]);
        $save($event);
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteA, 'startDate' => new DateTime('2040-01-01 10:00'), 'endDate' => new DateTime('2040-01-01 12:00')]));
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteA, 'title' => 'General', 'price' => 10, 'capacity' => 5]));

        return $event->id;
    };
    $names = [$create('Both') => 'Both', $create('Only A', [$siteB]) => 'Only A', $create('Only B', [$siteA]) => 'Only B'];
    $onA = ["Both $siteA", "Only A $siteA"];
    $onB = ["Both $siteB", "Only B $siteB"];
    $criteria = ['type' => $type->handle, 'status' => 'live'];

    foreach ([$siteA, $siteB] as $currentSiteId) {
        $app->sites->setCurrentSite($currentSiteId);
        $cases = [
            'no site' => [null, [], $currentSiteId === $siteA ? $onA : $onB],
            'the first site' => [$siteA, [], $onA],
            'the second site' => [$siteB, [], $onB],
            'a list with the second site' => [[$siteB], [], $onB],
            'every site' => ['*', [], [...$onA, ...$onB]],
            // Criteria with their own site are left alone, and an event still only brings in its rows for that site
            'every site, with events from the second' => ['*', ['siteId' => $siteB], $onB],
            'every site, with events from every site' => ['*', ['siteId' => '*'], [...$onA, ...$onB]],
            'the first site, with events from the second' => [$siteA, ['siteId' => $siteB], []],
        ];

        foreach ([Session::class, TicketType::class] as $class) {
            foreach ($cases as $label => [$siteId, $extra, $expected]) {
                foreach (['criteria' => [...$criteria, ...$extra], 'a query' => Craft::configure(Event::find(), [...$criteria, ...$extra])] as $form => $hasEvent) {
                    $query = $class::find()->siteId($siteId)->hasEvent($hasEvent);
                    $found = static function() use ($names, $query): array {
                        $found = array_map(static fn($element) => $names[$element->getPrimaryOwnerId()] . " $element->siteId", $query->all());
                        sort($found);

                        return $found;
                    };
                    sort($expected);
                    $check($found() === $expected && $found() === $expected && (int)$query->count() === count($expected), $class::pluralDisplayName() . " for $label, with $form, from site $currentSiteId: " . json_encode([$found(), $expected]));

                    if ($form === 'a query') {
                        $check($hasEvent->siteId === ($extra['siteId'] ?? null), "The event query keeps its own site for $label.");
                    }
                }
            }
        }
    }

    $app->sites->setCurrentSite($siteA);
    $twig = $app->view->renderString("{{ craft.events.sessions().site(site).hasEvent({ type: type, status: 'live' }).count() }}", ['site' => $app->sites->getSiteById($siteB)->handle, 'type' => $type->handle]);
    $check($twig === '2', "Twig finds the second site’s sessions: $twig");
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks hasEvent site checks on PHP " . PHP_VERSION . ".\n";
