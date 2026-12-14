<?php

use craft\elements\User;
use craft\web\View;
use verbb\events\elements\Event;

// With SEOmatic installed, the event edit page's sidebar includes SEOmatic's SEO Preview, as it does for entries. The
// edit page is Craft's element editor, so the preview has to come through the element's sidebar HTML. Needs SEOmatic
// installed, with Display Sidebar SEO Preview on (its default).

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
$_SERVER['REQUEST_URI'] = '/' . (getenv('VERBB_TEST_CP_TRIGGER') ?: 'admin') . '/events/events';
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
$check($app->plugins->isPluginEnabled('seomatic'), 'SEOmatic must be installed and enabled.');
$check($app->request->getIsCpRequest(), 'The script runs as a control panel request.');
// PHP's CLI makes Yii treat every request as a console request, so SEOmatic skipped its element integrations' web
// handlers while plugins loaded. Install the Events integration's handlers as SEOmatic does for a CP page request.
$app->request->setIsConsoleRequest(false);
$check(isset(\nystudio107\seomatic\Seomatic::$plugin->seoElements->getAllSeoElementTypes()['event']), 'SEOmatic registers the Events integration.');
\verbb\events\integrations\seomatic\Event::installEventHandlers();
$check(\nystudio107\seomatic\Seomatic::$settings->displayPreviewSidebar, 'SEOmatic’s Display Sidebar SEO Preview setting must be on.');
$app->user->setIdentity(User::find()->admin()->status(null)->one());
$app->view->setTemplateMode(View::TEMPLATE_MODE_CP);

// An event whose type has URLs, so it has a URI to preview.
$event = Event::find()->status(null)->uri(':notempty:')->one();
$check($event !== null, 'An event with a URI is required.');

$html = $event->getSidebarHtml(false);
$check(str_contains($html, 'SEO Preview'), 'The event sidebar includes SEOmatic’s SEO Preview.');
$check(str_contains($html, $event->uri), 'The preview is for the event’s own URL.');

// Without a URI there's nothing to preview, as for entries.
$event->uri = null;
$check(!str_contains($event->getSidebarHtml(false), 'SEO Preview'), 'An event without a URI gets no SEO Preview.');

echo "Passed $checks SEOmatic event sidebar checks on PHP " . PHP_VERSION . ".\n";
