<?php
namespace verbb\events\services;

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\models\EventType;

use verbb\base\services\Templates as BaseTemplates;

class Templates extends BaseTemplates
{
    // Properties
    // =========================================================================

    public string $pluginClass = Events::class;
    public string|false|null $sandboxedAutoescape = false;


    // Public Methods
    // =========================================================================

    public function getSandboxedVariables(): array
    {
        return $this->getSiteTemplateVariables();
    }

    public function getDefaultSandboxedAllowedProperties(): array
    {
        return [
            Event::class => ['allDay', 'capacity', 'startDate', 'endDate', 'postDate', 'expiryDate', 'type', 'typeId'],
            EventType::class => ['id', 'uid', 'name', 'handle'],
            Session::class => ['dateSummary', 'allDay', 'capacity', 'startDate', 'endDate', 'event', 'eventId'],
            Ticket::class => ['sku', 'event', 'eventId', 'session', 'sessionId', 'type', 'typeId'],
            // The purchased ticket's own documented properties. `order` and `lineItem` are left out on purpose, as they
            // lead to the buyer's details. `PurchasedTicket::getDynamicTitle()` passes the order's reference on its own.
            PurchasedTicket::class => ['event', 'eventId', 'session', 'sessionId', 'ticket', 'ticketId', 'ticketType', 'orderId', 'lineItemId', 'checkedIn', 'checkedInDate', 'reservationStatus', 'cancelledAt', 'cancelledReason', 'isActive', 'isCancelled'],
        ] + parent::getDefaultSandboxedAllowedProperties();
    }
}
