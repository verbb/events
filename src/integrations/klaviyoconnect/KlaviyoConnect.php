<?php
namespace verbb\events\integrations\klaviyoconnect;

use verbb\events\helpers\TicketLineItems;

use yii\base\Component;

use fostercommerce\klaviyoconnect\events\AddLineItemCustomPropertiesEvent;

class KlaviyoConnect extends Component
{
    // Public Methods
    // =========================================================================

    public function addLineItemCustomProperties(AddLineItemCustomPropertiesEvent $event): void
    {
        $eventName = $event->event;
        $order = $event->order;
        $lineItem = $event->lineItem;

        if ($ticket = TicketLineItems::getTicket($lineItem)) {
            $eventElement = $ticket->event ?? [];

            if ($eventElement) {
                // Layer the event's details over the properties Klaviyo Connect built, rather than replacing them
                $event->properties = array_merge($event->properties, [
                    'ProductName' => $eventElement->title,
                    'Slug' => $ticket->event->slug,
                    'ProductURL' => $eventElement->getUrl(),
                    'ItemPrice' => $lineItem->price,
                    'RowTotal' => $lineItem->subtotal,
                    'Quantity' => $lineItem->qty,
                    'SKU' => $ticket->sku,
                ]);
            }
        }
    }
}
