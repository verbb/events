<?php
namespace verbb\events\controllers;

use verbb\events\Events;
use verbb\events\elements\PurchasedTicket;
use verbb\events\models\Settings;

use Craft;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Html;
use craft\helpers\StringHelper;
use craft\web\Controller;
use craft\web\View;

use yii\web\Response;

class TicketsController extends Controller
{
    // Properties
    // =========================================================================

    protected array|bool|int $allowAnonymous = true;


    // Public Methods
    // =========================================================================

    public function actionCheckIn(array $variables = []): Response|string
    {
        /* @var Settings $settings */
        $settings = Events::$plugin->getSettings();

        $uid = $this->request->getBodyParam('uid', $this->request->getQueryParam('uid'));

        if ($settings->checkinLogin && !Craft::$app->getUser()->checkPermission('events-checkInTickets')) {
            return $this->_handleResponse([
                'error' => Craft::t('events', 'You do not have permission to check in tickets.'),
            ]);
        }

        if (!is_string($uid) || !StringHelper::isUUID($uid)) {
            return $this->_handleResponse([
                'error' => Craft::t('events', 'Could not find ticket SKU.'),
            ]);
        }

        $purchasedTicket = PurchasedTicket::find()->uid(Db::escapeParam($uid))->one();

        if (!$purchasedTicket) {
            return $this->_handleResponse([
                'error' => Craft::t('events', 'Could not find ticket SKU.'),
            ]);
        }

        if (!$purchasedTicket->getIsActive()) {
            return $this->_handleResponse([
                'error' => Craft::t('events', 'This ticket has been cancelled.'),
            ]);
        }

        if ($purchasedTicket->checkedIn) {
            return $this->_handleResponse([
                'error' => Craft::t('events', 'Ticket already checked in.'),
            ]);
        }

        if ($this->request->getBodyParam('confirm')) {
            $this->requirePostRequest();

            if (!Events::$plugin->getPurchasedTickets()->checkInPurchasedTicket($purchasedTicket)) {
                $purchasedTicket = PurchasedTicket::find()
                    ->id($purchasedTicket->id)
                    ->status(null)
                    ->one();

                if ($purchasedTicket?->checkedIn) {
                    $error = Craft::t('events', 'Ticket already checked in.');
                } elseif ($purchasedTicket && !$purchasedTicket->getIsActive()) {
                    $error = Craft::t('events', 'This ticket has been cancelled.');
                } else {
                    $error = Craft::t('events', 'Couldn’t check in purchased ticket.');
                }

                return $this->_handleResponse([
                    'error' => $error,
                ]);
            }

            return $this->_handleResponse([
                'success' => true,
                'purchasedTicket' => $purchasedTicket,
            ]);
        }

        return $this->_handleResponse([
            'purchasedTicket' => $purchasedTicket,
        ]);
    }

    // Private Methods
    // =========================================================================

    private function _handleResponse(array $variables): Response|string
    {
        /* @var Settings $settings */
        $settings = Events::$plugin->getSettings();

        if (Craft::$app->getRequest()->getAcceptsJson()) {
            if (isset($variables['purchasedTicket'])) {
                $variables['purchasedTicket'] = $this->_getPurchasedTicketResponse($variables['purchasedTicket']);
            }

            return $this->asJson($variables);
        }

        $user = Craft::$app->getUser();

        $oldMode = Craft::$app->getView()->getTemplateMode();
        $templateMode = View::TEMPLATE_MODE_CP;
        $template = 'events/check-in';

        if ($settings->checkinTemplate) {
            $templateMode = View::TEMPLATE_MODE_SITE;
            $template = $settings->checkinTemplate;
        }

        $html = Craft::$app->getView()->renderTemplate($template, $variables, $templateMode);
        $placeholder = Html::tag('craft-csrf-input');

        // With `asyncCsrfInputs` on, `csrfInput()` outputs a placeholder that a script fills in, and Craft only adds the
        // script to full pages. A custom template can be part of a page, so fill them in here. Doing that after rendering
        // keeps the token out of anything the template caches.
        if (str_contains($html, $placeholder)) {
            $html = str_replace($placeholder, Html::csrfInput(['async' => false]), $html);
        }

        return $html;
    }

    private function _getPurchasedTicketResponse(PurchasedTicket $purchasedTicket): array
    {
        return [
            'uid' => $purchasedTicket->uid,
            'title' => $purchasedTicket->title,
            'checkedIn' => $purchasedTicket->checkedIn,
            'checkedInDate' => $purchasedTicket->checkedInDate ? DateTimeHelper::toIso8601($purchasedTicket->checkedInDate, true) : null,
        ];
    }
}
