<?php
namespace verbb\events\controllers;

use verbb\events\Events;
use verbb\events\elements\PurchasedTicket;
use verbb\events\helpers\Locale;
use verbb\events\models\Settings;

use Craft;
use craft\web\Controller;
use craft\web\Response;

use craft\commerce\elements\Order;
use craft\commerce\Plugin as Commerce;

use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;

class DownloadsController extends Controller
{
    // Properties
    // =========================================================================

    protected array|bool|int $allowAnonymous = true;


    // Public Methods
    // =========================================================================

    public function actionPdf(): Response|string
    {
        $request = Craft::$app->getRequest();

        /* @var Settings $settings */
        $settings = Events::$plugin->getSettings();

        $lineItem = null;

        $number = $request->getRequiredParam('number');
        $option = $request->getParam('option', '');
        $lineItemId = $this->_positiveIntegerParam('lineItemId');
        $ticketId = $this->_positiveIntegerParam('ticketId');

        $format = $request->getParam('format');
        $attach = $request->getParam('attach');

        $siteHandle = $request->getParam('site');
        $site = Craft::$app->getSites()->getPrimarySite();

        if ($siteHandle) {
            if ($requestedSite = Craft::$app->getSites()->getSiteByHandle($siteHandle)) {
                $site = $requestedSite;
            }
        }

        if (!is_string($number) || trim($number) === '') {
            throw new BadRequestHttpException('Invalid order number.');
        }

        // The order number is what authorizes the download, and tickets only exist on completed orders
        $order = Order::find()
            ->number(trim($number))
            ->isCompleted(true)
            ->one();

        if (!$order) {
            throw new NotFoundHttpException('No order found.');
        }

        if ($lineItemId !== null) {
            $lineItem = Commerce::getInstance()->getLineItems()->getLineItemById($lineItemId);

            if (!$lineItem || (int)$lineItem->orderId !== (int)$order->id) {
                throw new NotFoundHttpException('No line item found.');
            }
        }

        // Always keep tickets within the order, so a ticket ID can only narrow the order's own tickets
        $purchasedTickets = PurchasedTicket::find()
            ->orderId($order->id);

        if ($ticketId !== null) {
            $purchasedTickets->id($ticketId);
        }

        // Switch to use the correct site/language
        $originalLanguage = Craft::$app->language;
        $originalFormattingLocale = Craft::$app->formattingLocale;

        Locale::switchAppLanguage($site->language);

        $pdf = Events::$plugin->getPdf()->renderPdf($purchasedTickets, $order, $lineItem, $option);

        // Set previous language back
        Locale::switchAppLanguage($originalLanguage, $originalFormattingLocale);

        $filenameFormat = $settings->ticketPdfFilenameFormat;
        $fileName = $this->getView()->renderObjectTemplate($filenameFormat, $order);

        if (!$fileName) {
            $fileName = 'Ticket-' . $order->number;
        }

        $options = [
            'mimeType' => 'application/pdf',
        ];

        if ($attach) {
            $options['inline'] = true;
        }

        if ($format === 'plain') {
            return $pdf;
        }

        return Craft::$app->getResponse()->sendContentAsFile($pdf, $fileName . '.pdf', $options);
    }


    // Private Methods
    // =========================================================================

    private function _positiveIntegerParam(string $name): ?int
    {
        $value = Craft::$app->getRequest()->getParam($name);

        if ($value === null || $value === '') {
            return null;
        }

        if (!is_int($value) && !is_string($value)) {
            throw new BadRequestHttpException("Invalid $name.");
        }

        $value = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => [
                'min_range' => 1,
            ],
        ]);

        if ($value === false) {
            throw new BadRequestHttpException("Invalid $name.");
        }

        return $value;
    }
}
