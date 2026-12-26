# Ticket Types
**Ticket Types** define what kinds of tickets are available for an event. Think of them as the blueprint for how actual tickets will be created. Each ticket type represents a unique tier or category of tickets, allowing you to offer different pricing, capacities, and availability windows.

For example, you might offer **General Admission**, **VIP**, or **Early Bird** tickets, each with its own price and capacity. Each event can have multiple ticket types, making it easy to create a variety of options for attendees.

## Title
The **Title** of the ticket type represents the name of the ticket as seen by your attendees. This could be anything from a basic “General Admission” ticket to something more specific like “VIP Access” or “Student Discount.”

Make the title descriptive enough so attendees know exactly what they’re purchasing.

## Price
This is where you define the **Price** for each ticket type. The price is what attendees will pay to purchase a ticket. You can set different prices for different ticket types within the same event, making it easy to offer tiered experiences (e.g., standard vs. VIP).

## Capacity
The **Capacity** setting defines how many tickets of this type can be sold. Each ticket type has its own capacity, allowing you to control how many tickets are available for each category.

If the ticket type capacity is blank, the ticket type is treated as unlimited unless a session or event capacity also applies.

Ticket availability always uses the most restrictive configured limit. See [Capacity](docs:feature-tour/capacity) for how ticket type, session, and event limits are combined.

## Availability
The **Available From** and **Available To** settings let you define when tickets can be purchased. These settings allow you to control the window of time during which tickets are available for sale, adding flexibility to your ticketing strategy.

- **Available From:** The date and time when this ticket type becomes available for purchase.
- **Available To**: The date and time after which this ticket type can no longer be purchased.

This is particularly useful for things like early bird tickets, limited-time offers, or tickets that go on sale at a specific time (e.g., concert presales).

These dates apply to every session of the event. While **Stop Sales When Sessions End** is on under Settings → Events → Tickets, each session’s tickets also stop selling once that session has ended, such as past occurrences of a recurring class. See [stopSalesWhenSessionsEnd](docs:get-started/configuration#stopsaleswhensessionsend).

## Deleting Ticket Types
You can delete a ticket type that has purchased tickets. They stay valid, keep their seats, and keep the details captured in the ticket type’s custom fields, such as an attendee’s name. That’s still the case once Craft permanently deletes the ticket type, which is after 30 days by default, as set by [softDeleteDuration](https://craftcms.com/docs/5.x/reference/config/general.html#softdeleteduration).

The purchased tickets no longer show which ticket type they were for.
