<?php

use craft\db\Query;
use craft\db\Table;
use craft\helpers\StringHelper;
use craft\queue\jobs\UpdateSearchIndex;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\models\OccurrenceRange;

// A session gets a placeholder title while it's validated, and its real title once it's saved. The placeholder must not be
// left behind when a custom range skips the edited session, or be indexed when a session is restored. Every site the
// session is on is checked.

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
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteIds = array_map('intval', array_keys($type->getSiteSettings()));
$siteId = $siteIds[0];
$app->sites->setCurrentSite($siteId);
$commerce = $app->plugins->isPluginEnabled('commerce');

$titles = static fn(int $id): array => (new Query())->select(['title', 'siteId'])->from(Table::ELEMENTS_SITES)->where(['elementId' => $id])->indexBy('siteId')->column();
$keywords = static fn(int $id): array => array_map('trim', (new Query())->select(['keywords', 'siteId'])->from(Table::SEARCHINDEX)->where(['elementId' => $id, 'attribute' => 'title'])->indexBy('siteId')->column());
$load = static fn(int $id): Session => Session::find()->id($id)->siteId($siteId)->status(null)->one();
$index = static fn(int $id) => (new UpdateSearchIndex(['elementType' => Session::class, 'elementId' => $id, 'siteId' => '*']))->execute($app->getQueue());

$transaction = $app->db->beginTransaction();

try {
    $type->sessionTitleFormat = 'Starts {startDate|date("Y-m-d H:i")}';
    $type->ticketTitleFormat = '{type.title} - {session.title}';

    // An event with a series of three daily sessions and generated tickets
    $series = static function(string $title) use ($type, $siteId, $save): array {
        $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-1 day')]);
        $save($event);
        $groupUid = StringHelper::UUID();
        $ids = [];

        foreach ([1, 2, 3] as $day) {
            $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'groupUid' => $groupUid, 'startDate' => new DateTime("2027-03-0$day 10:00"), 'endDate' => new DateTime("2027-03-0$day 12:00")]);
            $save($session);
            $ids[] = (int)$session->id;
        }

        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 25, 'capacity' => 20]));
        $event->updateTickets();

        return [$event, $ids];
    };
    $range = static fn(string $start, string $end, ?int $offset = null) => new OccurrenceRange(['type' => OccurrenceRange::TYPE_CUSTOM, 'startDate' => new DateTime($start), 'endDate' => new DateTime($end), 'startDateOffset' => $offset, 'endDateOffset' => $offset]);
    $description = static fn(int $id): string => (string)(new Query())->select(['description'])->from('{{%commerce_purchasables}}')->where(['id' => Ticket::find()->sessionId($id)->status(null)->one()?->id])->scalar();
    $expected = static fn(string $title): array => array_fill_keys($siteIds, $title);
    $sorted = static function(array $values): array {
        ksort($values);

        return $values;
    };
    $expect = static fn(array $actual, string $title, string $message) => $check($sorted($actual) === $sorted($expected($title)), $message . ': ' . json_encode($actual));

    // The range leaves out the edited session, so its own changes aren't kept and neither is a new title
    [, $ids] = $series('Placeholder titles (outside)');
    $session = $load($ids[0]);
    $session->capacity = 15;
    $session->startDate = new DateTime('2027-03-01 11:00');
    $session->occurrenceRange = $range('2027-03-02', '2027-03-04');
    $save($session);
    $expect($titles($ids[0]), 'Starts 2027-03-01 10:00', 'A session outside the range keeps its title');
    $check($session->title === 'Starts 2027-03-01 10:00', 'The saved session has its title: ' . $session->title);
    $check($load($ids[0])->startDate->format('H:i') === '10:00' && $load($ids[0])->capacity === null, 'A session outside the range keeps its own dates and capacity.');
    $check($load($ids[1])->capacity === 15 && $load($ids[2])->capacity === 15, 'The sessions in the range get the change.');

    if ($commerce) {
        $check($description($ids[0]) === 'Adult - Starts 2027-03-01 10:00', 'Its ticket keeps its name in Commerce: ' . $description($ids[0]));
    }

    // Nothing changed, so the range has nothing to save
    $session = $load($ids[0]);
    $session->occurrenceRange = $range('2027-03-01', '2027-03-04');
    $save($session);
    $expect($titles($ids[0]), 'Starts 2027-03-01 10:00', 'Saving a custom range without a change keeps the title');

    // The range includes the edited session, which moves with it
    [, $ids] = $series('Placeholder titles (inside)');
    $session = $load($ids[0]);
    $session->startDate = new DateTime('2027-03-01 11:00');
    $session->endDate = new DateTime('2027-03-01 13:00');
    $session->occurrenceRange = $range('2027-03-01', '2027-03-03', 3600);
    $save($session);
    $expect($titles($ids[0]), 'Starts 2027-03-01 11:00', 'A session in the range gets the title for its new time');
    $check($session->title === 'Starts 2027-03-01 11:00', 'The saved session has its new title: ' . $session->title);
    $expect($titles($ids[1]), 'Starts 2027-03-02 11:00', 'So do the others in the range');
    $expect($titles($ids[2]), 'Starts 2027-03-03 10:00', 'A session after the range keeps its title');

    if ($commerce) {
        $check($description($ids[0]) === 'Adult - Starts 2027-03-01 11:00', 'Its ticket gets the new name in Commerce: ' . $description($ids[0]));
    }

    // Restoring a session on its own, then an event with its sessions
    [$event, $ids] = $series('Placeholder titles (restore)');
    array_map($index, $ids);
    $words = static fn(int $day): string => "starts 2027 03 0$day 10 00";
    $expect($keywords($ids[0]), $words(1), 'The session is indexed by its title');
    $check($app->elements->deleteElement($load($ids[0])), 'The session can be trashed.');
    $check($app->elements->restoreElement(Session::find()->id($ids[0])->siteId($siteId)->status(null)->trashed()->one()), 'The session can be restored.');
    $expect($keywords($ids[0]), $words(1), 'A restored session is indexed by its title');
    $expect($titles($ids[0]), 'Starts 2027-03-01 10:00', 'A restored session keeps its title');

    $check($app->elements->deleteElement($event), 'The event can be trashed.');
    $check($app->elements->restoreElement(Event::find()->id($event->id)->siteId($siteId)->status(null)->trashed()->one()), 'The event can be restored.');

    foreach ($ids as $i => $id) {
        $expect($keywords($id), $words($i + 1), 'A session restored with its event is indexed by its title');
    }

    // An ordinary save still indexes the session by its new title
    $session = $load($ids[2]);
    $session->startDate = new DateTime('2027-03-05 10:00');
    $session->endDate = new DateTime('2027-03-05 12:00');
    $session->updateSearchIndexImmediately = true;
    $save($session);
    $check(($keywords($ids[2])[$siteId] ?? null) === $words(5), 'A moved session is indexed by its new title: ' . json_encode($keywords($ids[2])));
} finally {
    $transaction->rollBack();
}

echo json_encode(['checks' => $checks, 'sites' => count($siteIds), 'commerce' => $commerce]), "\n";
