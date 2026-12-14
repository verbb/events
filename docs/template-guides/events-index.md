# Events Index
Create a file named `index.html` file in your `templates/shop/events` folder. This folder may vary depending on your chosen site structure. Ticket prices are shown in the currency of the customer's cart, so the template fetches it first with `craft.commerce.carts.cart`. Enter the content as below:

```twig
{% set cart = craft.commerce.carts.cart %}

{% for event in craft.events.events.with(['tickets']).all() %}
    <h3>{{ event.title }}</h3>

    {% if event.getIsAvailable() %}
        <form method="POST" class="add-to-cart-form">
            {{ actionInput('commerce/cart/update-cart') }}
            {{ csrfInput() }}

            <input type="number" name="qty" value="1">

            <select name="purchasableId">
                {%- for ticket in event.getTickets() -%}
                    <option value="{{ ticket.id }}" {% if not ticket.getIsAvailable() %}disabled{% endif %}>
                        {{ ticket.title }} - {{ ticket.price | commerceCurrency(cart.currency) }}
                    </option>
                {%- endfor -%}
            </select>

            <button type="submit">Add to cart</button>
        </form>
    {% else %}
        <strong>Sold out</strong>
    {% endif %}
{% endfor %}
```

Adding `with(['tickets'])` loads the tickets for every event together. Without it, the page runs extra database queries for each event it lists.

If you wanted to only show the available tickets, and not show sold out ones, you could loop through `event.availableTickets()` instead.

```twig
{% set cart = craft.commerce.carts.cart %}

<select>
    {%- for ticket in event.availableTickets() -%}
        <option value="{{ ticket.id }}">
            {{ ticket.title }} - {{ ticket.price | commerceCurrency(cart.currency) }}
        </option>
    {% endfor %}
</select>
```

### Past Events
The `craft.events.events()` call will by default only return events that are currently on, or upcoming events. This is because the default query returned will be limiting event elements that have an end date greater than, or equal to the current time.

If you'd like to show past events, you can use the following:

```twig
{% for event in craft.events.events.endDate(null).all() %}
    ...
{% endfor %}
```

See [Event Queries](docs:getting-elements/event-queries) for more information.
