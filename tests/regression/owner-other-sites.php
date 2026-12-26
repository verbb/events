<?php

use craft\helpers\StringHelper;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// Sessions and ticket types found with `owner(event)` can be asked for on other sites. Each result has to keep its own site, as saving
// it would otherwise write one site’s content over another’s.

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
    $type = $newType('OwnerSites', [$siteA, $siteB]);
    $save($event = new Event(['typeId' => $type->id, 'siteId' => $siteA, 'title' => 'Owner sites', 'postDate' => new DateTime('-1 day')]));

    foreach ([1, 2, 3] as $day) {
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteA, 'startDate' => new DateTime("2040-01-0$day 10:00"), 'endDate' => new DateTime("2040-01-0$day 12:00")]));
        $save($ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteA, 'title' => "Type $day A", 'price' => 10, 'capacity' => 5]));
        $other = TicketType::find()->id($ticketType->id)->siteId($siteB)->status(null)->one();
        $other->title = "Type $day B";
        $save($other);
    }

    $titles = static fn(): array => array_map(static fn(int $id) => TicketType::find()->eventId($event->id)->siteId($id)->status(null)->orderBy('elements.id')->select('elements_sites.title')->column(), [$siteA, $siteB]);
    $expectedTitles = $titles();
    $check($expectedTitles === [['Type 1 A', 'Type 2 A', 'Type 3 A'], ['Type 1 B', 'Type 2 B', 'Type 3 B']], 'The fixture has a title for each site: ' . json_encode($expectedTitles));
    $app->db->enableProfiling = true;
    $logger = Yii::getLogger();
    $logger->flushInterval = PHP_INT_MAX;

    foreach ([$siteA, $siteB] as $eventSiteId) {
        $owner = Event::find()->id($event->id)->siteId($eventSiteId)->status(null)->one();

        foreach ([Session::class, TicketType::class] as $class) {
            $name = $class::pluralLowerDisplayName();

            foreach (['owner', 'primaryOwner'] as $param) {
                $list = static fn($query): array => array_map(static fn($element) => [$element->id, $element->siteId, $element->title, $element->getOwner()->id, $element->getOwner()->siteId], $query->status(null)->orderBy('elements.id, elements_sites.siteId')->all());

                foreach (['*', $siteA, $siteB, [$siteA, $siteB]] as $siteId) {
                    $actual = $list($class::find()->$param($owner)->siteId($siteId));
                    $expected = $list($class::find()->ownerId($event->id)->siteId($siteId));
                    $check($actual === $expected && count($actual) === (is_numeric($siteId) ? 3 : 6), "$param() finds $name on " . json_encode($siteId) . ' with their own site and event, for an event from site ' . $eventSiteId . ': ' . json_encode([$actual, $expected]));
                }
            }

            $check($class::find()->owner($owner)->siteId($eventSiteId)->one()->getOwner() === $owner, "On the event’s own site, $name share the event they were given.");

            // The event is loaded once for the other site, not once for each result
            $count = static function(string $param, mixed $siteId) use ($class, $logger, $owner): int {
                $run = static fn() => array_map(static fn($element) => $element->getOwner(), $class::find()->$param($owner)->siteId($siteId)->status(null)->all());
                $run();
                $logger->messages = [];
                $run();

                return $logger->getDbProfiling()[0];
            };
            $check($count('owner', $eventSiteId) === 1 && $count('owner', '*') <= 2, "Finding $name takes one query on the event’s site, and one more for the other site: " . json_encode([$count('owner', $eventSiteId), $count('owner', '*')]));
        }

        foreach (TicketType::find()->owner($owner)->siteId('*')->status(null)->all() as $ticketType) {
            $ticketType->capacity = 20 + $eventSiteId;
            $save($ticketType);
        }

        $check($titles() === $expectedTitles, 'Saving every result keeps the title on each site: ' . json_encode($titles()));
    }

    // A draft shares its event's sessions and ticket types until they're changed, and has its own ID on every site
    $draft = $app->drafts->createDraft(Event::find()->id($event->id)->siteId($siteA)->status(null)->one(), 1);

    foreach ([Session::class, TicketType::class] as $class) {
        $owners = array_map(static fn($element) => [$element->siteId, $element->getOwner()->id, $element->getOwner()->siteId], $class::find()->owner($draft)->siteId('*')->status(null)->orderBy('elements.id, elements_sites.siteId')->all());
        $check($owners === array_merge(...array_fill(0, 3, [[$siteA, $draft->id, $siteA], [$siteB, $draft->id, $siteB]])), 'A draft’s ' . $class::pluralLowerDisplayName() . ' have the draft from their own site: ' . json_encode($owners));
    }

    // Reusing a query with another event
    $save($second = new Event(['typeId' => $type->id, 'siteId' => $siteA, 'title' => 'Second', 'postDate' => new DateTime('-1 day')]));
    $save(new Session(['primaryOwner' => $second, 'owner' => $second, 'siteId' => $siteA, 'startDate' => new DateTime('2040-02-01 10:00'), 'endDate' => new DateTime('2040-02-01 12:00')]));
    $query = Session::find()->owner($event)->siteId('*')->status(null);
    $query->all();
    $owners = array_map(static fn(Session $session) => [$session->getOwner()->id, $session->getOwner()->siteId === $session->siteId], $query->owner($second)->siteId('*')->all());
    $check($owners === [[$second->id, true], [$second->id, true]], 'A query given another event uses that event: ' . json_encode($owners));
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks owner site checks on PHP " . PHP_VERSION . ".\n";
