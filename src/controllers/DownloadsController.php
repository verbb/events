<?php
namespace verbb\events\controllers;

use verbb\events\Events;
use verbb\events\elements\PurchasedTicket;
use verbb\events\models\Settings;

use Craft;
use craft\web\Controller;
use craft\web\Response;

use craft\commerce\elements\Order;
use craft\commerce\Plugin as Commerce;

use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;

use verbb\base\helpers\Locale as LocaleHelper;

class DownloadsController extends Controller
{
    // Properties
    // =========================================================================

    protected array|bool|int $allowAnonymous = true;


    // Public Methods
    // =========================================================================

    public function actionPdf(): Response|string
    {
        /* @var Settings $settings */
        $settings = Events::$plugin->getSettings();

        $lineItem = null;

        $number = $this->request->getRequiredParam('number');
        $option = $this->request->getParam('option', '');
        $lineItemId = $this->_positiveIntegerParam('lineItemId');
        $ticketId = $this->_positiveIntegerParam('ticketId');

        $format = $this->request->getParam('format');
        $attach = $this->request->getParam('attach');

        $siteHandle = $this->request->getParam('site');
        $site = Craft::$app->getSites()->getPrimarySite();

        if ($siteHandle) {
            if ($requestedSite = Craft::$app->getSites()->getSiteByHandle($siteHandle)) {
                $site = $requestedSite;
            }
        }

        if (!is_string($number) || trim($number) === '') {
            throw new BadRequestHttpException('Invalid order number.');
        }

        $order = Order::find()
            ->number(trim($number))
            ->isCompleted(true)
            ->status(null)
            ->one();

        if (!$order) {
            throw new NotFoundHttpException('No order found.');
        }

        if ($lineItemId !== null) {
            $lineItem = Commerce::getInstance()->getLineItems()->getLineItemById($lineItemId);

            if (!$lineItem || $lineItem->orderId !== $order->id) {
                throw new NotFoundHttpException('No line item found.');
            }
        }

        // Cancelled tickets can't be checked in, so they aren't issued
        $query = PurchasedTicket::find()
            ->orderId($order->id)
            ->reservationStatus(PurchasedTicket::RESERVATION_STATUS_ACTIVE);

        if ($ticketId !== null) {
            $query->id($ticketId);
        }

        if ($lineItemId !== null) {
            $query->lineItemId($lineItemId);
        }

        $purchasedTickets = $query->all();

        if (!$purchasedTickets) {
            throw new NotFoundHttpException('No purchased tickets found.');
        }

        $pdf = null;

        // Switch to use the correct site/language
        LocaleHelper::switchAppLanguage($site->language, null, function() use (&$pdf, $purchasedTickets, $order, $lineItem, $option) {
            $pdf = Events::$plugin->getPdf()->renderPdf($purchasedTickets, $order, $lineItem, $option);
        });

        $filenameFormat = $settings->ticketPdfFilenameFormat;
        $fileName = $this->getView()->renderObjectTemplate($filenameFormat, $order);

        if (!$fileName) {
            if ($order) {
                $fileName = 'Ticket-' . $order->number;
            } else {
                $fileName = 'Ticket';
            }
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
        $value = $this->request->getParam($name);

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
