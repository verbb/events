# Upgrading from v2
While the [changelog](https://github.com/verbb/events/blob/craft-5/CHANGELOG.md) is the most comprehensive list of changes, this guide provides high-level overview and organizes changes by category.

## Breaking Changes

Review the [check-in URL](#check-in-url) and the model changes below before updating custom templates. The new session and ticket-type structure also changes how tickets are created; the Architecture section explains the migrated data.

### Zero Event Capacity

If your existing site used an event capacity of `0` to mean no event-wide limit, review those events before accepting bookings. An explicit zero prevents sales; a blank capacity leaves the session and ticket-type limits in control. See [Capacity](docs:feature-tour/capacity) for the calculation.

Change only events that were intended to be unlimited. Do not run a blanket update over every zero-capacity event: some may deliberately be closed for sales. Back up the database, clear the capacity on the affected events, and check availability for a representative session and ticket type before reopening sales.

### Ticket SKUs

The SKUs you set on tickets in Events 2 aren't carried over. Events 3 generates each ticket's SKU from the event type's **Ticket SKU Format** setting, and event types migrated from Events 2 don't have one, so every migrated ticket gets a new, random 10-character SKU. Tickets generated later get one too, until you set a format.

Orders placed before the upgrade keep the Events 2 SKU on their line items, including in each line item's snapshot, so past orders still show the SKU that was sold. Orders placed after the upgrade use the new SKUs, so a report that groups sales by SKU lists a ticket's Events 2 and Events 3 sales separately.

If a stock, accounting or fulfilment system, a template or a custom module looks tickets up by SKU, set a **Ticket SKU Format** on each event type that includes something different for each session, so every ticket gets its own SKU, then re-save the existing tickets with the [`resave/events-tickets`](docs:developers/console-commands#resave-events-tickets) console command to apply it. Update anything that stored the Events 2 SKUs to match. See [Title and SKU](docs:feature-tour/tickets#title-and-sku) for how ticket SKUs are generated.

### Ticket Type Capacity on Sites Upgraded with Events 3.4.0 or Earlier

If your site upgraded from Events 2 with Events 3.4.0 or earlier, check the ticket type capacities on events that were live at the time and had tickets sold in Events 2. That upgrade set each ticket type's capacity to the quantity its ticket had left in Events 2, then counted the tickets already sold against it as well, so those sales were taken off twice. For example, a ticket with a quantity of 10 and 3 sold had 7 left in Events 2, but its ticket type got a capacity of 7 with 3 purchased, leaving only 4 on sale.

Upgrades from later releases set the capacity correctly. Updating doesn't change the capacity of events that were live when you upgraded, because Events can't tell whether you've already corrected one by hand. Ticket types with a blank capacity, tickets with no sales in Events 2, and events that weren't live on the primary site at the upgrade (such as expired, disabled or pending events) aren't affected.

For each affected event, compare each ticket type's **Capacity** with the total number of tickets you meant to sell for it. If you haven't already corrected it, it's short by the tickets sold for that ticket type in Events 2, which you can count from its purchased tickets created before the upgrade. Raise the capacity by that number, then check the **Available** column in the event's **Tickets** panel.

## Architecture
The biggest change to Events 3 is the major change in content architecture for the plugin and managing events. It's best to familiarise yourself with the change in behaviour, particularly if you customise or extend the Events plugin.

Events 3 will migrate everything for you seamlessly, with only minimal breaking changes.

### Events
Events no longer define the start and end dates for an event. Events still exist as elements, but act as a container around your Sessions and Ticket Types.

This is despite `startDate` and `endDate` still existing on an Event as properties and available as [query params](docs:getting-elements/event-queries), but these now reflect the start and end dates of your collection of Sessions. For any Events created on Events 2, there will be no change in behaviour as Events 2 events will only have a single Session, migrated from the previous architecture.

### Sessions
Sessions are where you define your dates for an event. Events can have multiple sessions. While sessions can be set to be recurring, coming from Events 2, you'll have a single session based off your old event dates.

### Ticket Types
Ticket Types have been repurposed from Events 2, which used them for a different use-case altogether. Instead of creating Tickets in your event which were related to a Ticket Type, in Events 3, you use Ticket Types to define what types of tickets you want.

For example, you might have defined two Tickets in Events 2 for an event:
- Adult, 100 capacity, $55 each
- Child, 100 capacity, $25 each

These were defined as purchasables, but with the introduction of recurring sessions, you no longer have the ability to create tickets manually. Instead, you define this content exactly as above, but as Ticket Types. As such, you can think of Ticket Types as rules and settings that are used to generate tickets.

This is because unlike in Events 2, Tickets are now automatically generated based on the event sessions and ticket types.

### Tickets
Tickets are automatically generated based on the event sessions and ticket types. For every session and ticket type combination, a purchasable ticket is created for your users to add to their cart an purchase.

This is in contrast to Events 2, where you defined the ticket purchasables in the event.

You'll need to regenerate any tickets when you add or remove sessions or ticket types in an event. This can be done from the control panel. Modifying session or ticket types won't require ticket regeneration, being dynamic in nature.

## Templates
With the introduction of sessions and ticket types, you may want to alter your templates. However, things should be backward compatible other than some minor changes with model properties (as detailed below).

## Check In URL
The URL for checking in a purchased ticket has changed. We no longer use the SKU for the purchased ticket, instead we use the UID.

```
// Events 2
https://my-site.test/actions/events/ticket/checkin?sku=3dmMKPGUJu

// Events 3
https://my-site.test/actions/events/tickets/check-in?uid=0907288f-143f-4716-a89f-a35e125fb561
```

In addition, hitting this URL will not automatically check in a user anymore. This prevents accidential checking in when scanning the QR code for example. This will now load your check in template (Events plugin default, or your own), with an action (and warning) for the user to check in.

## Changed Properties
The following properties have been changed.

Old | What to do instead
--- | ---
| `verbb\events\elements\Ticket::name` | `verbb\events\elements\Ticket::title`
| `verbb\events\elements\Ticket::purchasableId` | `verbb\events\elements\Ticket::id`
| `verbb\events\elements\Ticket::quantity` | `verbb\events\elements\Ticket::capacity`
