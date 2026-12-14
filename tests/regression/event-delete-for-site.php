<?php

use craft\elements\User;
use verbb\events\Events;
use verbb\events\elements\Event;
use yii\web\ForbiddenHttpException;

// An event exists on every site of its event type, so "Delete event for this site" can't remove it from one site: Craft
// deletes the site's row and its resave recreates it from another site, overwriting the site's content (and enabling it
// if it was disabled there). The action must not be offered or run. Covers both reported cases: an event translated
// and enabled on the second site, and one translated and disabled there.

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
$type = null;

foreach (Events::$plugin->getEventTypes()->getAllEventTypes() as $candidate) {
    if (count($candidate->getSiteSettings()) > 1) {
        $type = $candidate;
        break;
    }
}

$check($type !== null, 'An event type enabled for two sites is required.');
[$siteA, $siteB] = array_slice(array_keys($type->getSiteSettings()), 0, 2);
$admin = User::find()->admin()->status(null)->one();
$check($admin !== null, 'An admin user is required.');
$app->getUser()->setIdentity($admin);
$app->getRequest()->enableCsrfValidation = false;
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$siteRow = static fn(Event $event, int $siteId): array|false => (new craft\db\Query())
    ->select(['title', 'slug', 'enabled'])
    ->from(craft\db\Table::ELEMENTS_SITES)
    ->where(['elementId' => $event->id, 'siteId' => $siteId])
    ->one();
$transaction = $app->db->beginTransaction();

try {
    $events = [];
    $results = [];

    foreach (['enabled' => true, 'disabled' => false] as $case => $enabledOnB) {
        $event = new Event(['title' => "Spring Concert $case", 'slug' => "spring-concert-$case", 'typeId' => $type->id, 'siteId' => $siteA]);
        $save($event);
        $translated = Event::find()->id($event->id)->siteId($siteB)->status(null)->one();
        $translated->title = "Frühlingskonzert $case";
        $translated->slug = "fruehlingskonzert-$case";
        $translated->setEnabledForSite($enabledOnB);
        $save($translated);
        $before = $siteRow($event, $siteB);
        $check($before['title'] === "Frühlingskonzert $case" && (bool)$before['enabled'] === $enabledOnB, "Fixture ($case on the second site): " . json_encode($before));

        // Post the action, as the edit page's menu item does.
        $app->getRequest()->setBodyParams(['elementId' => $event->id, 'siteId' => $siteB]);
        $refused = false;

        try {
            $app->runAction('elements/delete-for-site');
        } catch (ForbiddenHttpException) {
            $refused = true;
        }

        $events[$case] = $event;
        $results[$case] = ['before' => $before, 'after' => $siteRow($event, $siteB), 'refused' => $refused];
    }

    // In both cases the second site keeps its own content and status, and the action is refused.
    $unchanged = array_filter($results, static fn(array $result) => $result['after'] === $result['before']);
    $check(count($unchanged) === count($results), 'The second site keeps its title, slug and status: ' . json_encode($results, JSON_UNESCAPED_UNICODE));

    foreach ($events as $case => $event) {
        $check($results[$case]['refused'], "Deleting the event for the second site is refused ($case).");
        $check($siteRow($event, $siteA)['title'] === "Spring Concert $case", "The first site is untouched ($case).");

        // The edit page's action menu (on the second site) doesn't offer it, while Delete event is still offered.
        $translated = Event::find()->id($event->id)->siteId($siteB)->status(null)->one();
        $labels = array_map(static fn(array $item) => (string)($item['label'] ?? ''), $translated->getActionMenuItems());
        $check(!array_filter($labels, static fn(string $label) => str_contains($label, 'for this site')), "The action menu doesn’t offer “Delete event for this site” ($case): " . json_encode($labels));
        $check(in_array('Delete event', $labels, true), "The action menu still offers “Delete event” ($case): " . json_encode($labels));
        $check(!$app->getElements()->canDeleteForSite($translated, $admin), "An admin can’t delete the event for one site ($case).");
    }
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks event delete-for-site checks on PHP " . PHP_VERSION . ".\n";
