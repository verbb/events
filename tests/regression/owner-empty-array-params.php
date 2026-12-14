<?php

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;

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
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Owner empty array', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+3 months'), 'endDate' => new DateTime('+3 months +2 hours')]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'General', 'price' => 10, 'capacity' => 5]));

    foreach ([Session::class => 'session', TicketType::class => 'ticket type'] as $class => $label) {
        $find = static fn() => $class::find()->siteId($siteId)->status(null);
        $all = count($find()->ids());
        $check($all > 0, "There must be {$label}s to filter.");

        // An empty list of owners (for example the IDs of a query that matched no events) matches nothing.
        foreach (['eventId', 'ownerId', 'primaryOwnerId', 'event', 'owner', 'primaryOwner'] as $param) {
            $check($find()->$param([])->ids() === [], "$label $param([]) must match nothing.");
            $check((int)$find()->$param([])->count() === 0, "$label $param([]) count must be 0.");
            $check($find()->$param([])->one() === null && !$find()->$param([])->exists(), "$label $param([]) one()/exists() must find nothing.");
        }

        // Unset and null still mean "no filter", and IDs still filter.
        $check(count($find()->eventId(null)->ids()) === $all, "$label eventId(null) must not filter.");
        $check(count($find()->ids()) === $all, "An unfiltered $label query is unchanged.");
        $check(count($find()->eventId($event->id)->ids()) === 1 && count($find()->eventId([$event->id])->ids()) === 1, "$label eventId(id) still filters.");
    }

    // The template pattern from the report: feed the IDs of an event query that matched nothing into the next query.
    $output = $app->view->renderString("{% set ids = craft.events.events().slug('owner-empty-array-no-such-event').ids() %}{{ ids|length }}|{{ craft.events.sessions().eventId(ids).status(null).ids()|length }}|{{ craft.events.ticketTypes().eventId(ids).status(null).ids()|length }}");
    $check($output === '0|0|0', 'Twig session and ticket type queries fed an empty ID list must return nothing: ' . $output);
} finally {
    $transaction->rollBack();
}

echo "Owner empty array regression checks passed: $checks\n";
