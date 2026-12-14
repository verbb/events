# Cart & Order
When you're on your cart page, or on an order summary screen, you'll likely want to tailor the output of purchasing an event differently to other purchasables in your order.

Put the following inside your loop over the cart or order's line items (`item` is the current line item) to check whether it's a ticket and show details for it.

```twig
{% if craft.events.isTicket(item) %}
    {# A line item has no ID until it's saved, so only look up its purchased tickets once it has one #}
    {% set purchasedTickets = item.id ? craft.events.purchasedTickets().lineItemId(item.id).all() : [] %}

    {% for purchasedTicket in purchasedTickets %}
        Ticket UID: {{ purchasedTicket.uid }}<br />
    {% endfor %}
{% endif %}
```

:::tip
Because multiple tickets can be purchased for one line item, It's important to loop through potentially multiple unique ticket UID's as above.
:::

The snippet finds a line item's purchased tickets with a [purchased ticket query](docs:getting-elements/purchased-ticket-queries) narrowed to the line item. Purchased tickets are created when the order is completed, so on a cart page `craft.events.isTicket(item)` works but the loop lists nothing. Check `item.id` before querying, as the snippet does. A line item that hasn't been saved yet, such as a new one shown again after a failed add-to-cart, has no ID, and a query without one would return every purchased ticket on the site.

If you're looking for something a little prettier than simply showing the ticket UID in your order confirmation page or email, you may want to look at generating a [PDF Template](docs:template-guides/pdf-template).