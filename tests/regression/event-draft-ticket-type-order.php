<?php

use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\events\ModelEvent;
use craft\helpers\Db;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\TicketType;
use yii\base\Event as YiiEvent;

// Craft 5.12.6 and later replaces a draft's nested order with the live event's when the live event was saved after the draft
// was made, unless the draft recorded the nested elements as changed. Reordering ticket types in a draft has to record that,
// without saving the ticket types it shares with the live event.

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
$_SERVER['REQUEST_METHOD'] = 'POST';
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
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($admin !== null && $type !== null, 'An admin user and an event type are required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$app->request->setIsCpRequest(true);
$app->user->setIdentity($admin);
$request = static function(string $action, Event $event, array $params = []) use ($app): void {
    $app->controller = null;
    $app->request->setQueryParams([]);
    $app->request->setBodyParams($params + ['elementId' => $event->getCanonicalId(), 'elementType' => Event::class, 'siteId' => $event->siteId, 'draftId' => $event->draftId, 'provisional' => $event->isProvisionalDraft, $app->request->csrfParam => $app->request->getCsrfToken()]);
    $errors = $app->runAction($action)?->data['errors'] ?? null;

    if ($errors) {
        throw new RuntimeException("$action: " . json_encode($errors));
    }
};
$find = static fn(int $id): Event => Event::find()->id($id)->drafts(null)->provisionalDrafts(null)->siteId($siteId)->status(null)->one();
$add = static fn(Event $event, string $title, bool $enabled = true) => $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => $title, 'price' => 25, 'enabled' => $enabled]));
$titles = static fn(int $id): array => TicketType::find()->ownerId($id)->siteId($siteId)->status(null)->orderBy(['sortOrder' => SORT_ASC])->select(['elements_sites.title'])->column();
$reorder = static function(int $id, array $order) use ($siteId): void {
    foreach (TicketType::find()->ownerId($id)->siteId($siteId)->status(null)->all() as $ticketType) {
        Db::update(Table::ELEMENTS_OWNERS, ['sortOrder' => array_search($ticketType->title, $order, true) + 1], ['ownerId' => $id, 'elementId' => $ticketType->id], [], false);
    }
};
$renameLive = static function(int $id) use ($find, $save): void {
    $live = $find($id);
    $live->title = 'Renamed live';
    $save($live);
};
$saved = [];
YiiEvent::on(TicketType::class, TicketType::EVENT_BEFORE_SAVE, static function(ModelEvent $event) use (&$saved): void {
    $saved[] = $event->sender->title;
});
$transaction = $app->db->beginTransaction();

try {
    // What happens to the live event after the ticket types are reordered in a draft, and the order that's then published
    $order = ['Staff', 'Adult', 'Child'];
    $cases = [
        'nothing' => [static fn(int $id) => null, $order],
        'a save' => [$renameLive, $order],
        'a ticket type added' => [static function(int $id) use ($add, $find, $renameLive): void {
            $add($find($id), 'Group');
            $renameLive($id);
        }, [...$order, 'Group']],
        'a ticket type deleted' => [static function(int $id) use ($app, $renameLive, $siteId): void {
            $app->elements->deleteElement(TicketType::find()->ownerId($id)->siteId($siteId)->title('Adult')->one());
            $renameLive($id);
        }, ['Staff', 'Child']],
    ];

    foreach (['draft' => false, 'autosaved edit' => true] as $label => $provisional) {
        foreach ($cases as $case => [$change, $expected]) {
            foreach ([false, true] as $opened) {
                $where = "$label, with $case on the live event" . ($opened ? ', opened before it’s applied' : '');
                $save($event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Draft order', 'postDate' => new DateTime('-1 day')]));
                $add($event, 'Adult');
                $add($event, 'Child');
                $add($event, 'Staff', false);
                $draftId = $app->drafts->createDraft($find($event->id), $admin->id, provisional: $provisional)->id;

                // Made earlier, as everything here can happen in the same second
                foreach ([$event->id => '-2 hours', $draftId => '-1 hour'] as $id => $made) {
                    Db::update(Table::ELEMENTS, ['dateCreated' => Db::prepareDateForDb(new DateTime($made)), 'dateUpdated' => Db::prepareDateForDb(new DateTime($made))], ['id' => $id], [], false);
                }

                // Drag a ticket type in the panel, then let the page autosave
                $reorder($draftId, $order);
                $saved = [];
                $request('elements/save-draft', $find($draftId), ['allTicketTypes' => '*']);
                $check($titles($draftId) === $order && $titles($event->id) === ['Adult', 'Child', 'Staff'], "The $where, has the new order and the live event doesn’t: " . json_encode([$titles($draftId), $titles($event->id)]));
                $check($saved === [], "Autosaving the $where, doesn’t save the ticket types it shares: " . json_encode($saved));
                $recorded = (new Query())->select(['attribute'])->from(Table::CHANGEDATTRIBUTES)->where(['elementId' => $draftId, 'siteId' => $siteId])->column();
                $check(in_array('allTicketTypes', $recorded, true), "The change is recorded on the $where: " . json_encode($recorded));
                // Craft copies `ticketTypes`, without the disabled ones, onto an event in an index if the user's edit changed it
                $check(!in_array('ticketTypes', $recorded, true), "Only the full list is recorded on the $where: " . json_encode($recorded));

                $change($event->id);

                if ($opened) {
                    $app->elements->mergeCanonicalChanges($find($draftId));
                    $check($titles($draftId) === $expected, "The $where, keeps its order: " . json_encode($titles($draftId)));
                }

                $request('elements/apply-draft', $find($draftId), ['allTicketTypes' => '*']);
                $check($titles($event->id) === $expected, "Applying the $where, publishes its order: " . json_encode($titles($event->id)));
                $staff = TicketType::find()->ownerId($event->id)->siteId($siteId)->status(null)->title('Staff')->one();
                $check($staff && !$staff->enabled, "The disabled ticket type stays disabled after applying the $where.");
            }
        }
    }

    // A new event's ticket types are saved with it when it's published
    $draft = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'New event']);
    $check($app->drafts->saveElementAsDraft($draft, $admin->id, markAsSaved: false), 'The new event saves.');
    $add($find($draft->id), 'Adult');
    $add($find($draft->id), 'Child');
    $reorder($draft->id, ['Child', 'Adult']);
    $request('elements/apply-draft', $find($draft->id), ['allTicketTypes' => '*']);
    $check(!$find($draft->id)->getIsDraft() && $titles($draft->id) === ['Child', 'Adult'], 'Publishing a new event keeps its ticket types and their order: ' . json_encode($titles($draft->id)));
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks event draft ticket type order checks on PHP " . PHP_VERSION . ".\n";
