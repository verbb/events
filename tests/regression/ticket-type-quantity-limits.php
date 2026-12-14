<?php

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;

// A ticket type's Allowed Qty must be a range that can be bought: no negative limits, and a minimum no greater than the
// maximum, as Commerce requires for variants. Otherwise every quantity is refused in the cart while the ticket still
// shows as available.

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
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);

$errors = static function($minQty, $maxQty): array {
    $ticketType = new TicketType(['minQty' => $minQty, 'maxQty' => $maxQty]);
    $ticketType->validate(['minQty', 'maxQty']);

    return $ticketType->getErrors();
};

// Ranges that can be bought, including no limit on either side.
foreach ([[null, null], [1, 5], [5, 5], [5, null], [null, 2], [0, 0], [0, 3], [3, 0]] as [$min, $max]) {
    $check($errors($min, $max) === [], "Allowed Qty $min to $max is accepted: " . json_encode($errors($min, $max)));
}

// Ranges that can't.
$check(isset($errors(5, 2)['minQty']), 'A minimum greater than the maximum is refused: ' . json_encode($errors(5, 2)));
$check(isset($errors(-1, null)['minQty']), 'A negative minimum is refused: ' . json_encode($errors(-1, null)));
$check(isset($errors(1, -1)['maxQty']), 'A negative maximum is refused: ' . json_encode($errors(1, -1)));

// Saving the ticket type (as the event's ticket type editor does) fails with the error, and a valid range still saves.
$transaction = $app->db->beginTransaction();

try {
    $event = new Event(['title' => 'Allowed Qty fixture', 'typeId' => $type->id, 'siteId' => $siteId]);
    $app->elements->saveElement($event) || throw new RuntimeException(json_encode($event->getErrors()));
    $app->elements->saveElement(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+1 day'), 'endDate' => new DateTime('+1 day +2 hours')]));
    $ticketType = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Seat', 'price' => 10, 'capacity' => 20, 'minQty' => 5, 'maxQty' => 2]);
    $ticketType->setScenario(craft\base\Element::SCENARIO_LIVE);
    $check(!$app->elements->saveElement($ticketType) && $ticketType->hasErrors('minQty'), 'A ticket type with Allowed Qty 5 to 2 isn’t saved.');
    $fieldHtml = (new verbb\events\fieldlayoutelements\TicketTypeAllowedQtyField())->formHtml($ticketType);
    $check(str_contains((string)$fieldHtml, $ticketType->getFirstError('minQty')), 'The Allowed Qty field shows the error.');
    $ticketType->maxQty = 8;
    $check($app->elements->saveElement($ticketType), 'With Allowed Qty 5 to 8 it saves: ' . json_encode($ticketType->getErrors()));

    // A ticket type saved before this rule existed can already hold an impossible range, or a negative limit. Everything
    // Craft does with the whole event must keep working. Every operation runs, so one failure doesn't hide the others.
    $failures = [];

    foreach ([[5, 2], [null, -1]] as [$min, $max]) {
        $range = ($min ?? 'blank') . " to $max";
        $app->db->createCommand()->update('{{%events_ticket_types}}', ['minQty' => $min, 'maxQty' => $max], ['id' => $ticketType->id])->execute();
        $loadEvent = static fn(): Event => Event::find()->id($event->id)->siteId($siteId)->status(null)->one();
        $loadType = static fn(): TicketType => TicketType::find()->id($ticketType->id)->siteId($siteId)->status(null)->one();
        $limits = static fn(?TicketType $item): array => [$item?->minQty, $item?->maxQty];
        $check($limits($loadType()) === [$min, $max], 'Fixture: the ticket type holds the stored limits: ' . json_encode($limits($loadType())));

        foreach ([
            'duplicating the event' => static function() use ($app, $loadEvent, $siteId, $limits): array {
                $copy = $app->elements->duplicateElement($loadEvent());

                return $limits(TicketType::find()->eventId($copy->id)->siteId($siteId)->status(null)->one());
            },
            'creating an event revision' => static function() use ($app, $loadEvent, $siteId, $limits): array {
                $revisionId = $app->revisions->createRevision($loadEvent(), null, null, [], true);

                return $limits(TicketType::find()->eventId($revisionId)->siteId($siteId)->revisions()->status(null)->one());
            },
            // What reverting an event does to each ticket type in the revision.
            'reverting the ticket type to a revision' => static function() use ($app, $loadType, $siteId, $limits): array {
                $revisionId = $app->revisions->createRevision($loadType(), null, null, [], true);
                $revision = TicketType::find()->id($revisionId)->siteId($siteId)->revisions()->status(null)->one();

                return $limits($app->revisions->revertToRevision($revision, (int)craft\elements\User::find()->admin()->status(null)->one()->id));
            },
            'saving the event' => static function() use ($app, $loadEvent, $loadType, $limits): array {
                $item = $loadEvent();
                $item->setScenario(craft\base\Element::SCENARIO_LIVE);
                $app->elements->saveElement($item) || throw new RuntimeException(json_encode($item->getErrors()));

                return $limits($loadType());
            },
            'deleting and restoring the event' => static function() use ($app, $loadEvent, $loadType, $limits): array {
                $item = $loadEvent();
                $app->elements->deleteElement($item);
                $app->elements->restoreElement(Event::find()->id($item->id)->siteId($item->siteId)->status(null)->trashed()->one());

                return $limits($loadType());
            },
        ] as $name => $operation) {
            // Each operation starts from the same state, whether or not the one before it failed.
            $savepoint = $app->db->beginTransaction();

            try {
                $result = $operation();
                $result === [$min, $max] ? $checks++ : $failures[] = "$name ($range) gives " . json_encode($result);
            } catch (Throwable $e) {
                $failures[] = "$name ($range) throws: {$e->getMessage()}";
            } finally {
                $savepoint->rollBack();
            }
        }

        foreach ([craft\base\Element::SCENARIO_LIVE, craft\base\Element::SCENARIO_DEFAULT] as $scenario) {
            $edited = $loadType();
            $edited->setScenario($scenario);
            $check(!$app->elements->saveElement($edited), "Editing the ticket type still asks for valid limits ($range, $scenario).");
        }
    }

    $check(!$failures, "Ticket types that already hold limits that can’t be bought must not block:\n- " . implode("\n- ", $failures));
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks ticket type quantity limit checks on PHP " . PHP_VERSION . ".\n";
