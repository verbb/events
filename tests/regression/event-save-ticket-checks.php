<?php

use craft\base\Element;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\StringHelper;
use craft\queue\jobs\UpdateSearchIndex;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\models\OccurrenceRange;
use yii\base\Event as YiiEvent;
use yii\queue\PushEvent;
use yii\queue\Queue;

// Applying an event draft with a session change, or changing every occurrence, saves all of the sessions. The names
// Commerce stores for their tickets are checked together afterwards, instead of once for each session. A session saved on
// its own, a save that fails and other events saved at the same time still end with the right names.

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
$_SERVER['HTTP_ACCEPT'] = 'application/json';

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

// Project config changes stay in memory: this script never ends a request, and the database rows roll back.
$app->projectConfig->writeYamlAutomatically = false;
$user = User::find()->admin()->one();
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($user && $type, 'An admin and an event type are required.');
$app->user->setIdentity($user);
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);

$find = static fn(int $id) => Event::find()->id($id)->siteId($siteId)->drafts(null)->provisionalDrafts(null)->status(null)->one();
$findSession = static fn(int $id) => Session::find()->id($id)->siteId($siteId)->status(null)->one();
$makeEvent = static function(string $title, int $sessionCount) use ($save, $type, $siteId, $find): array {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $groupUid = StringHelper::UUID();
    $sessionIds = [];

    for ($i = 0; $i < $sessionCount; $i++) {
        $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'groupUid' => $groupUid, 'startDate' => new DateTime('2030-01-10 10:00 +' . $i . ' days'), 'endDate' => new DateTime('2030-01-10 12:00 +' . $i . ' days')]);
        $save($session);
        $sessionIds[] = $session->id;
    }

    foreach (['Adult', 'Child'] as $ticketType) {
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => $ticketType, 'price' => 30, 'capacity' => 10]));
    }

    $find($event->id)->updateTickets();

    return [$event->id, $sessionIds];
};

// How many of an event's tickets have a stored name that isn't their current one
$outdated = static function(int $eventId): int {
    $tickets = Ticket::find()->eventId($eventId)->status(null)->all();
    $stored = (new Query())->select(['description', 'id'])->from('{{%commerce_purchasables}}')->where(['id' => array_column($tickets, 'id')])->indexBy('id')->column();

    return $tickets ? count(array_filter($tickets, fn(Ticket $ticket) => $stored[$ticket->id] !== $ticket->getDescription())) : -1;
};
$names = static fn(int $eventId): array => (new Query())->select(['p.description', 'p.id'])->from(['p' => '{{%commerce_purchasables}}'])->innerJoin(['t' => '{{%events_tickets}}'], '[[t.id]] = [[p.id]]')->where(['t.eventId' => $eventId])->orderBy(['p.id' => SORT_ASC])->indexBy('id')->column();
$setName = static fn(int $eventId, string $name) => $app->db->createCommand()->update('{{%commerce_purchasables}}', ['description' => $name], ['id' => array_key_first($names($eventId))])->execute();

// Each check reads the stored names of up to 100 tickets in one statement. Also counts the search index jobs queued.
$app->db->enableProfiling = true;
$logger = Yii::getLogger();
$logger->flushInterval = PHP_INT_MAX;
$jobs = 0;
YiiEvent::on(Queue::class, Queue::EVENT_AFTER_PUSH, static function(PushEvent $event) use (&$jobs): void {
    $jobs += $event->job instanceof UpdateSearchIndex && $event->job->elementType === Ticket::class ? 1 : 0;
});
$count = static function(callable $run) use ($logger, &$jobs): array {
    $logger->messages = [];
    $jobs = 0;
    $run();
    $statements = array_column($logger->getProfiling(['yii\db\Command::query']), 'info');
    $logger->messages = [];

    return [count(preg_grep('/^SELECT\s+\W?description\W?, \W?id\W?\s+FROM\s+\W?\w*commerce_purchasables\W?\s+WHERE/', $statements)), $jobs];
};

// Adds a session to a draft of the event and applies it, as the event's edit page does
$draftWithSession = static function(int $eventId, array $attributes = []) use ($app, $user, $find, $save, $siteId): Event {
    $draft = $app->drafts->createDraft($find($eventId), $user->id, provisional: true);
    $save(new Session(['primaryOwner' => $draft, 'owner' => $draft, 'siteId' => $siteId, 'startDate' => new DateTime('2031-01-10 10:00'), 'endDate' => new DateTime('2031-01-10 12:00')]));
    $draft = $find($draft->id);
    $draft->setAttributes($attributes + ['allSessions' => '*'], false);
    $draft->setScenario(Element::SCENARIO_ESSENTIALS);
    $save($draft);

    return $find($draft->id);
};
$apply = static function(Event $draft) use ($app, $save): void {
    $draft->setScenario(Element::SCENARIO_LIVE);
    $draft->applyingDraft = true;
    $save($draft);
    $draft->applyingDraft = false;
    $app->drafts->applyDraft($draft);
};
$moveAll = static function(int $sessionId, int $minutes) use ($findSession, $save): void {
    $session = $findSession($sessionId);
    $session->startDate = (clone $session->startDate)->modify("+$minutes minutes");
    $session->endDate = (clone $session->endDate)->modify("+$minutes minutes");
    $session->occurrenceRange = new OccurrenceRange(['type' => OccurrenceRange::TYPE_ALL, 'startDateOffset' => $minutes * 60, 'endDateOffset' => $minutes * 60]);
    $save($session);
};

// Runs something with a listener on every session save
$listen = static function(callable $handler, callable $run): void {
    YiiEvent::on(Session::class, Element::EVENT_AFTER_SAVE, $handler);

    try {
        $run();
    } finally {
        YiiEvent::off(Session::class, Element::EVENT_AFTER_SAVE, $handler);
    }
};
$transaction = $app->db->beginTransaction();

try {
    $type->sessionTitleFormat = '{event.title} {startDate|date("Y-m-d H:i")}';
    $type->ticketTitleFormat = '{type.title}, {session.title}';
    $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The event type can be saved.');

    [$smallId, $smallSessions] = $makeEvent('Small', 3);
    [$largeId, $largeSessions] = $makeEvent('Large', 12);
    [$otherId, $otherSessions] = $makeEvent('Other', 2);
    $check($outdated($smallId) === 0 && $outdated($largeId) === 0 && $outdated($otherId) === 0, 'New tickets are stored with their current names.');
    $check(count($names($smallId)) === 6 && count($names($largeId)) === 24, 'The fixture events have a ticket for each session and ticket type.');

    // Applying a draft that added a session
    $setName($smallId, 'Out of date');
    $setName($largeId, 'Out of date');
    $small = $count(fn() => $apply($draftWithSession($smallId)));
    $large = $count(fn() => $apply($draftWithSession($largeId)));
    $check($small[0] > 0 && $small[0] === $large[0], "Applying a draft doesn’t check tickets session by session: $large[0] checks with 12 sessions, and $small[0] with 3.");
    $check($outdated($smallId) === 0 && $outdated($largeId) === 0, 'Applying a draft corrects a name that was out of date.');
    $check(Session::find()->eventId($largeId)->status(null)->count() == 13, 'Applying the draft added its session.');

    // Renaming the event in the same draft, which changes every name
    $large = $count(fn() => $apply($draftWithSession($largeId, ['title' => 'Large renamed'])));
    $check($outdated($largeId) === 0 && str_contains(implode($names($largeId)), 'Large renamed') && !str_contains(implode($names($largeId)), 'Large 2'), 'Renaming the event in a draft updates every name.');
    $check($large[1] <= 2, "Search index updates are queued together: $large[1] jobs for 13 sessions.");

    // Changing the times of every occurrence, which saves the sessions but not the event
    $small = $count(fn() => $moveAll($smallSessions[0], 30));
    $large = $count(fn() => $moveAll($largeSessions[0], 30));
    $check($small[0] > 0 && $small[0] === $large[0], "Changing every occurrence doesn’t check tickets one session at a time: $large[0] checks with 12 sessions, and $small[0] with 3.");
    $check($outdated($smallId) === 0 && $outdated($largeId) === 0, 'Changing every occurrence updates every name.');
    $check(count(preg_grep('/ 10:30$/', $names($largeId))) === 24, 'Every occurrence’s tickets have the new time.');

    // A session saved on its own
    $session = $findSession($largeSessions[4]);
    $session->startDate = new DateTime('2030-06-01 09:00');
    $session->endDate = new DateTime('2030-06-01 11:00');
    $save($session);
    $check($outdated($largeId) === 0 && count(preg_grep('/2030-06-01 09:00$/', $names($largeId))) === 2, 'Saving one session updates its tickets.');

    // Failing part way through the sessions
    $before = $names($largeId);
    $draft = $draftWithSession($largeId, ['title' => 'Never saved']);

    foreach (['every occurrence' => fn() => $moveAll($largeSessions[0], 15), 'the event' => fn() => $apply($draft)] as $label => $run) {
        $saved = 0;
        $error = null;

        try {
            $listen(static function() use (&$saved): void {
                if (++$saved === 5) {
                    throw new RuntimeException('Stop here');
                }
            }, $run);
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
        }

        $check($error === 'Stop here', "The save of $label fails part way: $error");
        $check($names($largeId) === $before && $outdated($largeId) === 0, "When the save of $label fails, the names still match the sessions.");
    }

    $session = $findSession($largeSessions[5]);
    $session->startDate = new DateTime('2030-06-02 09:00');
    $session->endDate = new DateTime('2030-06-02 11:00');
    $save($session);
    $check($outdated($largeId) === 0 && count(preg_grep('/2030-06-02 09:00$/', $names($largeId))) === 2, 'A session saved after a failed save still updates its tickets.');

    // Craft saves a draft and the live sessions it shares, and applies the draft after that. The sessions keep their changes
    // if the second part fails, so their tickets can't wait for it.
    $draft = $draftWithSession($largeId);
    $app->db->createCommand()->update('{{%commerce_purchasables}}', ['description' => 'Out of date'], ['id' => array_keys($names($largeId))])->execute();
    $draft->setScenario(Element::SCENARIO_LIVE);
    $draft->applyingDraft = true;
    $save($draft);
    $check(!in_array('Out of date', $names($largeId), true) && $outdated($largeId) === 0, 'The live sessions’ tickets are up to date before the draft is applied.');

    // Something listening to the save changes another event's session, another event, and one of this event's own sessions
    [$nestedId] = $makeEvent('Nested', 3);
    $nestedDraft = $draftWithSession($nestedId, ['title' => 'Nested renamed']);
    $listened = false;
    $listener = static function() use (&$listened, $findSession, $save, $apply, $nestedDraft, $otherSessions, $largeSessions): void {
        if ($listened) {
            return;
        }

        $listened = true;

        foreach ([$otherSessions[1] => '2030-07-01', $largeSessions[6] => '2030-07-02'] as $sessionId => $date) {
            $session = $findSession($sessionId);
            $session->startDate = new DateTime("$date 09:00");
            $session->endDate = new DateTime("$date 11:00");
            $save($session);
        }

        $apply($nestedDraft);
    };
    $event = $find($largeId);
    $event->setDirtyAttributes(['sessions', 'allSessions']);
    $listen($listener, fn() => $save($event));
    $check($listened && $outdated($otherId) === 0 && count(preg_grep('/2030-07-01 09:00$/', $names($otherId))) === 2, 'Another event’s session saved during an event save updates its tickets.');
    $check($outdated($nestedId) === 0 && count(preg_grep('/Nested renamed/', $names($nestedId))) === 6, 'Another event saved during an event save updates its tickets.');
    $check($outdated($largeId) === 0, 'The event being saved still ends with the right names.');
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

// Propagating events to a site has no transaction, so the sessions stay saved when something after them fails. This can't
// run in one either, so what it adds is deleted afterwards.
$lastId = static fn(string $table): int => (int)(new Query())->from($table)->max('[[id]]');
$lastIds = ['{{%queue}}' => $lastId('{{%queue}}'), '{{%elements}}' => $lastId('{{%elements}}')];

try {
    [$propagatedId] = $makeEvent('Propagated', 3);
    $check($outdated($propagatedId) === 0 && !$app->db->getTransaction(), 'The event is saved outside a transaction.');
    // Only in memory, so the stored session titles are due to change
    $currentType = Events::$plugin->getEventTypes()->getEventTypeById($type->id);
    $currentType->ticketTitleFormat = '{type.title}, {session.title}';
    $currentType->sessionTitleFormat = 'Changed {startDate|date("Y-m-d")}';
    $failed = 0;
    $listener = static function() use (&$failed): void {
        $failed++;
        throw new RuntimeException('Stop here');
    };
    YiiEvent::on(TicketType::class, Element::EVENT_BEFORE_SAVE, $listener);

    try {
        $app->elements->propagateElements(Event::find()->id($propagatedId)->siteId($siteId)->status(null), continueOnError: true);
    } finally {
        YiiEvent::off(TicketType::class, Element::EVENT_BEFORE_SAVE, $listener);
    }

    $titles = Session::find()->eventId($propagatedId)->siteId($siteId)->status(null)->select(['elements_sites.title'])->column();
    $check($failed > 0 && count(preg_grep('/^Changed /', $titles)) === 3, "Propagating the event saves its sessions, then fails: " . json_encode($titles));
    $check(count(preg_grep('/, Changed /', $names($propagatedId))) === 6 && $outdated($propagatedId) === 0, 'The tickets have the names of the sessions that were saved.');
} finally {
    // The search index isn't tied to the elements it's for
    foreach ($lastIds as $table => $id) {
        $app->db->createCommand()->delete($table, ['>', 'id', $id])->execute();
    }

    $app->db->createCommand()->delete('{{%searchindex}}', ['>', 'elementId', $lastIds['{{%elements}}']])->execute();
}

echo "Passed $checks event save ticket checks on PHP " . PHP_VERSION . ".\n";
