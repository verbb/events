<?php

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;
use yii\base\InvalidConfigException;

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
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$transaction = $app->db->beginTransaction();

try {
    // Three events, each with one session and one ticket type.
    $events = [];

    foreach (['A', 'B', 'C'] as $index => $label) {
        $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => "Owner negation $label", 'postDate' => new DateTime('-1 day')]);
        $save($event);
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime("+3 months +$index days"), 'endDate' => new DateTime("+3 months +$index days +2 hours")]));
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => "Ticket $label", 'price' => 10, 'capacity' => 5]));
        $events[$label] = (int)$event->id;
    }

    [$a, $b] = [$events['A'], $events['B']];
    $sorted = static function(array $ids): array {
        $ids = array_map('intval', $ids);
        sort($ids);
        return $ids;
    };

    foreach ([Session::class => 'session', TicketType::class => 'ticket type'] as $class => $label) {
        $find = static fn() => $class::find()->siteId($siteId)->status(null);
        $all = $sorted($find()->ids());
        $ofA = $sorted($find()->eventId($a)->ids());
        $ofAB = $sorted($find()->eventId([$a, $b])->ids());
        $check(count($ofA) === 1 && count($ofAB) === 2, "Plain $label owner params must still filter.");
        $exceptA = array_values(array_diff($all, $ofA));
        $exceptAB = array_values(array_diff($all, $ofAB));

        foreach (['eventId', 'ownerId', 'primaryOwnerId'] as $param) {
            $cases = [
                ['not ' . $a, $exceptA],
                [['not', $a], $exceptA],
                [['not', $a, $b], $exceptAB],
                ["not $a, $b", $exceptAB],
                ['NOT ' . $a, $exceptA],
            ];

            foreach ($cases as [$value, $expected]) {
                $ids = $sorted($find()->$param($value)->ids());
                $check($ids === $expected, "$label $param(" . json_encode($value) . ') must return every other ' . $label . ': ' . json_encode([count($ids), count($expected)]));
                $check((int)$find()->$param($value)->count() === count($expected), "$label $param(" . json_encode($value) . ') count must match.');
            }
        }

        // Craft::configure() sets the public `eventId` property directly, as `craft.events.sessions({ eventId: ... })` does.
        $query = $find();
        Craft::configure($query, ['eventId' => 'not ' . $a]);
        $check($sorted($query->ids()) === $exceptA, "The criteria-object $label eventId 'not' form must exclude the event.");
        $query = $find();
        Craft::configure($query, ['eventId' => $a]);
        $check($sorted($query->ids()) === $ofA, "The criteria-object $label eventId must still filter.");

        // Values that aren't IDs still fail as before.
        foreach (['not foo', ['not'], ['not', 'x']] as $invalid) {
            $threw = false;

            try {
                $find()->eventId($invalid)->ids();
            } catch (InvalidConfigException) {
                $threw = true;
            }

            $check($threw, "$label eventId(" . json_encode($invalid) . ') must still be rejected.');
        }
    }

    $twigSessions = $app->view->renderString("{{ craft.events.sessions().eventId('not ' ~ a).status(null).ids()|length }}|{{ craft.events.sessions({ eventId: 'not ' ~ a }).status(null).ids()|length }}", ['a' => $a]);
    $expected = count(array_diff(Session::find()->siteId($siteId)->status(null)->ids(), Session::find()->siteId($siteId)->status(null)->eventId($a)->ids()));
    $check($twigSessions === "$expected|$expected", 'Twig session queries must accept the documented not forms: ' . $twigSessions);
    $twigTypes = $app->view->renderString("{{ craft.events.ticketTypes().eventId(['not', a, b]).status(null).ids()|length }}", ['a' => $a, 'b' => $b]);
    $expected = count(array_diff(TicketType::find()->siteId($siteId)->status(null)->ids(), TicketType::find()->siteId($siteId)->status(null)->eventId([$a, $b])->ids()));
    $check($twigTypes === (string)$expected, 'Twig ticket type queries must accept the documented not forms: ' . $twigTypes);
} finally {
    $transaction->rollBack();
}

echo "Owner negation param regression checks passed: $checks\n";
