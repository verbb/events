<?php
namespace verbb\events\controllers;

use verbb\events\Events;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Ticket;

use Craft;
use craft\web\Controller;

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\commerce\models\LineItem;

use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

use Throwable;

class PurchasedTicketsController extends Controller
{
    // Public Methods
    // =========================================================================

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requireCpRequest();

        return true;
    }

    public function actionIndex(): Response
    {
        $this->requirePermission('events-viewPurchasedTickets');

        return $this->renderTemplate('events/purchased-tickets');
    }

    public function actionEdit(?int $purchasedTicketId = null, ?PurchasedTicket $purchasedTicket = null): Response
    {
        $this->requirePermission('events-editPurchasedTickets');

        $variables = [
            'purchasedTicketId' => $purchasedTicketId,
            'purchasedTicket' => $purchasedTicket,
            'brandNewPurchasedTicket' => false,
        ];

        if (empty($variables['purchasedTicket'])) {
            if (!empty($variables['purchasedTicketId'])) {
                $variables['purchasedTicket'] = Events::$plugin->getPurchasedTickets()->getPurchasedTicketById($purchasedTicketId);

                if (!$variables['purchasedTicket']) {
                    throw new NotFoundHttpException('No purchased ticket found.');
                }
            } else {
                $variables['purchasedTicket'] = new PurchasedTicket();
                $variables['brandNewPurchasedTicket'] = true;
            }
        }

        $this->_requireCanSave($variables['purchasedTicket']);

        if (!empty($variables['purchasedTicketId'])) {
            $variables['title'] = $variables['purchasedTicket']->title;
        } else {
            $variables['title'] = Craft::t('events', 'Create a Purchased Ticket');
        }

        $variables['fieldLayout'] = $variables['purchasedTicket']->getFieldLayout();

        return $this->renderTemplate('events/purchased-tickets/_edit', $variables);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission('events-editPurchasedTickets');

        $purchasedTicketId = $this->_positiveIntegerBodyParam('id');

        if ($purchasedTicketId) {
            $purchasedTicket = $this->_purchasedTicket($purchasedTicketId);
        } else {
            $purchasedTicket = new PurchasedTicket();
        }

        $this->_requireCanSave($purchasedTicket);

        $purchasedTicket->id = $purchasedTicketId;
        $purchasedTicket->enabled = $this->request->getParam('enabled', $purchasedTicket->enabled);
        $purchasedTicket->checkedIn = $this->request->getParam('checkedIn', $purchasedTicket->checkedIn);
        $purchasedTicket->checkedInDate = $this->request->getParam('checkedInDate', $purchasedTicket->checkedInDate);

        if (($ticketId = $this->_positiveIntegerBodyParam('ticketId')) !== null) {
            $ticket = Ticket::find()
                ->id($ticketId)
                ->status(null)
                ->one();

            if (!$ticket) {
                throw new BadRequestHttpException('Invalid ticket ID.');
            }

            $purchasedTicket->ticketId = $ticketId;
            $purchasedTicket->setTicket($ticket);
        }

        if (($orderId = $this->_positiveIntegerBodyParam('orderId')) !== null) {
            $order = Commerce::getInstance()->getOrders()->getOrderById($orderId);

            if (!$order) {
                throw new BadRequestHttpException('Invalid order ID.');
            }

            $purchasedTicket->orderId = $orderId;
            $purchasedTicket->setOrder($order);
        }

        // Refunds and downloads go by the line item, so keep it right for the ticket and order
        if ($order = $purchasedTicket->getOrder()) {
            $lineItem = $this->_lineItem($purchasedTicket, $order);
            $purchasedTicket->lineItemId = $lineItem?->id;
            $purchasedTicket->setLineItem($lineItem);
        }

        // Update the relations, just in case
        if ($ticket = $purchasedTicket->getTicket()) {
            // Do this before the event changes. If its ticket type was permanently deleted, the old event has its field layout.
            if ($purchasedTicket->id && $purchasedTicket->ticketTypeId !== $ticket->typeId) {
                $this->_moveToTicketType($purchasedTicket, $ticket);
            } else {
                $purchasedTicket->ticketTypeId = $ticket->typeId;
                $purchasedTicket->setFieldValuesFromRequest('fields');
            }

            $purchasedTicket->eventId = $ticket->eventId;
            $purchasedTicket->setEvent($ticket->getEvent());
            $purchasedTicket->sessionId = $ticket->sessionId;
            $purchasedTicket->setSession($ticket->getSession());
        } else {
            $purchasedTicket->setFieldValuesFromRequest('fields');
        }

        // Save it in a transaction, so a seat checked when enabling the purchased ticket stays locked until it's saved
        $transaction = Craft::$app->getDb()->beginTransaction();

        try {
            $saved = Craft::$app->getElements()->saveElement($purchasedTicket);

            if ($saved) {
                $transaction->commit();
            } else {
                $transaction->rollBack();
            }
        } catch (Throwable $e) {
            $transaction->rollBack();

            throw $e;
        }

        if (!$saved) {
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
        $this->requirePermission('events-deletePurchasedTickets');

        $purchasedTicketId = $this->_requiredPositiveIntegerBodyParam('id');
        $purchasedTicket = $this->_purchasedTicket($purchasedTicketId);
        $this->_requireCanDelete($purchasedTicket);

        if (!Craft::$app->getElements()->deleteElement($purchasedTicket)) {
            if (Craft::$app->getRequest()->getAcceptsJson()) {
                return $this->asJson(['success' => false]);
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

    public function actionCheckIn(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission('events-editPurchasedTickets');

        $purchasedTicketId = $this->_requiredPositiveIntegerBodyParam('id');
        $purchasedTicket = $this->_purchasedTicket($purchasedTicketId);
        $this->_requireCanSave($purchasedTicket);

        if (!$purchasedTicket->getIsActive()) {
            Craft::$app->getSession()->setError(Craft::t('events', 'Cancelled tickets cannot be checked in.'));

            return $this->redirectToPostedUrl($purchasedTicket);
        }

        // Checking in saves any custom fields too. Saving them separately here could undo a cancellation made since the
        // ticket was loaded.
        $purchasedTicket->setFieldValuesFromRequest('fields');

        if (!$purchasedTicket->validate()) {
            Craft::$app->getSession()->setError(Craft::t('events', 'Couldn’t save purchased ticket.'));

            // Send the purchasedTicket back to the template
            Craft::$app->getUrlManager()->setRouteParams([
                'purchasedTicket' => $purchasedTicket,
            ]);

            return null;
        }

        if (!Events::$plugin->getPurchasedTickets()->checkInPurchasedTicket($purchasedTicket)) {
            Craft::$app->getSession()->setError(Craft::t('events', 'Couldn’t check in purchased ticket.'));

            Craft::$app->getUrlManager()->setRouteParams([
                'purchasedTicket' => $purchasedTicket,
            ]);

            return null;
        }

        Craft::$app->getSession()->setNotice(Craft::t('events', 'Ticket checked in.'));

        return $this->redirectToPostedUrl($purchasedTicket);
    }

    public function actionCheckOut(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission('events-editPurchasedTickets');

        $purchasedTicketId = $this->_requiredPositiveIntegerBodyParam('id');
        $purchasedTicket = $this->_purchasedTicket($purchasedTicketId);
        $this->_requireCanSave($purchasedTicket);

        if (!Events::$plugin->getPurchasedTickets()->checkOutPurchasedTicket($purchasedTicket)) {
            Craft::$app->getSession()->setError(Craft::t('events', 'Couldn’t check out purchased ticket.'));

            return $this->redirectToPostedUrl($purchasedTicket);
        }

        Craft::$app->getSession()->setNotice(Craft::t('events', 'Ticket checked out.'));

        return $this->redirectToPostedUrl($purchasedTicket);
    }

    public function actionCancel(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission('events-editPurchasedTickets');

        $purchasedTicketId = $this->_requiredPositiveIntegerBodyParam('id');
        $purchasedTicket = $this->_purchasedTicket($purchasedTicketId);
        $this->_requireCanSave($purchasedTicket);

        $reason = $this->request->getBodyParam('reason');

        if (!Events::$plugin->getPurchasedTickets()->cancelPurchasedTicket($purchasedTicket, $reason)) {
            Craft::$app->getSession()->setError(Craft::t('events', 'Couldn’t cancel purchased ticket.'));

            return $this->redirectToPostedUrl($purchasedTicket);
        }

        Craft::$app->getSession()->setNotice(Craft::t('events', 'Purchased ticket cancelled.'));

        return $this->redirectToPostedUrl($purchasedTicket);
    }

    public function actionRestore(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission('events-editPurchasedTickets');

        $purchasedTicketId = $this->_requiredPositiveIntegerBodyParam('id');
        $purchasedTicket = $this->_purchasedTicket($purchasedTicketId);
        $this->_requireCanSave($purchasedTicket);

        if (!Events::$plugin->getPurchasedTickets()->restorePurchasedTicket($purchasedTicket)) {
            Craft::$app->getSession()->setError(Craft::t('events', 'Couldn’t restore purchased ticket.'));

            return $this->redirectToPostedUrl($purchasedTicket);
        }

        Craft::$app->getSession()->setNotice(Craft::t('events', 'Purchased ticket restored.'));

        return $this->redirectToPostedUrl($purchasedTicket);
    }


    // Private Methods
    // =========================================================================

    private function _purchasedTicket(int $id): PurchasedTicket
    {
        $purchasedTicket = PurchasedTicket::find()
            ->id($id)
            ->status(null)
            ->one();

        if (!$purchasedTicket) {
            throw new NotFoundHttpException('No purchased ticket found.');
        }

        return $purchasedTicket;
    }

    /**
     * Moves a purchased ticket to another ticket's type, along with the posted field values. The ticket type can belong to
     * another event type, which has its own field layout. Values are stored by their place in the layout, so the ones for
     * fields that both layouts have need to be set again for the new one.
     */
    private function _moveToTicketType(PurchasedTicket $purchasedTicket, Ticket $ticket): void
    {
        // The posted values are for the old layout's fields, so set them before it changes
        $purchasedTicket->setFieldValuesFromRequest('fields');
        $values = $purchasedTicket->getSerializedFieldValues();
        $oldFields = [];

        foreach ($purchasedTicket->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            $oldFields[$field->handle] = $field;
        }

        // Replace the loaded ticket type too, as it takes priority over the ID
        $purchasedTicket->ticketTypeId = $ticket->typeId;
        $purchasedTicket->setTicketType($ticket->getType());

        foreach ($purchasedTicket->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            $oldField = $oldFields[$field->handle] ?? null;

            if (!$oldField) {
                // The form has the new layout's fields when it's posted again after a move that couldn't be saved
                if (($value = $this->request->getBodyParam("fields.$field->handle")) !== null) {
                    $purchasedTicket->setFieldValueFromRequest($field->handle, $value);
                }
            } elseif ($oldField::class !== $field::class) {
                $purchasedTicket->setFieldValue($field->handle, null);
            } elseif ($oldField->layoutElement->uid !== $field->layoutElement->uid && $field::dbType() !== null) {
                // Fields without a column of their own, such as Matrix, keep their values elsewhere
                $purchasedTicket->setFieldValue($field->handle, $values[$field->handle] ?? null);
            }
        }
    }

    private function _requireCanSave(PurchasedTicket $purchasedTicket): void
    {
        if (!Craft::$app->getElements()->canSave($purchasedTicket)) {
            throw new ForbiddenHttpException('User not authorized to edit this purchased ticket.');
        }
    }

    /**
     * Returns the line item a purchased ticket belongs to on its order. That's one for its ticket, if the order has one with
     * fewer purchased tickets than its quantity. Otherwise the order wasn't edited to match, so the ticket stays on the
     * line item it was bought with. A ticket whose line item isn't on the order uses the first one for its ticket.
     */
    private function _lineItem(PurchasedTicket $purchasedTicket, Order $order): ?LineItem
    {
        $current = null;
        $matching = [];

        foreach ($order->getLineItems() as $lineItem) {
            if ($lineItem->id === $purchasedTicket->lineItemId) {
                $current = $lineItem;
            }

            if ($purchasedTicket->ticketId && $lineItem->purchasableId === $purchasedTicket->ticketId) {
                $matching[] = $lineItem;
            }
        }

        if ($current && in_array($current, $matching, true)) {
            return $current;
        }

        foreach ($matching as $lineItem) {
            $count = PurchasedTicket::find()
                ->orderId($order->id)
                ->lineItemId($lineItem->id)
                ->status(null)
                ->count();

            if ($count < $lineItem->qty) {
                return $lineItem;
            }
        }

        return $current ?? $matching[0] ?? null;
    }

    private function _requireCanDelete(PurchasedTicket $purchasedTicket): void
    {
        if (!Craft::$app->getElements()->canDelete($purchasedTicket)) {
            throw new ForbiddenHttpException('User not authorized to delete this purchased ticket.');
        }
    }

    private function _requiredPositiveIntegerBodyParam(string $name): int
    {
        $value = $this->_positiveIntegerBodyParam($name);

        if ($value === null) {
            throw new BadRequestHttpException("Missing required parameter: $name");
        }

        return $value;
    }

    private function _positiveIntegerBodyParam(string $name): ?int
    {
        $value = $this->request->getBodyParam($name);

        if ($value === null || $value === '' || $value === []) {
            return null;
        }

        if (is_array($value)) {
            if (count($value) !== 1) {
                throw new BadRequestHttpException("Invalid $name.");
            }

            $value = reset($value);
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
