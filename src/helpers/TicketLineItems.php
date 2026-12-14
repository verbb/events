<?php
namespace verbb\events\helpers;

use verbb\events\elements\Ticket;

use craft\commerce\enums\LineItemType;
use craft\commerce\models\LineItem;

/**
 * Resolves the ticket behind an order's line item without tripping over Commerce's custom line items.
 *
 * @internal
 */
final class TicketLineItems
{
    // Static Methods
    // =========================================================================

    /**
     * Returns the line item's ticket, or `null` for any other line item. Commerce 5.1 added custom line items, which
     * have no purchasable and throw when one is requested, so only purchasable line items are resolved. On Commerce
     * 5.0 every line item is a purchasable line item.
     */
    public static function getTicket(LineItem $lineItem): ?Ticket
    {
        if (enum_exists(LineItemType::class) && $lineItem->type !== LineItemType::Purchasable) {
            return null;
        }

        $purchasable = $lineItem->getPurchasable();

        return $purchasable instanceof Ticket ? $purchasable : null;
    }
}
