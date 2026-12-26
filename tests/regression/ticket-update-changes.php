<?php

use craft\base\Element;
use craft\commerce\db\Table as CommerceTable;
use craft\commerce\records\CatalogPricingQueue as CatalogPricingQueueRecord;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\queue\jobs\UpdateSearchIndex;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\jobs\UpdateEventTickets;
use verbb\events\models\EventTicketUpdate;

// A session or ticket type that changes while ticket updates are running must not be reported as in sync. With
// applyPendingTicketUpdates on, its changes must be applied by one more update, and no more than one.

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
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)$app->sites->getPrimarySite()->id;
$app->sites->setCurrentSite($siteId);
$admin = User::find()->admin()->status(null)->one();
$check($admin !== null, 'An admin user is required.');
$app->user->setIdentity($admin);
// Project config changes stay in memory: this script never ends a request, and the database rows roll back.
$app->projectConfig->writeYamlAutomatically = false;
$service = Events::$plugin->getEventTicketUpdates();
$load = static fn(int $id): Event => Event::find()->id($id)->status(null)->one();
$addSession = static function(Event $event, string $day) use ($siteId, $save): Session {
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime("$day 10:00"), 'endDate' => new DateTime("$day 12:00")]);
    $save($session);

    return $session;
};
$addTicketType = static function(Event $event, string $title) use ($siteId, $save): TicketType {
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => $title, 'price' => 10]);
    $save($ticketType);

    return $ticketType;
};
$check($app->getQueue() instanceof craft\queue\Queue, 'Craft’s database queue is required, so pushed jobs can be counted and rolled back.');
$settings = Events::$plugin->getSettings();
$updates = static fn(Event $event): array => (new Query())->select(['id', 'status'])->from('{{%events_ticket_updates}}')->where(['eventId' => $event->id])->orderBy(['id' => SORT_ASC])->all();
$jobs = static fn(): int => (int)(new Query())->from(Table::QUEUE)->where(['like', 'job', 'UpdateEventTickets'])->count();
$ticketCount = static fn(array $criteria): int => (int)Craft::configure(Ticket::find()->status(null), $criteria)->count();

// An event with two sessions and a ticket type, and ticket updates queued for them.
$fixture = static function(string $title) use ($type, $siteId, $save, $load, $addSession, $addTicketType): Event {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => "Ticket update changes ($title)", 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $addSession($event, '+60 days');
    $addSession($event, '+61 days');
    $addTicketType($event, 'Standard');

    return $load($event->id);
};

// Runs an update's job, making a change as soon as its first ticket is saved, as another request would.
$run = static function(EventTicketUpdate $update, ?callable $change = null) use ($app): void {
    $listener = static function() use (&$listener, $change): void {
        yii\base\Event::off(Ticket::class, Element::EVENT_AFTER_SAVE, $listener);
        $change();
    };

    if ($change) {
        yii\base\Event::on(Ticket::class, Element::EVENT_AFTER_SAVE, $listener);
    }

    (new UpdateEventTickets(['eventId' => $update->eventId, 'updateId' => $update->id]))->execute($app->getQueue());
};

$transaction = $app->db->beginTransaction();

try {
    // Manual updates, the default. The event has to keep asking for an update, and applying it has to work.
    $settings->applyPendingTicketUpdates = false;

    $changes = [
        'session added' => [static fn(Event $event) => $addSession($event, '+62 days'), 3],
        'ticket type added' => [static fn(Event $event) => $addTicketType($event, 'Late'), 4],
        'session removed' => [static fn(Event $event) => $app->elements->deleteElement(Session::find()->eventId($event->id)->one()), 1],
        'session disabled' => [static function(Event $event) use ($save): void {
            $session = Session::find()->eventId($event->id)->one();
            $session->enabled = false;
            $save($session);
        }, 2],
    ];

    foreach ($changes as $name => [$change, $expectedTickets]) {
        $event = $fixture($name);
        $update = $service->queueUpdate($event);
        $jobsBefore = $jobs();
        $repeated = null;

        $run($update, static function() use ($event, $change, $load, $save, $service, &$repeated): void {
            $change($load($event->id));
            $changed = $load($event->id);
            $changed->updateTickets = true;
            $save($changed);
            $repeated = $service->getActiveUpdate((int)$event->id);
        });

        $check($repeated?->id === $update->id, "A second apply during the run uses the running update ($name).");
        $check($updates($event) == [['id' => $update->id, 'status' => EventTicketUpdate::STATUS_COMPLETE]] && $jobs() === $jobsBefore, "Nothing more is queued while updates are manual ($name).");
        $check($load($event->id)->hasPendingTicketChanges(), "The event still reports pending ticket updates after the run ($name).");
        $check($service->getEventStatusPayload($load($event->id))['state'] === 'pending', "The Ticket Status panel offers to apply them ($name).");

        $run($service->queueUpdate($load($event->id)));
        $check($ticketCount(['eventId' => $event->id]) === $expectedTickets, "Applying again brings the tickets in sync ($name).");
        $check(!$load($event->id)->hasPendingTicketChanges(), "Nothing is pending after applying again ($name).");
    }

    // A price or name changed during the run. The save itself only reaches the tickets that exist by then, so the run has to
    // bring the ones it creates afterwards in line.
    $changes = [
        'price raised' => static function(Event $event) use ($save): void {
            $ticketType = TicketType::find()->eventId($event->id)->one();
            $ticketType->price = 60;
            $save($ticketType);
        },
        'promotable turned off' => static function(Event $event) use ($save): void {
            $ticketType = TicketType::find()->eventId($event->id)->one();
            $ticketType->promotable = false;
            $save($ticketType);
        },
        'ticket type renamed' => static function(Event $event) use ($save): void {
            $ticketType = TicketType::find()->eventId($event->id)->one();
            $ticketType->title = 'Balcony';
            $save($ticketType);
        },
        'session rescheduled' => static function(Event $event) use ($save): void {
            $session = Session::find()->eventId($event->id)->orderBy(['startDate' => SORT_DESC])->one();
            $session->startDate = new DateTime('+90 days 10:00');
            $session->endDate = new DateTime('+90 days 12:00');
            $save($session);
        },
        'event renamed' => static function(Event $event) use ($save): void {
            $event->title = 'Winter Gala';
            $save($event);
        },
        // Another process saves the event type, so this one still has the event types it loaded before.
        'title format changed' => static function() use ($app, $type, $check): void {
            $eventTypes = Events::$plugin->getEventTypes();
            $loaded = new ReflectionProperty($eventTypes, '_eventTypes');
            $before = $loaded->getValue($eventTypes);
            $edited = clone $type;
            $edited->ticketTitleFormat = 'Admit one {type.title}';
            $check($eventTypes->saveEventType($edited), 'The fixture event type can be saved: ' . json_encode($edited->getErrors()));
            $loaded->setValue($eventTypes, $before);
        },
    ];
    $lastJobId = static fn(): int => (int)(new Query())->from(Table::QUEUE)->max('[[id]]');
    $runSearchJobs = static function(int $since) use ($app): void {
        foreach ((new Query())->select('job')->from(Table::QUEUE)->where(['>', 'id', $since])->orderBy(['id' => SORT_ASC])->column() as $job) {
            $job = unserialize(is_resource($job) ? stream_get_contents($job) : $job);
            if ($job instanceof UpdateSearchIndex) {
                $job->execute($app->getQueue());
            }
        }
    };
    $keywords = static fn(int $id): string => implode(' | ', (new Query())->select('keywords')->from(Table::SEARCHINDEX)->where(['elementId' => $id])->column());

    foreach ($changes as $name => $change) {
        $event = $fixture($name);
        $update = $service->queueUpdate($event);
        $since = $lastJobId();

        // Another worker has already priced each ticket by the time the next one is saved.
        $priced = static fn() => $app->db->createCommand()->delete(CommerceTable::CATALOG_PRICING_QUEUE)->execute();
        yii\base\Event::on(Ticket::class, Element::EVENT_AFTER_SAVE, $priced);
        $run($update, static fn() => $change($load($event->id)));
        yii\base\Event::off(Ticket::class, Element::EVENT_AFTER_SAVE, $priced);

        // A later request, which loads the event types again.
        (new ReflectionProperty(Events::$plugin->getEventTypes(), '_eventTypes'))->setValue(Events::$plugin->getEventTypes(), null);
        $tickets = Ticket::find()->eventId($event->id)->all();
        $ids = array_map(static fn(Ticket $ticket): int => $ticket->id, $tickets);
        $check(count($tickets) === 2, "The run creates both tickets ($name).");
        $check(!$load($event->id)->hasPendingTicketChanges(), "A changed price or name leaves nothing pending ($name).");

        $prices = (new Query())->select(['basePrice'])->from(CommerceTable::PURCHASABLES_STORES)->where(['purchasableId' => $ids])->column();
        $price = $name === 'price raised' ? 60.0 : 10.0;
        $check(array_unique(array_map('floatval', $prices)) === [$price], "Every ticket stores its ticket type’s current price ($name): " . json_encode($prices));

        $promotable = (new Query())->select(['promotable'])->from(CommerceTable::PURCHASABLES_STORES)->where(['purchasableId' => $ids])->column();
        $check(array_unique(array_map('boolval', $promotable)) === [$name !== 'promotable turned off'], "Every ticket stores whether it’s promotable ($name): " . json_encode($promotable));

        if (in_array($name, ['price raised', 'promotable turned off'], true)) {
            $queued = [];
            foreach (CatalogPricingQueueRecord::findAll(['type' => CatalogPricingQueueRecord::TYPE_PURCHASABLE]) as $record) {
                $queued = array_merge($queued, array_map('intval', $record->getIds() ?? []));
            }
            $check(in_array(max($ids), $queued, true), 'Catalog pricing is queued again for the ticket whose stored value was corrected.');
        }

        $stored = (new Query())->select(['description'])->from(CommerceTable::PURCHASABLES)->where(['id' => $ids])->orderBy(['id' => SORT_ASC])->column();
        $current = array_map(static fn(Ticket $ticket): string => $ticket->getDescription(), $tickets);
        sort($stored);
        sort($current);
        $check($stored === $current, "Every ticket stores its current name ($name): " . json_encode([$stored, $current]));

        $runSearchJobs($since);
        $word = ['price raised' => 'standard', 'promotable turned off' => 'standard', 'ticket type renamed' => 'balcony', 'session rescheduled' => 'standard', 'event renamed' => 'winter gala', 'title format changed' => 'admit one'][$name];
        foreach ($ids as $id) {
            $check(str_contains($keywords($id), $word), "Every ticket is indexed by its current names ($name): " . $keywords($id));
        }
    }

    Events::$plugin->getEventTypes()->saveEventType($type);

    // The update stops partway after a change, and is run again. The first update is complete, so only the tickets created
    // since then can be out of date.
    $stop = static function(int $eventId, int $updateId, int $tickets) use ($ticketCount): void {
        $queue = new class extends craft\queue\Queue {
            public ?Closure $onProgress = null;

            public function setProgress(int $progress, ?string $label = null): void
            {
                ($this->onProgress)();
            }
        };
        $queue->onProgress = static function() use ($eventId, $tickets, $ticketCount): void {
            if ($ticketCount(['eventId' => $eventId]) === $tickets) {
                throw new RuntimeException('Stopped');
            }
        };

        try {
            (new UpdateEventTickets(['eventId' => $eventId, 'updateId' => $updateId]))->execute($queue);
        } catch (RuntimeException) {
        }
    };

    foreach (['partway' => 4, 'after its last ticket' => 5] as $when => $stopAt) {
        $event = $fixture("stopped $when");
        $run($service->queueUpdate($event));
        $app->db->createCommand()->update('{{%events_ticket_updates}}', ['dateUpdated' => (new DateTime('-1 minute', new DateTimeZone('UTC')))->format('Y-m-d H:i:s')], ['eventId' => $event->id])->execute();
        $app->db->createCommand()->update(Table::ELEMENTS, ['dateCreated' => (new DateTime('-2 minutes', new DateTimeZone('UTC')))->format('Y-m-d H:i:s')], ['id' => Ticket::find()->eventId($event->id)->ids()])->execute();
        foreach (['+62 days', '+63 days', '+64 days'] as $day) {
            $addSession($event, $day);
        }

        $since = $lastJobId();
        $update = $service->queueUpdate($load($event->id));
        $change = static function() use (&$change, $event, $load, $save): void {
            yii\base\Event::off(Ticket::class, Element::EVENT_AFTER_SAVE, $change);
            $changed = $load($event->id);
            $changed->title = 'Autumn Gala';
            $save($changed);
            $ticketType = TicketType::find()->eventId($event->id)->one();
            $ticketType->title = 'Stalls';
            $ticketType->price = 75;
            $save($ticketType);
        };
        yii\base\Event::on(Ticket::class, Element::EVENT_AFTER_SAVE, $change);
        $stop($event->id, $update->id, $stopAt);
        $check($service->getUpdateById($update->id)->status === EventTicketUpdate::STATUS_FAILED && $ticketCount(['eventId' => $event->id]) === $stopAt, "The fixture update stops $when.");
        $run($service->queueUpdate($load($event->id)));

        $tickets = Ticket::find()->eventId($event->id)->all();
        $ids = array_map(static fn(Ticket $ticket): int => $ticket->id, $tickets);
        $check(count($ids) === 5 && !$load($event->id)->hasPendingTicketChanges(), "Running it again creates the rest ($when).");
        $prices = (new Query())->select(['basePrice'])->from(CommerceTable::PURCHASABLES_STORES)->where(['purchasableId' => $ids])->column();
        $check(array_unique(array_map('floatval', $prices)) === [75.0], "Every ticket stores the current price when the update stopped $when: " . json_encode($prices));
        $stored = (new Query())->select(['description'])->from(CommerceTable::PURCHASABLES)->where(['id' => $ids])->column();
        $check(count(array_filter($stored, static fn(string $name): bool => str_starts_with($name, 'Stalls'))) === 5, "Every ticket stores its current name when the update stopped $when: " . json_encode($stored));
        $runSearchJobs($since);
        foreach ($ids as $id) {
            $check(str_contains($keywords($id), 'stalls') && str_contains($keywords($id), 'autumn gala'), "Every ticket is indexed by its current names when the update stopped $when: " . $keywords($id));
        }
    }

    // Applying the updates again corrects a stored price that was already wrong, without creating a ticket.
    $app->db->createCommand()->update(CommerceTable::PURCHASABLES_STORES, ['basePrice' => 1], ['purchasableId' => $ids[0]])->execute();
    $run($service->queueUpdate($load($event->id)));
    $check((float)(new Query())->select(['basePrice'])->from(CommerceTable::PURCHASABLES_STORES)->where(['purchasableId' => $ids[0]])->scalar() === 75.0, 'An update that creates no tickets still corrects a stored price.');

    // The tickets an update creates are always checked, even if the clock says the last one finished later.
    $event = $fixture('clocks');
    $run($service->queueUpdate($event));
    $app->db->createCommand()->update('{{%events_ticket_updates}}', ['dateUpdated' => (new DateTime('+1 hour', new DateTimeZone('UTC')))->format('Y-m-d H:i:s')], ['eventId' => $event->id])->execute();
    $addSession($event, '+62 days');
    $addSession($event, '+63 days');
    $run($service->queueUpdate($load($event->id)), static function() use ($event, $save): void {
        $ticketType = TicketType::find()->eventId($event->id)->one();
        $ticketType->title = 'Stalls';
        $save($ticketType);
    });
    $stored = (new Query())->select(['description'])->from(CommerceTable::PURCHASABLES)->where(['id' => Ticket::find()->eventId($event->id)->ids()])->column();
    $check(count($stored) === 4 && !array_filter($stored, static fn(string $name): bool => !str_starts_with($name, 'Stalls')), 'Every ticket stores its current name when the last update finished later by the clock: ' . json_encode($stored));

    // Calling `updateTickets()` directly records no update. The tickets the event already had aren't left over from one, so
    // they aren't all indexed again on every call.
    $reindexed = static function(int $since): int {
        $count = 0;
        foreach ((new Query())->select('job')->from(Table::QUEUE)->where(['>', 'id', $since])->column() as $job) {
            $job = unserialize(is_resource($job) ? stream_get_contents($job) : $job);
            $count += $job instanceof UpdateSearchIndex && !$job->queued ? 1 : 0;
        }

        return $count;
    };
    $event = $fixture('called directly');
    $event->updateTickets();
    $since = $lastJobId();
    $load($event->id)->updateTickets();
    $addSession($event, '+62 days');
    $load($event->id)->updateTickets();
    $check($updates($event) === [] && $ticketCount(['eventId' => $event->id]) === 3, 'Calling it directly creates the tickets without recording an update.');
    $check($reindexed($since) === 0, 'Calling it directly doesn’t index the event’s tickets again.');

    // Automatic updates. The save made during the run can't queue an update, so the running one has to be followed up.
    $settings->applyPendingTicketUpdates = true;
    $event = $fixture('automatic');
    $update = $service->queueUpdate($event);
    $jobsBefore = $jobs();
    $added = null;
    $run($update, static function() use ($event, $addSession, $load, $save, &$added): void {
        $added = $addSession($load($event->id), '+62 days');
        $save($load($event->id));
    });
    $rows = $updates($event);
    $check(count($rows) === 2 && $rows[0]['status'] === EventTicketUpdate::STATUS_COMPLETE && $rows[1]['status'] === EventTicketUpdate::STATUS_QUEUED && $jobs() === $jobsBefore + 1, 'A change during the run queues one more update when updates are automatic: ' . json_encode($rows));
    $check($ticketCount(['sessionId' => $added->id]) === 0, 'The new session has no ticket before the next update.');
    $run($service->getUpdateById((int)$rows[1]['id']));
    $check($ticketCount(['sessionId' => $added->id]) === 1 && !$load($event->id)->hasPendingTicketChanges(), 'The next update creates the new session’s ticket.');
    $check(count($updates($event)) === 2 && $jobs() === $jobsBefore + 1, 'An update without changes during its run queues nothing more.');

    // The event is trashed once the run has created its last ticket. Another update could never find it.
    $event = $fixture('trashed');
    $event->updateTickets();
    $addSession($load($event->id), '+62 days');
    $update = $service->queueUpdate($event);
    $run($update, static fn() => $app->elements->deleteElement($load($event->id)));
    $check($updates($event) == [['id' => $update->id, 'status' => EventTicketUpdate::STATUS_COMPLETE]], 'An event trashed during the run gets no further update: ' . json_encode($updates($event)));

    // Sessions created in the same second share a sort position. That must not look like a change.
    $event = $fixture('ties');
    $app->db->createCommand()->update('{{%events_sessions}}', ['dateCreated' => '2026-01-01 00:00:00'], ['id' => Session::find()->eventId($event->id)->ids()])->execute();
    $run($service->queueUpdate($event));
    $check(count($updates($event)) === 1 && !$load($event->id)->hasPendingTicketChanges(), 'An update for sessions created together queues nothing more.');

    // An event that's already in sync.
    $run($service->queueUpdate($load($event->id)));
    $check(count($updates($event)) === 2 && !$load($event->id)->hasPendingTicketChanges(), 'Applying updates to an event in sync queues nothing more.');
} finally {
    $transaction->rollBack();
}

echo "Passed $checks ticket update change checks on PHP " . PHP_VERSION . ".\n";
