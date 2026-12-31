<?php
namespace verbb\events\elements\actions;

use verbb\events\Events;

use Craft;
use craft\base\ElementAction;
use craft\elements\db\ElementQueryInterface;

use yii\web\ForbiddenHttpException;

class CancelPurchasedTickets extends ElementAction
{
    // Public Methods
    // =========================================================================

    public function getTriggerLabel(): string
    {
        return Craft::t('events', 'Cancel tickets');
    }

    public function getConfirmationMessage(): ?string
    {
        return Craft::t('events', 'Are you sure you want to cancel the selected purchased tickets? This will release their event capacity.');
    }

    public function performAction(?ElementQueryInterface $query = null): bool
    {
        if (!$query) {
            return false;
        }

        $user = Craft::$app->getUser()->getIdentity();

        if (!$user?->can('events-editPurchasedTickets')) {
            throw new ForbiddenHttpException('User not authorized to edit purchased tickets.');
        }

        $purchasedTickets = $query->all();

        foreach ($purchasedTickets as $purchasedTicket) {
            if (!Craft::$app->getElements()->canSave($purchasedTicket, $user)) {
                throw new ForbiddenHttpException('User not authorized to edit this purchased ticket.');
            }
        }

        $cancelled = 0;
        $failed = 0;

        foreach ($purchasedTickets as $purchasedTicket) {
            // Ones that are already cancelled are skipped, which isn't a failure
            $wasActive = $purchasedTicket->getIsActive();

            if (Events::$plugin->getPurchasedTickets()->cancelPurchasedTicket($purchasedTicket)) {
                $cancelled++;
            } elseif ($wasActive) {
                $failed++;
            }
        }

        if ($cancelled === 0) {
            $this->setMessage(Craft::t('events', 'No purchased tickets were cancelled.'));

            return false;
        }

        if ($failed) {
            $this->setMessage(Craft::t('events', '{count, plural, =1{# purchased ticket} other{# purchased tickets}} cancelled. {failed, plural, =1{# couldn’t be cancelled and is} other{# couldn’t be cancelled and are}} still active.', [
                'count' => $cancelled,
                'failed' => $failed,
            ]));

            return true;
        }

        $this->setMessage(Craft::t('events', 'Purchased tickets cancelled.'));

        return true;
    }
}
