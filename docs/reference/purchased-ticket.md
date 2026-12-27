# Purchased Ticket
Whenever you’re dealing with a purchased ticket in your template, you’re actually working with a `PurchasedTicket` object.

<span id="attributes"></span>

## Properties

::: reference
### `id`

**Type:** `int|null`

The ID of the purchased ticket in the system.
:::

::: reference
### `event`

**Type:** `verbb\events\elements\Event|null`

The [Event](docs:reference/event) the purchased ticket is generated for.
:::

::: reference
### `eventId`

**Type:** `int|null`

The ID of the event the purchased ticket is generated for.
:::

::: reference
### `eventTypeId`

**Type:** `int|null`

The ID of the event type of the event the purchased ticket is generated for. It’s kept after the event is permanently deleted, but `event` and `eventType` are then `null`, and the [`eventTypeId`](docs:getting-elements/purchased-ticket-queries#eventtypeid) query param no longer finds the purchased ticket.
:::

::: reference
### `session`

**Type:** `verbb\events\elements\Session|null`

The [Session](docs:reference/session) the purchased ticket is generated for.
:::

::: reference
### `sessionId`

**Type:** `int|null`

The ID of the session the purchased ticket is generated for.
:::

::: reference
### `ticket`

**Type:** `verbb\events\elements\Ticket|null`

The [Ticket](docs:reference/ticket) the purchased ticket is generated for.
:::

::: reference
### `ticketId`

**Type:** `int|null`

The ID of the ticket the purchased ticket is generated for.
:::

::: reference
### `order`

**Type:** `craft\commerce\elements\Order|null`

The Commerce order where the ticket was originally purchased from.
:::

::: reference
### `orderId`

**Type:** `int|null`

The ID of the order where the ticket was originally purchased from.
:::

::: reference
### `lineItem`

**Type:** `craft\commerce\models\LineItem|null`

The order’s Commerce line item for this ticket. This is the line item it was bought with, until the purchased ticket is moved to another order or changed to another ticket. It’s `null` if that line item was removed from the order.
:::

::: reference
### `lineItemId`

**Type:** `int|null`

The ID of the order’s line item for this ticket.
:::

::: reference
### `seats`

**Type:** `int|null`

The number of seats the purchased ticket takes, from its ticket type’s **Seats Per Ticket** when it was sold. Changing the ticket type later doesn’t change it.
:::

::: reference
### `firstName`

**Type:** `string|null`

The ticket holder’s first name, from the customer’s account or else the order’s billing or shipping address.
:::

::: reference
### `lastName`

**Type:** `string|null`

The ticket holder’s last name, from the customer’s account or else the order’s billing or shipping address.
:::

::: reference
### `email`

**Type:** `string|null`

The ticket holder’s email, from the customer’s account or else the order.
:::

<span id="eventtype"></span>

::: reference
### `ticketType`

**Type:** `verbb\events\elements\TicketType|null`

The ticket’s type the purchased ticket is generated for.
:::

<span id="eventname"></span>

<span id="ticketname"></span>

::: reference
### `qrCode`

**Type:** `string`

A QR code with a URL to the controller, including the ticket SKU, to easily check in a ticket for the event.
:::

::: reference
### `checkedIn`

**Type:** `bool|null`

Whether the ticket holder has checked in for the event.
:::

::: reference
### `checkedInDate`

**Type:** `DateTime|null`

The date this ticket was checked in.
:::

::: reference
### `reservationStatus`

**Type:** `string`

The reservation status: `active` or `cancelled`.
:::

::: reference
### `cancelledAt`

**Type:** `DateTime|null`

The date and time the reservation was cancelled. This is `null` for an active reservation.
:::

::: reference
### `cancelledReason`

**Type:** `string|null`

The reason given when the reservation was cancelled. This is `null` for an active reservation, or when no reason was given.
:::

::: reference
### `isActive`

**Type:** `bool`

Whether the purchased ticket is an active reservation.
:::

::: reference
### `isCancelled`

**Type:** `bool`

Whether the purchased ticket has been cancelled.
:::


## GraphQL Permissions

Purchased ticket GraphQL queries require both **View events** and **View purchased tickets** for the relevant event type, along with access to the required sites.

Enable **View purchased ticket check-in identifiers and titles** for each event type when a trusted GraphQL integration needs the purchased ticket’s `uid` or `title`. Without that additional permission, both fields return `null`, and queries that filter or order by UID exclude purchased tickets of that event type. Other purchased ticket fields remain available under the existing read permissions.

Existing integrations that use these fields or UID criteria must opt in after upgrading. Numeric `id` values remain available for ordinary record references. Existing ticket links, QR codes, check-in settings and PHP/Twig access are unchanged.

The `event`, `session`, `ticketType` and `ticket` GraphQL fields return `null` when the related content is outside the schema’s site, event-type or publication permissions. Purchase records and counts remain available when an event expires, so a purchase-history screen should handle a missing relation. Integrations that need inactive content require Craft’s inactive-element permission; drafts and revisions require their respective permissions. PHP and Twig relation getters remain available for trusted receipt, control-panel and background operations.


## Cancelling Tickets and Releasing Capacity

Purchased tickets represent seat reservations. To return seats to available capacity, cancel the reservation rather than deleting the record.

### Manual Cancellation

Use **Cancel tickets** from **Events → Purchased Tickets** in the control panel. This marks the reservation as cancelled, releases capacity, blocks check-in, and keeps the record for reporting.

Use **Restore tickets** to make a cancelled reservation active again.

### Order Cancellations and Refunds

Commerce order refunds do not remove purchased tickets by themselves. Events listens for:

- **Order status changes** to configured release-capacity statuses
- **Commerce refunds**, when enabled in Settings → Events → Tickets

See [Capacity](docs:feature-tour/capacity) for more detail on how capacity is calculated.

### Deleting Purchased Tickets

Deletion is for mistaken records or GDPR cleanup only. Cancel tickets first, then delete permanently if needed.

```bash
./craft events/purchased-tickets/purge-trashed --dry-run=0
```
