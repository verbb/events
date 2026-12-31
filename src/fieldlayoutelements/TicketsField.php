<?php
namespace verbb\events\fieldlayoutelements;

use verbb\events\elements\Event;
use verbb\events\elements\Ticket;
use verbb\events\helpers\DraftIndexes;

use Craft;
use craft\base\ElementInterface;
use craft\enums\ElementIndexViewMode;
use craft\fieldlayoutelements\BaseNativeField;

use yii\base\InvalidArgumentException;

class TicketsField extends BaseNativeField
{
    // Properties
    // =========================================================================

    public bool $mandatory = false;
    public string $attribute = 'tickets';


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
        return Craft::t('events', 'Tickets');
    }

    protected function defaultInstructions(?ElementInterface $element = null, bool $static = false): ?string
    {
        return Craft::t('events', 'Tickets are auto-generated for an event, based on your sessions and ticket types.');
    }

    protected function inputHtml(?ElementInterface $element = null, bool $static = false): ?string
    {
        if (!$element instanceof Event) {
            throw new InvalidArgumentException(static::class . ' can only be used in event field layouts.');
        }

        // Tickets only exist for the live event, so a draft of a published event lists the live event's tickets,
        // read-only. An unpublished draft has none yet.
        if ($element->getIsDraft()) {
            if ($element->getIsUnpublishedDraft()) {
                return null;
            }

            $canonical = $element->getCanonical();

            return DraftIndexes::indexHtml(Ticket::class, $canonical->getTicketManager(), $canonical);
        }

        return DraftIndexes::liveIndexHtml($element->getTicketManager(), $element, [
            'allowedViewModes' => [ElementIndexViewMode::Table],
            'inlineEditable' => false,
            'defaultSort' => ['sessionOrder', 'asc'],
        ]);
    }
}
