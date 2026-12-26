<?php
namespace verbb\events\helpers;

use verbb\events\elements\PurchasedTicket;

use craft\elements\Address;

use craft\commerce\elements\Order;

/**
 * Loads the orders of a list of purchased tickets together, along with their customers and addresses.
 *
 * Orders are heavy and most lists don't show them, so nothing is loaded until an order, name or email is first needed.
 * Only the purchased tickets in the list refer to this, so the orders are released along with them.
 *
 * @internal
 */
class PurchasedTicketOrders
{
    // Static Methods
    // =========================================================================

    /**
     * Shares the orders between a query's results. A purchased ticket loaded on its own looks up its order itself.
     */
    public static function share(array $elements): void
    {
        $purchasedTickets = array_filter($elements, fn($element) => $element instanceof PurchasedTicket && $element->orderId);

        if (count($purchasedTickets) < 2) {
            return;
        }

        $orders = new self(array_column($purchasedTickets, 'orderId', 'id'));

        foreach ($purchasedTickets as $purchasedTicket) {
            $purchasedTicket->shareOrders($orders);
        }
    }


    // Constants
    // =========================================================================

    // How many orders to load at once, as only a few might be needed from a long list
    private const BATCH_SIZE = 100;


    // Properties
    // =========================================================================

    private array $_orders = [];


    // Public Methods
    // =========================================================================

    public function __construct(
        private array $_orderIds,
    ) {
    }

    /**
     * Returns a purchased ticket's order, or `null` when it's in the trash or gone. Returns `false` when the purchased
     * ticket has been given another order since it was loaded, and should look it up itself.
     */
    public function get(PurchasedTicket $purchasedTicket): Order|false|null
    {
        $orderId = $purchasedTicket->orderId;

        if (!$orderId || ($this->_orderIds[$purchasedTicket->id ?? 0] ?? null) !== $orderId) {
            return false;
        }

        if (!array_key_exists($orderId, $this->_orders)) {
            $orderIds = array_values(array_unique($this->_orderIds));
            $position = array_search($orderId, $orderIds, true);

            $this->_load(array_slice($orderIds, $position - $position % self::BATCH_SIZE, self::BATCH_SIZE));
        }

        return $this->_orders[$orderId];
    }


    // Private Methods
    // =========================================================================

    /**
     * A customer or address that isn't found here is left for the order to look up itself.
     */
    private function _load(array $orderIds): void
    {
        $orders = Order::find()
            ->id($orderIds)
            ->status(null)
            ->withCustomer()
            ->indexBy('id')
            ->all();

        $addressIds = array_filter(array_merge(array_column($orders, 'billingAddressId'), array_column($orders, 'shippingAddressId')));
        $query = Address::find()->id($addressIds)->indexBy('id')->asArray();
        $addresses = $addressIds ? $query->all() : [];

        foreach ($orders as $order) {
            $billingAddress = $addresses[$order->billingAddressId ?? 0] ?? null;
            $shippingAddress = $addresses[$order->shippingAddressId ?? 0] ?? null;

            // Commerce's `withAddresses()` fails for the whole page if an order points to another order's address.
            if ($billingAddress && (int)$billingAddress['primaryOwnerId'] === $order->id) {
                $order->setBillingAddress($query->createElement(['owner' => $order] + $billingAddress));
            }

            if ($shippingAddress && (int)$shippingAddress['primaryOwnerId'] === $order->id) {
                $order->setShippingAddress($query->createElement(['owner' => $order] + $shippingAddress));
            }
        }

        foreach ($orderIds as $orderId) {
            $this->_orders[$orderId] = $orders[$orderId] ?? null;
        }
    }
}
