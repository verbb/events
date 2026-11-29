<?php
namespace verbb\events\controllers;

use verbb\events\Events;
use verbb\events\elements\PurchasedTicket;

use Craft;
use craft\web\Controller;

use yii\base\Exception;
use yii\web\HttpException;
use yii\web\Response;

class PurchasedTicketsController extends Controller
{
    // Public Methods
    // =========================================================================

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        // These actions manage every customer's tickets, and plugin actions are reachable from front-end
        // action URLs too. The CP request check is left out so staff tools on the front end keep working.
        // Door staff with only the check-in permission can still check tickets in and out.
        if (in_array($action->id, ['checkin', 'uncheckin'], true) && Craft::$app->getUser()->checkPermission('events-checkInTickets')) {
            return true;
        }

        $this->requirePermission('events-managePurchasedTickets');

        return true;
    }

    public function actionIndex(): Response
    {
        return $this->renderTemplate('events/purchased-tickets');
    }

    public function actionEdit(int $purchasedTicketId = null, PurchasedTicket $purchasedTicket = null): Response
    {
        $variables = [
            'purchasedTicketId' => $purchasedTicketId,
            'purchasedTicket' => $purchasedTicket,
            'brandNewPurchasedTicket' => false,
        ];

        if (empty($variables['purchasedTicket'])) {
            if (!empty($variables['purchasedTicketId'])) {
                $variables['purchasedTicket'] = Events::$plugin->getPurchasedTickets()->getPurchasedTicketById($purchasedTicketId);

                if (!$variables['purchasedTicket']) {
                    throw new HttpException(404);
                }
            } else {
                $variables['purchasedTicket'] = new PurchasedTicket();
                $variables['brandNewPurchasedTicket'] = true;
            }
        }

        if (!empty($variables['purchasedTicketId'])) {
            $variables['title'] = $variables['purchasedTicket']->ticketSku;
        } else {
            $variables['title'] = Craft::t('events', 'Create a Purchased Ticket');
        }

        $variables['fieldLayout'] = $variables['purchasedTicket']->getFieldLayout();

        return $this->renderTemplate('events/purchased-tickets/_edit', $variables);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();

        $request = Craft::$app->getRequest();

        $purchasedTicketId = $request->getParam('id');

        if ($purchasedTicketId) {
            $purchasedTicket = Events::$plugin->getPurchasedTickets()->getPurchasedTicketById($purchasedTicketId);
        } else {
            $purchasedTicket = new PurchasedTicket();
        }

        $purchasedTicket->id = $purchasedTicketId;
        $purchasedTicket->ticketSku = $request->getParam('ticketSku', $purchasedTicket->ticketSku);
        $purchasedTicket->checkedIn = $request->getParam('checkedIn', $purchasedTicket->checkedIn);
        $purchasedTicket->checkedInDate = $request->getParam('checkedInDate', $purchasedTicket->checkedInDate);

        $purchasedTicket->setFieldValuesFromRequest('fields');

        // Save it
        if (!Craft::$app->getElements()->saveElement($purchasedTicket)) {
            Craft::$app->getSession()->setError(Craft::t('events', 'Couldn’t save purchased ticket.'));

            // Send the purchasedTicket back to the template
            Craft::$app->getUrlManager()->setRouteParams([
                'purchasedTicket' => $purchasedTicket,
            ]);

            return null;
        }

        Craft::$app->getSession()->setNotice(Craft::t('events', 'Purchased ticket saved.'));

        return $this->redirectToPostedUrl($purchasedTicket);
    }

    public function actionDelete(): ?Response
    {
        $this->requirePostRequest();

        $purchasedTicketId = Craft::$app->getRequest()->getRequiredParam('id');
        $purchasedTicket = PurchasedTicket::findOne($purchasedTicketId);

        if (!$purchasedTicket) {
            throw new Exception(Craft::t('events', 'No purchased ticket exists with the ID “{id}”.', ['id' => $purchasedTicketId]));
        }

        if (!Craft::$app->getElements()->deleteElement($purchasedTicket)) {
            if (Craft::$app->getRequest()->getAcceptsJson()) {
                $this->asJson(['success' => false]);
            }

            Craft::$app->getSession()->setError(Craft::t('events', 'Couldn’t delete purchased ticket.'));
            Craft::$app->getUrlManager()->setRouteParams([
                'purchasedTicket' => $purchasedTicket,
            ]);

            return null;
        }

        if (Craft::$app->getRequest()->getAcceptsJson()) {
            return $this->asJson(['success' => true]);
        }

        Craft::$app->getSession()->setNotice(Craft::t('events', 'Purchased ticket deleted.'));

        return $this->redirectToPostedUrl($purchasedTicket);
    }

    public function actionCheckin(): ?Response
    {
        $this->requirePostRequest();

        $purchasedTicketId = Craft::$app->getRequest()->getRequiredParam('id');
        $purchasedTicket = PurchasedTicket::findOne($purchasedTicketId);

        if (!$purchasedTicket) {
            throw new Exception(Craft::t('events', 'No purchased ticket exists with the ID “{id}”.', ['id' => $purchasedTicketId]));
        }

        // Save any custom fields
        $purchasedTicket->setFieldValuesFromRequest('fields');

        if (!Craft::$app->getElements()->saveElement($purchasedTicket)) {
            Craft::$app->getSession()->setError(Craft::t('events', 'Couldn’t save purchased ticket.'));

            // Send the purchasedTicket back to the template
            Craft::$app->getUrlManager()->setRouteParams([
                'purchasedTicket' => $purchasedTicket,
            ]);

            return null;
        }

        if (!Events::$plugin->getPurchasedTickets()->checkInPurchasedTicket($purchasedTicket)) {
            Craft::$app->getSession()->setError(Craft::t('events', 'Couldn’t save check in ticket.'));

            // Send the purchasedTicket back to the template
            Craft::$app->getUrlManager()->setRouteParams([
                'purchasedTicket' => $purchasedTicket,
            ]);

            return null;
        }

        Craft::$app->getSession()->setNotice(Craft::t('events', 'Ticket checked in.'));

        return $this->redirectToPostedUrl($purchasedTicket);
    }

    public function actionUncheckin(): Response
    {
        $this->requirePostRequest();

        $purchasedTicketId = Craft::$app->getRequest()->getRequiredParam('id');
        $purchasedTicket = PurchasedTicket::findOne($purchasedTicketId);

        if (!$purchasedTicket) {
            throw new Exception(Craft::t('events', 'No purchased ticket exists with the ID “{id}”.', ['id' => $purchasedTicketId]));
        }

        if (!Events::$plugin->getPurchasedTickets()->unCheckInPurchasedTicket($purchasedTicket)) {
            throw new Exception(Craft::t('events', 'Unable to check out ticket.', ['id' => $purchasedTicketId]));
        }

        Craft::$app->getSession()->setNotice(Craft::t('events', 'Ticket un-checked in.'));

        return $this->redirectToPostedUrl($purchasedTicket);
    }
}
