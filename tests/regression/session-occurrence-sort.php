<?php

use craft\helpers\StringHelper;
use verbb\events\elements\db\SessionQuery;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\Events;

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
$pageSize = 5;
$transaction = $app->db->beginTransaction();

try {
    // Twelve occurrences of one series, then four one-off sessions, so the one-off ones have the latest dates and IDs.
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Occurrence sort fixture', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $groupUid = StringHelper::UUID();
    $occurrences = [];
    $oneOffs = [];

    for ($i = 1; $i <= 16; $i++) {
        $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime("+1 month +$i days"), 'endDate' => new DateTime("+1 month +$i days +1 hour"), 'groupUid' => $i <= 12 ? $groupUid : null]);
        $save($session);

        if ($i <= 12) {
            $occurrences[] = (int)$session->id;
        } else {
            $oneOffs[] = (int)$session->id;
        }
    }

    $find = static fn(string|array $orderBy): SessionQuery => Session::find()->siteId($siteId)->status(null)->eventId($event->id)->orderBy($orderBy);
    $ids = static fn(array $sessions): array => array_map(static fn(Session $session): int => (int)$session->id, $sessions);
    $orders = [
        'ascending' => ['isRecurring ASC', [...$oneOffs, ...$occurrences]],
        'descending' => ['isRecurring DESC', [...$occurrences, ...$oneOffs]],
        'then by start date' => [['isRecurring' => SORT_ASC, 'startDate' => SORT_DESC], [...array_reverse($oneOffs), ...array_reverse($occurrences)]],
        'after start date' => [['startDate' => SORT_DESC, 'isRecurring' => SORT_ASC], [...array_reverse($oneOffs), ...array_reverse($occurrences)]],
    ];

    foreach ($orders as $label => [$orderBy, $expected]) {
        $paged = [];

        for ($offset = 0; $offset < count($expected); $offset += $pageSize) {
            array_push($paged, ...$ids($find($orderBy)->offset($offset)->limit($pageSize)->all()));
        }

        $check($paged === $expected, "Occurrence sort $label: pages must follow the sort across every session: " . json_encode([$paged, $expected]));
        $check($ids($find($orderBy)->all()) === $expected, "Occurrence sort $label: the full list must match.");
        $check(array_map('intval', $find($orderBy)->limit($pageSize)->ids()) === array_slice($expected, 0, $pageSize), "Occurrence sort $label: ids() must match.");
        $check(array_map('intval', array_column($find($orderBy)->limit($pageSize)->asArray()->all(), 'id')) === array_slice($expected, 0, $pageSize), "Occurrence sort $label: array results must match.");
        $check((int)$find($orderBy)->inReverse()->one()->id === end($expected), "Occurrence sort $label: a reversed query must start from the other end.");
        $check((int)$find($orderBy)->count() === count($expected), "Occurrence sort $label: the count must be unchanged.");
    }

    // The filter with the same name still works alongside the sort.
    $check($ids($find('isRecurring ASC')->isRecurring(false)->all()) === $oneOffs, 'The isRecurring param must still filter.');
    $check(count($find('isRecurring ASC')->distinct()->limit($pageSize)->all()) === $pageSize, 'A distinct query must still run.');
} finally {
    $transaction->rollBack();
}

echo "Session occurrence sort checks passed: $checks\n";
