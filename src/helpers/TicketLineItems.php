<?php
namespace verbb\events\helpers;

use verbb\events\elements\Ticket;

use craft\commerce\elements\Order;
use craft\commerce\enums\LineItemType;
use craft\commerce\models\LineItem;
use craft\db\Query;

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

    /**
     * Returns the order's line items that are for tickets. A ticket can be gone by the time its order is refunded, such as
     * after its ticket type is purged from the trash, but its purchased tickets keep their line item.
     */
    public static function getLineItems(Order $order): array
    {
        $lineItemIds = array_map('intval', (new Query())
            ->select(['lineItemId'])
            ->from('{{%events_purchased_tickets}}')
            ->where(['orderId' => $order->id])
            ->column());

        return array_values(array_filter(
            $order->getLineItems(),
            fn(LineItem $lineItem) => in_array($lineItem->id, $lineItemIds, true) || self::getTicket($lineItem) !== null,
        ));
    }
}
