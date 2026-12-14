<?php

use craft\events\RegisterTemplateRootsEvent;
use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use craft\web\View;
use verbb\events\Events;
use yii\base\Event as YiiEvent;
use yii\log\Logger;

$appPath = getenv('VERBB_TEST_APP');

if (!$appPath) {
    throw new RuntimeException('Set VERBB_TEST_APP to a populated Craft installation.');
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

// Templates with errors, in a temporary site template root of their own.
$root = $app->getPath()->getTempPath() . '/events-pdf-render-errors-' . StringHelper::randomString(8);
FileHelper::createDirectory($root);
file_put_contents($root . '/ok.twig', '<p>Tickets: {{ tickets|length }}</p>');
file_put_contents($root . '/runtime-error.twig', '<p>{{ [1]|merge(1) }}</p>');
file_put_contents($root . '/syntax-error.twig', '<p>{% if %}</p>');
YiiEvent::on(View::class, View::EVENT_REGISTER_SITE_TEMPLATE_ROOTS, static function(RegisterTemplateRootsEvent $event) use ($root): void {
    $event->roots['pdf-render-errors'] = $root;
});

$pdf = Events::$plugin->getPdf();
$view = $app->getView();
$loggedError = static fn(): bool => (bool)array_filter(Craft::getLogger()->messages, static fn(array $message) => $message[1] === Logger::LEVEL_ERROR);

try {
    $view->setTemplateMode(View::TEMPLATE_MODE_CP);
    $output = $pdf->renderPdf([], null, null, '', 'pdf-render-errors/ok');
    $check(str_starts_with($output, '%PDF'), 'A working template renders a PDF.');
    $check($view->getTemplateMode() === View::TEMPLATE_MODE_CP, 'The template mode is restored after rendering.');

    foreach (['runtime-error' => 'a Twig runtime error', 'syntax-error' => 'a Twig syntax error'] as $template => $label) {
        $view->setTemplateMode(View::TEMPLATE_MODE_CP);
        Craft::getLogger()->messages = [];

        try {
            $output = $pdf->renderPdf([], null, null, '', 'pdf-render-errors/' . $template);
            $error = null;
        } catch (Throwable $e) {
            $output = null;
            $error = $e;
        }

        $check($error === null, "A template with $label falls back instead of throwing (got " . ($error ? $error::class . ': ' . $error->getMessage() : '') . ').');
        // The fallback is a PDF that says "An error occurred while generating this PDF."
        $check(str_starts_with((string)$output, '%PDF'), "A template with $label still renders a PDF.");
        $check($view->getTemplateMode() === View::TEMPLATE_MODE_CP, "The template mode is restored after $label.");
        $check($loggedError(), "The error from $label is logged.");
    }

    echo "Passed $checks PDF render error checks on PHP " . PHP_VERSION . ".\n";
} finally {
    FileHelper::removeDirectory($root);
}
