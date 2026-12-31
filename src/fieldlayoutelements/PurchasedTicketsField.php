<?php
namespace verbb\events\fieldlayoutelements;

use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;
use verbb\events\helpers\DraftIndexes;

use Craft;
use craft\base\ElementInterface;
use craft\enums\ElementIndexViewMode;
use craft\fieldlayoutelements\BaseNativeField;

use yii\base\InvalidArgumentException;

class PurchasedTicketsField extends BaseNativeField
{
    // Properties
    // =========================================================================

    public bool $mandatory = false;
    public string $attribute = 'purchasedTickets';


    // Public Methods
    // =========================================================================

    public function hasCustomWidth(): bool
    {
        return false;
    }


    // Protected Methods
    // =========================================================================

    protected function defaultLabel(?ElementInterface $element = null, bool $static = false): ?string
    {
        return Craft::t('events', 'Purchased Tickets');
    }

    protected function defaultInstructions(?ElementInterface $element = null, bool $static = false): ?string
    {
        return Craft::t('events', 'View all the purchased tickets for this element.');
    }

    protected function inputHtml(?ElementInterface $element = null, bool $static = false): ?string
    {
        if (!($element instanceof Event || $element instanceof Session || $element instanceof TicketType)) {
            throw new InvalidArgumentException(static::class . ' can only be used in event field layouts.');
        }

        if (!Craft::$app->getUser()->checkPermission('events-viewPurchasedTickets')) {
            return null;
        }

        // Purchased tickets only belong to the live element, so a draft of a published element lists the live
        // element's purchases, read-only. An unpublished draft has none yet.
        if ($element->getIsDraft()) {
            if ($element->getIsUnpublishedDraft()) {
                return null;
            }

            $canonical = $element->getCanonical();

            return DraftIndexes::indexHtml(PurchasedTicket::class, $canonical->getPurchasedTicketManager($canonical), $canonical);
        }

        return DraftIndexes::liveIndexHtml($element->getPurchasedTicketManager($element), $element, [
            'allowedViewModes' => [ElementIndexViewMode::Table],
            'inlineEditable' => false,
        ]);
    }
}
