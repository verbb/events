# Ticket
Whenever you’re dealing with a ticket in your template, you’re actually working with a `Ticket` object.

<span id="attributes"></span>

## Properties

::: reference
### `id`

**Type:** `int|null`

The ID of the ticket.
:::

::: reference
### `title`

**Type:** `string|null`

The ticket title.
:::

::: reference
### `event`

**Type:** `Event|null`

The ticket’s associated [Event](docs:reference/event).
:::

::: reference
### `eventId`

**Type:** `int|null`

The ID of the event this ticket belongs to.
:::

::: reference
### `type`

**Type:** `TicketType|null`

The ticket’s associated ticket type.
:::

::: reference
### `typeId`

**Type:** `int|null`

The ID of the ticket’s type.
:::

::: reference
### `sku`

**Type:** `string|null`

The SKU (Stock Keeping Unit) of the ticket.
:::

<span id="quantity"></span>

::: reference
### `price`

**Type:** `float`

The listing price of the ticket.
:::

<span id="availablefrom"></span>

<span id="availableto"></span>


## Methods

::: reference
### `getCpEditUrl()`

**Returns:** `string|null`

Returns the URL to edit this ticket in the control panel. Tickets are edited through their event, so this is the event's edit URL.
:::

<span id="getpurchasedticketslineitem"></span>

::: reference
### `getIsAvailable()`

**Returns:** `bool`

Returns whether this ticket is available for purchase. This is `false` when its event isn’t live, the ticket is disabled, the current time is outside its ticket type’s **Available From** and **Available To** dates, or it has sold out.
:::

## Read Session and Type Details

Use `ticket.stock` for the number of whole tickets available to purchase and `ticket.remainingSeats` for the number of seats remaining. They differ when a ticket admits more than one person. Capacity and purchased-seat counts continue to use seats.

A Ticket combines a session and a ticket type. Read the date from its session and the sale window from its type. For example, in a template where `ticket` is a Ticket returned by a [ticket query](docs:getting-elements/ticket-queries):

```twig
{% if ticket.session %}
    <p>{{ ticket.session.startDate | date('medium') }}</p>
{% endif %}

{% if ticket.type and ticket.type.availableFrom %}
    <p>Available from {{ ticket.type.availableFrom | date('medium') }}</p>
{% endif %}
```

Use the cart or order line item for the quantity being purchased. A generated Ticket is the purchasable definition, not a customer's line-item quantity.
