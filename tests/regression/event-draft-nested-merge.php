<?php

use craft\db\Table;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;
use verbb\events\Events;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

// Craft merges changes to the live event into its drafts when a draft is opened or applied. Changes to the live event's
// sessions and ticket types are merged with the draft's own changes kept, whether they were recorded by this version or an
// earlier one. Checks every site the event is on, and works with one site too.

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
$admin = User::find()->admin()->status(null)->one();
$check($admin !== null, 'An admin user is required.');
$app->projectConfig->writeYamlAutomatically = false;
$sites = array_slice([$app->sites->getPrimarySite(), ...array_filter($app->sites->getAllSites(), static fn($site) => !$site->primary)], 0, 2);
$siteId = $sites[0]->id;
$app->sites->setCurrentSite($siteId);
$transaction = $app->db->beginTransaction();

try {
    $type = new EventType(['name' => 'Draft merge', 'handle' => 'draftMerge' . strtolower(StringHelper::randomString(8)), 'sessionTitleFormat' => '{startDate|date("Y-m-d")}', 'ticketTitleFormat' => '{type.title}', 'ticketSkuFormat' => '']);
    $type->setSiteSettings(array_combine(array_column($sites, 'id'), array_map(static fn($site) => new EventTypeSite(['siteId' => $site->id, 'hasUrls' => false]), $sites)));
    $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The fixture event type can be saved: ' . json_encode($type->getErrors()));
    $live = static fn(int $id): Event => Event::find()->id($id)->siteId($siteId)->status(null)->one();
    $draftById = static fn(int $id): Event => Event::find()->id($id)->drafts(null)->provisionalDrafts(null)->siteId($siteId)->status(null)->one();
    $addSession = static function(Event $event, string $date, bool $enabled = true) use ($save): int {
        $save($session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $event->siteId, 'startDate' => new DateTime("$date 10:00"), 'endDate' => new DateTime("$date 12:00"), 'enabled' => $enabled]));

        return $session->id;
    };
    $addTicketType = static function(Event $event, string $title, bool $enabled = true) use ($save): int {
        $save($ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $event->siteId, 'title' => $title, 'price' => 25, 'enabled' => $enabled]));

        return $ticketType->id;
    };
    // The IDs and statuses of an event's sessions and ticket types on each site, in order
    $nested = static function(int $eventId) use ($sites): array {
        $all = [];

        foreach ([Session::class => 'sessions', TicketType::class => 'ticketTypes'] as $class => $key) {
            foreach ($sites as $site) {
                $all[$key][] = array_map(static fn($element) => [$element->id, $element->getStatus()], $class::find()->ownerId($eventId)->siteId($site->id)->status(null)->orderBy(['sortOrder' => SORT_ASC])->all());
            }
        }

        return $all;
    };
    // Saves the live event as its edit page does after its Sessions or Ticket Types table has changed
    $saveLive = static function(int $id, array $posted) use ($live, $save): void {
        $event = $live($id);
        $event->setAttributes(array_fill_keys($posted, '*'));
        $save($event);
    };
    $reorder = static function(int $eventId, array $ids): void {
        foreach ($ids as $index => $id) {
            Db::update(Table::ELEMENTS_OWNERS, ['sortOrder' => $index + 1], ['ownerId' => $eventId, 'elementId' => $id], [], false);
        }
    };

    $changes = [
        'a session added' => ['allSessions', static fn(Event $event, array $ids) => $addSession($event, '2031-04-01')],
        'a session deleted' => ['allSessions', static fn(Event $event, array $ids) => $app->elements->deleteElement(Session::find()->id($ids['sessions'][0])->siteId($event->siteId)->status(null)->one())],
        'its sessions reordered' => ['allSessions', static fn(Event $event, array $ids) => $reorder($event->id, array_reverse($ids['sessions']))],
        'a ticket type added' => ['allTicketTypes', static fn(Event $event, array $ids) => $addTicketType($event, 'Child')],
        'a ticket type deleted' => ['allTicketTypes', static fn(Event $event, array $ids) => $app->elements->deleteElement(TicketType::find()->id($ids['ticketTypes'][0])->siteId($event->siteId)->status(null)->one())],
        'its ticket types reordered' => ['allTicketTypes', static fn(Event $event, array $ids) => $reorder($event->id, array_reverse($ids['ticketTypes']))],
        // Rows this version no longer relies on, whether an earlier version or a module's own code recorded them
        'changes to every nested element recorded before' => [null, static function(Event $event) use ($addSession, $addTicketType, $admin, $sites): void {
            $addSession($event, '2031-04-01');
            $addTicketType($event, 'Child');

            foreach (['sessions', 'allSessions', 'tickets', 'ticketTypes', 'allTicketTypes'] as $attribute) {
                foreach ($sites as $site) {
                    Db::upsert(Table::CHANGEDATTRIBUTES, ['elementId' => $event->id, 'siteId' => $site->id, 'attribute' => $attribute, 'dateUpdated' => Db::prepareDateForDb(new DateTime()), 'propagated' => false, 'userId' => $admin->id]);
                }
            }
        }],
    ];
    $create = static function(string $title, bool $provisional) use ($addSession, $addTicketType, $admin, $app, $draftById, $live, $save, $siteId, $sites, $type): array {
        $save($event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-1 day')]));
        $ids = [
            'sessions' => [$addSession($event, '2031-01-01'), $addSession($event, '2031-02-01'), $addSession($event, '2031-03-01', false)],
            'ticketTypes' => [$addTicketType($event, 'Adult'), $addTicketType($event, 'Concession'), $addTicketType($event, 'Staff', false)],
        ];

        // Disabled for one site, as the control panel does with more than one
        if (isset($sites[1])) {
            $session = Session::find()->id($ids['sessions'][1])->siteId($siteId)->status(null)->one();
            $session->setEnabledForSite([$sites[0]->id => false, $sites[1]->id => true]);
            $save($session);
        }

        $draftId = $app->drafts->createDraft($live($event->id), $admin->id, null, null, [], $provisional)->id;
        // Made an hour ago, as everything here can happen in the same second
        Db::update(Table::ELEMENTS, ['dateCreated' => Db::prepareDateForDb(new DateTime('-1 hour'))], ['id' => $draftId], [], false);
        $draft = $draftById($draftId);
        $draft->title = "$title edited";
        $save($draft);

        return [$event->id, $draftId, $ids];
    };

    foreach (['a named draft' => false, 'an autosaved edit' => true] as $draftLabel => $provisional) {
        foreach ($changes as $label => [$posted, $change]) {
            foreach (['open', 'apply'] as $action) {
                $title = "$draftLabel, $label, $action";
                [$eventId, $draftId, $ids] = $create($title, $provisional);
                $change($live($eventId), $ids);
                $saveLive($eventId, $posted ? [$posted] : []);
                $expected = $nested($eventId);
                $sort = static function(array $all): array {
                    foreach ($all as &$siteElements) {
                        foreach ($siteElements as &$elements) {
                            sort($elements);
                        }
                    }

                    return $all;
                };
                $error = null;
                $draft = $draftById($draftId);

                try {
                    if ($action === 'open') {
                        $app->elements->mergeCanonicalChanges($draft);
                        $check($draft->title === "$title edited" && $sort($nested($draftId)) === $sort($expected), "Opening $draftLabel with $label on the live event keeps its title and has the live event’s sessions and ticket types: " . json_encode([$draft->title, $nested($draftId), $expected]));
                        $check(array_map(static fn(Session $session) => $session->id, $draft->getAllSessions()->values()->all()) === array_column($nested($draftId)['sessions'][0], 0), "The opened draft object lists the same sessions with $label.");
                    }

                    $app->drafts->applyDraft($draftById($draftId));
                } catch (Throwable $e) {
                    $error = $e->getMessage();
                }

                $check($error === null, ($action === 'open' ? 'Opening' : 'Applying') . " $draftLabel works with $label on the live event: $error");
                $check($live($eventId)->title === "$title edited" && $sort($nested($eventId)) === $sort($expected), "Applying $draftLabel ($action) with $label keeps the live event’s sessions and ticket types, and their statuses: " . json_encode([$nested($eventId), $expected]));
            }
        }
    }

    // A draft's own sessions are kept beside the ones added to the live event
    foreach ([false, true] as $provisional) {
        [$eventId, $draftId, $ids] = $create('Own sessions ' . (int)$provisional, $provisional);
        $ownId = $addSession($draftById($draftId), '2031-05-01');
        $draft = $draftById($draftId);
        $draft->setAttributes(['allSessions' => '*']);
        $save($draft);
        $liveId = $addSession($live($eventId), '2031-04-01');
        $saveLive($eventId, ['allSessions']);
        $draft = $draftById($draftId);
        $app->elements->mergeCanonicalChanges($draft);
        $merged = array_column($nested($draftId)['sessions'][0], 0);
        sort($merged);
        $check($merged === [...$ids['sessions'], $ownId, $liveId], 'A draft with its own session gets the live event’s new one as well: ' . json_encode($merged));
        $app->drafts->applyDraft($draftById($draftId));
        $dates = array_map(static fn(Session $session) => [$session->startDate->format('Y-m-d'), $session->getStatus()], $live($eventId)->getAllSessions()->values()->all());
        sort($dates);
        $check(array_column($dates, 0) === ['2031-01-01', '2031-02-01', '2031-03-01', '2031-04-01', '2031-05-01'] && $dates[2][1] === 'disabled', 'Applying it keeps all five sessions, with the disabled one still disabled: ' . json_encode($dates));
    }

    echo "Passed $checks event draft nested merge checks on PHP " . PHP_VERSION . ".\n";
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}
