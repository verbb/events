<?php
namespace verbb\events\controllers;

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\models\Settings;

use Craft;
use craft\models\Site;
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
        $sitesService = Craft::$app->getSites();
        $requestedSite = $siteHandle ? $sitesService->getSiteByHandle($siteHandle) : null;
        $site = $requestedSite ?? $sitesService->getPrimarySite();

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
            ->reservationStatus(PurchasedTicket::RESERVATION_STATUS_ACTIVE)
            // Allocation order. The default order moves tickets created a second later to the front.
            ->orderBy(['elements.id' => SORT_ASC]);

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

        // Tickets get their event, session and ticket type from the current site, which is the one the URL resolves to. That
        // isn't always the link's site, so load them again on it.
        if ($requestedSite && $requestedSite->id !== $sitesService->getCurrentSite()->id && $this->_hasEventsOnSite($purchasedTickets, $requestedSite)) {
            $sitesService->setCurrentSite($requestedSite);
            $purchasedTickets = $query->all();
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

    /**
     * Returns whether every event the purchased tickets have on the current site is on the given site too. An order can
     * be viewed on a site that doesn't have all of its events, and those would lose their details in the PDF.
     */
    private function _hasEventsOnSite(array $purchasedTickets, Site $site): bool
    {
        $eventIds = array_unique(array_filter(array_map(fn($purchasedTicket) => $purchasedTicket->getEvent()?->id, $purchasedTickets)));

        return !$eventIds || (int)Event::find()->id($eventIds)->siteId($site->id)->status(null)->count() === count($eventIds);
    }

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
