<?php
namespace verbb\events\services;

use verbb\events\Events;
use verbb\events\elements\Ticket;
use verbb\events\events\PdfEvent;
use verbb\events\events\PdfRenderOptionsEvent;
use verbb\events\helpers\TimeZones;
use verbb\events\models\Settings;

use Craft;
use craft\helpers\FileHelper;
use craft\helpers\UrlHelper;
use craft\web\View;

use craft\commerce\elements\Order;
use craft\commerce\models\LineItem;

use Dompdf\Dompdf;
use Dompdf\Options;

use yii\base\Component;
use yii\base\ErrorException;
use yii\base\Exception;

use Throwable;

use Twig\Extension\CoreExtension;

class Pdf extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_BEFORE_RENDER_PDF = 'beforeRenderPdf';
    public const EVENT_AFTER_RENDER_PDF = 'afterRenderPdf';
    public const EVENT_MODIFY_RENDER_OPTIONS = 'modifyRenderOptions';


    // Public Methods
    // =========================================================================

    public function getPdfUrl(Order $order, ?LineItem $lineItem = null, ?string $option = null): string
    {
        $currentSite = Craft::$app->getSites()->getCurrentSite();

        // Tickets moved to another order before Events 3.5 still have the old order's line item, so link to the whole order
        if ($lineItem && $lineItem->orderId !== $order->id) {
            $lineItem = null;
        }

        return UrlHelper::actionUrl('events/downloads/pdf', array_filter([
            'number' => $order->number ?? null,
            'option' => $option ?? null,
            'lineItemId' => $lineItem->id ?? null,
            'site' => $currentSite->handle,
        ]));
    }

    public function renderPdf(array $tickets, ?Order $order = null, ?LineItem $lineItem = null, ?string $option = '', ?string $templatePath = null): string
    {
        /* @var Settings $settings */
        $settings = Events::$plugin->getSettings();
        $format = null;

        $request = Craft::$app->getRequest();

        if (!$request->getIsConsoleRequest()) {
            $format = $request->getParam('format');
        }

        if (!$templatePath) {
            $templatePath = $settings->ticketPdfPath;
        }

        $variables = compact('order', 'tickets', 'lineItem', 'option');

        // Trigger a 'beforeRenderPdf' event
        $event = new PdfEvent([
            'order' => $order,
            'option' => $option,
            'template' => $templatePath,
            'variables' => $variables,
        ]);
        $this->trigger(self::EVENT_BEFORE_RENDER_PDF, $event);

        if ($event->pdf !== null) {
            return $event->pdf;
        }

        $variables = $event->variables;
        $variables['order'] = $event->order;
        $variables['option'] = $event->option;

        // Set Craft to the site template mode
        $view = Craft::$app->getView();
        $oldTemplateMode = $view->getTemplateMode();
        $view->setTemplateMode(View::TEMPLATE_MODE_SITE);

        if (!$event->template || !$view->doesTemplateExist($event->template)) {
            // Restore the original template mode
            $view->setTemplateMode($oldTemplateMode);

            throw new Exception('PDF template file does not exist.');
        }

        try {
            $html = $this->_renderTemplate($event->template, $variables);
        } catch (Throwable $e) {
            // Twig errors aren't `yii\base\Exception`s, so catch everything to log the error and render the fallback.
            // Set the pdf html to the render error.
            if ($order) {
                Craft::error('Ticket PDF render error. Order number: ' . $order->getShortNumber() . '. ' . $e->getMessage());
            }

            if ($tickets) {
                Craft::error('Ticket PDF render error. Ticket key: ' . $tickets[0]->uid . '. ' . $e->getMessage());
            }

            Craft::$app->getErrorHandler()->logException($e);
            $html = Craft::t('events', 'An error occurred while generating this PDF.');
        }

        // Restore the original template mode
        $view->setTemplateMode($oldTemplateMode);

        $dompdf = new Dompdf();

        // Set the config options
        $tempPath = Craft::$app->getPath()->getTempPath();
        $dompdfTempDir = $tempPath . DIRECTORY_SEPARATOR . 'events_dompdf';
        $dompdfFontCache = $tempPath . DIRECTORY_SEPARATOR . 'events_dompdf';
        $dompdfLogFile = $tempPath . DIRECTORY_SEPARATOR . 'events_dompdf.htm';

        // Ensure directories are created
        FileHelper::createDirectory($dompdfTempDir);
        FileHelper::createDirectory($dompdfFontCache);

        if (!FileHelper::isWritable($dompdfLogFile)) {
            throw new ErrorException("Unable to write to file: $dompdfLogFile");
        }

        if (!FileHelper::isWritable($dompdfFontCache)) {
            throw new ErrorException("Unable to write to folder: $dompdfFontCache");
        }

        if (!FileHelper::isWritable($dompdfTempDir)) {
            throw new ErrorException("Unable to write to folder: $dompdfTempDir");
        }

        $isRemoteEnabled = $settings->pdfAllowRemoteImages;

        $options = new Options();
        $options->setTempDir($dompdfTempDir);
        $options->setFontCache($dompdfFontCache);
        $options->setFontDir($dompdfFontCache);
        $options->setLogOutputFile($dompdfLogFile);
        $options->setIsRemoteEnabled($isRemoteEnabled);
        $options->setDefaultFont('sans-serif');

        // Set additional render options
        if ($this->hasEventHandlers(self::EVENT_MODIFY_RENDER_OPTIONS)) {
            $this->trigger(self::EVENT_MODIFY_RENDER_OPTIONS, new PdfRenderOptionsEvent([
                'options' => $options,
            ]));
        }

        $dompdf->setOptions($options);

        // Paper Size and Orientation
        $pdfPaperSize = $settings->pdfPaperSize;
        $pdfPaperOrientation = $settings->pdfPaperOrientation;
        $dompdf->setPaper($pdfPaperSize, $pdfPaperOrientation);

        $dompdf->loadHtml($html);

        if ($format === 'plain') {
            return $html;
        }

        $dompdf->render();

        // Trigger an 'afterRenderPdf' event
        $event = new PdfEvent([
            'order' => $event->order,
            'option' => $event->option,
            'template' => $event->template,
            'variables' => $variables,
            'pdf' => $dompdf->output(),
        ]);
        $this->trigger(self::EVENT_AFTER_RENDER_PDF, $event);

        return $event->pdf;
    }


    // Private Methods
    // =========================================================================

    private function _renderTemplate(string $template, array $variables): string
    {
        // Render dates in the system time zone rather than the signed-in user's preferred one. Craft uses that for control
        // panel requests, which also run the queue that sends order emails.
        $view = Craft::$app->getView();
        $formatter = Craft::$app->getFormatter();
        $twig = $view->getTwig()->getExtension(CoreExtension::class);
        $appTimeZone = Craft::$app->getTimeZone();
        $formatterTimeZone = $formatter->timeZone;
        $twigTimeZone = $twig->getTimezone();
        $systemTimeZone = TimeZones::system();

        try {
            Craft::$app->setTimeZone($systemTimeZone);
            $formatter->timeZone = $systemTimeZone;
            $twig->setTimezone($systemTimeZone);

            return $view->renderTemplate($template, $variables);
        } finally {
            Craft::$app->setTimeZone($appTimeZone);
            $formatter->timeZone = $formatterTimeZone;
            $twig->setTimezone($twigTimeZone);
        }
    }
}
