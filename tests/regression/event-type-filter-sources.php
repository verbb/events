<?php

use craft\helpers\Json;
use verbb\events\elements\conditions\events\EventTypeConditionRule;
use verbb\events\elements\Event;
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
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ACCEPT'] = 'application/json';
$_SERVER['REQUEST_URI'] = '/admin/actions/element-indexes/filter-hud';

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
$admin = craft\elements\User::find()->admin()->status(null)->one();
$check($admin !== null, 'An admin user is required.');
$app->request->setIsCpRequest(true);
$app->user->setIdentity($admin);

// Add a custom source, with and without its own Event Type rule.
$withoutRule = Event::createCondition();
$withRule = Event::createCondition();
$rule = $withRule->createConditionRule(EventTypeConditionRule::class);
$rule->setValues([$type->uid]);
$withRule->addConditionRule($rule);
$sources = $app->elementSources->getSources(Event::class, 'index');
$sources[] = ['type' => 'custom', 'key' => 'custom:without-rule', 'label' => 'Without', 'condition' => $withoutRule->getConfig()];
$sources[] = ['type' => 'custom', 'key' => 'custom:with-rule', 'label' => 'With', 'condition' => $withRule->getConfig()];
(new ReflectionProperty($app->elementSources, 'sources'))->setValue($app->elementSources, [Event::class => ['index' => $sources, 'modal' => $sources]]);

$filters = static function(string $source, string $context) use ($app, $siteId): string {
    $app->controller = null;
    $app->request->setBodyParams([
        'elementType' => Event::class,
        'source' => $source,
        'context' => $context,
        'siteId' => $siteId,
        'criteria' => ['siteId' => $siteId],
        'id' => 'filter-fixture',
        $app->request->csrfParam => $app->request->getCsrfToken(),
    ]);

    return $app->runAction('element-indexes/filter-hud')->data['hudHtml'];
};

foreach (['index', 'modal'] as $context) {
    foreach (['*' => true, "eventType:$type->uid" => false, 'custom:without-rule' => true, 'custom:with-rule' => false] as $source => $offered) {
        $html = $filters($source, $context);
        $check(str_contains($html, 'Post Date') || str_contains($html, 'Start Date'), "$context $source: the other filters must be offered.");
        $check(str_contains($html, 'Event Type') === $offered, "$context $source: the Event Type filter must " . ($offered ? '' : 'not ') . 'be offered.');
    }
}

// The builder posts its settings back each time a filter is added or changed, so the rule must stay out then as well.
foreach (['*' => true, "eventType:$type->uid" => false] as $source => $offered) {
    $condition = Event::createCondition();
    $condition->sourceKey = $source;
    $config = Json::decode(Json::encode($condition->toArray()));
    $rebuilt = $app->conditions->createCondition(['class' => $condition::class]);
    Craft::configure($rebuilt, $config);
    $rules = array_filter($rebuilt->getSelectableConditionRules(), static fn($selectable) => $selectable instanceof EventTypeConditionRule);
    $check((bool)$rules === $offered, "$source: the Event Type filter must " . ($offered ? '' : 'not ') . 'be offered after the filters are redrawn.');
}

echo "Event type filter source checks passed: $checks\n";
