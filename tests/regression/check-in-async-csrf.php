<?php

use craft\events\RegisterTemplateRootsEvent;
use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use craft\web\View;
use verbb\events\controllers\TicketsController;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\Events;
use yii\base\Event as YiiEvent;

// The check-in form always includes its CSRF token. With Craft's `asyncCsrfInputs` on, a script fills in the token instead,
// and the check-in page doesn't output that script. The token must not end up in a template cache that other pages share.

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
$_SERVER['REQUEST_URI'] = '/actions/events/tickets/check-in';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_ACCEPT'] = 'text/html';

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
$siteId = (int)$app->sites->getPrimarySite()->id;
$app->sites->setCurrentSite($siteId);
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};

// The guide's custom template, which isn't a full page, and the same form in one
$form = '<form method="post">{{ csrfInput() }}{{ actionInput("events/tickets/check-in") }}{{ hiddenInput("uid", purchasedTicket.uid) }}</form>';
$root = $app->getPath()->getTempPath() . '/events-check-in-' . StringHelper::randomString(8);
$cacheKey = basename($root);
FileHelper::createDirectory($root);
file_put_contents($root . '/part.twig', $form);
file_put_contents($root . '/page.twig', "<!doctype html><html><head></head><body>$form</body></html>");
file_put_contents($root . '/cached.twig', $form . '{% cache globally using key "' . $cacheKey . '" for 1 minute %}<form method="post" class="footer">{{ csrfInput() }}</form>{% endcache %}');
YiiEvent::on(View::class, View::EVENT_REGISTER_SITE_TEMPLATE_ROOTS, static function(RegisterTemplateRootsEvent $event) use ($root): void {
    $event->roots['check-in-async-csrf'] = $root;
});

$settings = Events::$plugin->getSettings();
$settings->checkinLogin = false;
$config = $app->config->getGeneral();
$transaction = $app->db->beginTransaction();

try {
    $event = new Event(['title' => 'Check-in', 'typeId' => $type->id, 'siteId' => $siteId, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+30 days 10:00'), 'endDate' => new DateTime('+30 days 12:00')]));
    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 25]));
    $event->updateTickets();
    $ticket = Ticket::find()->eventId($event->id)->one();
    $purchase = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $ticket->sessionId, 'ticketTypeId' => $ticket->typeId, 'ticketId' => $ticket->id, 'checkedIn' => false]);
    $save($purchase);
    $app->request->setQueryParams(['uid' => PurchasedTicket::find()->id($purchase->id)->one()->uid]);
    $render = static fn(): string => (new TicketsController('tickets', Events::$plugin))->runAction('check-in');

    foreach (['' => 'The default page', 'check-in-async-csrf/part' => 'A custom template', 'check-in-async-csrf/page' => 'A custom template that’s a full page'] as $template => $label) {
        $settings->checkinTemplate = $template;

        foreach ([false, true] as $async) {
            $config->asyncCsrfInputs = $async;
            $html = $render();
            $setting = $async ? 'on' : 'off';
            $check(preg_match('/<input[^>]*name="' . preg_quote($app->request->csrfParam, '/') . '"[^>]*value="[^"]+"/', $html) === 1, "$label has the token with the setting $setting.");
            $check(!str_contains($html, 'craft-csrf-input'), "$label has no placeholder with the setting $setting.");
        }
    }

    $settings->checkinTemplate = 'check-in-async-csrf/error';

    // A cached block with a form of its own, which other pages share. It has to keep the placeholder and its script.
    $settings->checkinTemplate = 'check-in-async-csrf/cached';
    $config->asyncCsrfInputs = true;
    $config->enableTemplateCaching = true;
    $input = '/<input[^>]*name="' . preg_quote($app->request->csrfParam, '/') . '"[^>]*value="[^"]+"/';
    $cached = static fn(): ?string => $app->templateCaches->getTemplateCache($cacheKey, true);

    foreach (['fills the cache' => false, 'uses the cache' => true] as $label => $isCached) {
        $check(($cached() !== null) === $isCached, "The block is only cached once a page has rendered it ($label).");
        $html = $render();
        $check(preg_match_all($input, $html) === 2 && !str_contains($html, 'craft-csrf-input'), "Both forms have the token when the page $label.");
        $check($cached() === '<form method="post" class="footer"><craft-csrf-input></craft-csrf-input></form>', "The cached block keeps the placeholder when the page $label: " . json_encode($cached()));
    }

    // Nothing to fill in, so an error page doesn't start a session for a token
    $settings->checkinTemplate = '';
    $app->request->setQueryParams(['uid' => 'missing']);
    $app->response->getHeaders()->removeAll();
    $check(preg_match($input, $render()) === 0 && !$app->response->getHeaders()->has('Cache-Control'), 'A page without the form has no token.');
} finally {
    $transaction->rollBack();
    FileHelper::removeDirectory($root);
}

echo "Passed $checks check-in CSRF input checks on PHP " . PHP_VERSION . ".\n";
