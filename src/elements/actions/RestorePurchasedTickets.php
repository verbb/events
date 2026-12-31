<?php
namespace verbb\events\elements\actions;

use verbb\events\Events;

use Craft;
use craft\base\ElementAction;
use craft\elements\db\ElementQueryInterface;

use yii\web\ForbiddenHttpException;

class RestorePurchasedTickets extends ElementAction
{
    // Public Methods
    // =========================================================================

    public function getTriggerLabel(): string
    {
        return Craft::t('events', 'Restore tickets');
    }

    public function getConfirmationMessage(): ?string
    {
        return Craft::t('events', 'Are you sure you want to restore the selected purchased tickets? This will reserve their event capacity again.');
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

        $restored = 0;
        $failed = 0;

        foreach ($purchasedTickets as $purchasedTicket) {
            // Ones that are already active are skipped, which isn't a failure
            $wasCancelled = $purchasedTicket->getIsCancelled();

            if (Events::$plugin->getPurchasedTickets()->restorePurchasedTicket($purchasedTicket)) {
                $restored++;
            } elseif ($wasCancelled) {
                $failed++;
            }
        }

        if ($restored === 0) {
            $this->setMessage(Craft::t('events', 'No purchased tickets were restored.'));

            return false;
        }

        if ($failed) {
            $this->setMessage(Craft::t('events', '{count, plural, =1{# purchased ticket} other{# purchased tickets}} restored. {failed, plural, =1{# couldn’t be restored and is} other{# couldn’t be restored and are}} still cancelled.', [
                'count' => $restored,
                'failed' => $failed,
            ]));

            return true;
        }

        $this->setMessage(Craft::t('events', 'Purchased tickets restored.'));

        return true;
    }
}
