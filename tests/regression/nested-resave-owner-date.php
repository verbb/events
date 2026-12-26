<?php

use craft\db\Query;
use craft\db\Table;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;

// Craft 5.12.0 to 5.12.8 move an event's Date Updated back when its sessions or ticket types are resaved, and an older
// draft of the event then overwrites newer live changes. Resaves have to leave the event's date alone.

$appPath = getenv('VERBB_TEST_APP');
$database = getenv('VERBB_TEST_DISPOSABLE_DATABASE');

if (!$appPath || !$database) {
    throw new RuntimeException('Set VERBB_TEST_APP and VERBB_TEST_DISPOSABLE_DATABASE to a disposable, populated Craft test installation.');
}

$_SERVER['SCRIPT_FILENAME'] = $appPath . '/web/index.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_PORT'] = 80;
$_SERVER['REQUEST_METHOD'] = 'GET';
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
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'The connected database must match the explicitly named disposable database.');
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_keys($type->getSiteSettings())[0];
$app->sites->setCurrentSite($siteId);
$touchesOwners = property_exists(Session::class, 'touchOwnersOnSave');

$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$setDate = static fn(int $id, string $date) => Db::update(Table::ELEMENTS, ['dateUpdated' => $date], ['id' => $id], [], false);
$getDate = static fn(int $id): string => substr((string)(new Query())->select('dateUpdated')->from(Table::ELEMENTS)->where(['id' => $id])->scalar(), 0, 19);
$old = '2026-01-01 00:00:00';
$drafted = '2026-01-02 00:00:00';
$edited = '2026-01-03 00:00:00';

$transaction = $app->db->beginTransaction();

try {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Resave date regression', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+10 days'), 'endDate' => new DateTime('+11 days')]);
    $save($session);
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 25, 'capacity' => 20]);
    $save($ticketType);

    $draft = $app->drafts->createDraft(Event::find()->id($event->id)->siteId($siteId)->one(), null, 'Resave draft');
    Db::update(Table::DRAFTS, ['trackChanges' => true], ['id' => $draft->draftId]);
    $children = [Session::class => $session->id, TicketType::class => $ticketType->id];

    $reset = static function() use ($children, $event, $draft, $setDate, $old, $drafted, $edited): void {
        foreach ($children as $id) {
            $setDate($id, $old);
        }

        // The draft was made after the session and ticket type, and before the live event's last edit
        Db::update(Table::ELEMENTS, ['dateCreated' => $drafted, 'dateUpdated' => $drafted, 'dateLastMerged' => null], ['id' => $draft->id], [], false);
        $setDate($event->id, $edited);
    };
    $isOutdated = static fn(): bool => ElementHelper::isOutdated(Event::find()->id($draft->id)->drafts()->siteId($siteId)->status(null)->one());
    $find = static fn(string $class, int $id) => $class::find()->id($id)->siteId($siteId)->status(null)->one();

    foreach ($children as $class => $id) {
        $name = $class::lowerDisplayName();

        $reset();
        $check($isOutdated(), "The draft starts out of date ($name).");
        $app->elements->resaveElements($class::find()->id($id)->siteId($siteId)->status(null));
        $check($getDate($id) === $old, "Resaving a $name keeps its own date.");
        $check($getDate($event->id) === $edited, "Resaving a $name keeps the event's date.");
        $check($isOutdated(), "Craft still knows the draft is out of date after resaving a $name.");

        // Real changes still count as changes to the event
        $reset();
        $element = $find($class, $id);
        $save($element);
        $check($getDate($id) > $edited, "Saving a $name updates its own date.");
        $check(($getDate($event->id) > $edited) === $touchesOwners, "Saving a $name updates the event's date when Craft does that.");

        // `--touch` asks for new dates
        $reset();
        $app->elements->resaveElements($class::find()->id($id)->siteId($siteId)->status(null), touch: true);
        $check($getDate($id) > $edited, "Resaving a $name with a new date updates it.");
        $check($getDate($event->id) === ($touchesOwners ? $getDate($id) : $edited), "Resaving a $name with a new date passes it to the event when Craft does that.");

        // Someone else's save, between loading this one for a resave and saving it
        $reset();
        $element = $find($class, $id);
        $setDate($id, $drafted);
        $element->resaving = true;
        $save($element);
        $check($getDate($id) === $drafted && $getDate($event->id) === $edited, "Resaving a $name that was saved in the meantime keeps the event's date.");

        // One object that's resaved, then edited
        $reset();
        $element = $find($class, $id);
        $element->resaving = true;
        $save($element);
        $check($getDate($event->id) === $edited, "A $name saved as a resave keeps the event's date.");
        $element->resaving = false;
        $save($element);
        $check(($getDate($event->id) > $edited) === $touchesOwners, "Editing the same $name object afterwards updates the event's date when Craft does that.");
    }

    // An event's own resave goes through its sessions and ticket types too
    $reset();
    $app->elements->resaveElements(Event::find()->id($event->id)->siteId($siteId)->status(null));
    $check($getDate($event->id) === $edited, 'Resaving the event keeps its date.');
} finally {
    $transaction->rollBack();
}

echo "Passed $checks nested resave date checks on PHP " . PHP_VERSION . ' and Craft ' . $app->getVersion() . ".\n";
