# Upgrading from v2
While the [changelog](https://github.com/verbb/events/blob/craft-5/CHANGELOG.md) is the most comprehensive list of changes, this guide provides high-level overview and organizes changes by category.

## Breaking Changes

Review the [check-in URL](#check-in-url) and the model changes below before updating custom templates. The new session and ticket-type structure also changes how tickets are created; the Architecture section explains the migrated data.

### Permissions

Events 3 has new user permissions, and the upgrade doesn't carry most of the old ones over. Until you grant the new ones, staff who aren't admins can open **Events** but won't see any events, and **Purchased Tickets** is missing from the menu. Admins aren't affected.

Go to **Settings → Users → User Groups** and grant each group the permissions it needs. If you gave Events permissions to individual users, change those on each user's **Permissions** tab.

| Events 2 | Events 3 |
| --- | --- |
| Manage events, and Manage “{type}” events | View “{type}” events, with separate permissions to create, edit and delete events |
| Manage purchased tickets | View purchased tickets, with separate permissions to edit and delete them |
| Check-in tickets | Check in purchased tickets, which is carried over for you |
| Manage event types | None, as only admins can manage event types |
| Manage ticket types | View ticket types, with separate permissions to create, edit and delete them, for each event type |

An event's dates and prices are now in its sessions and ticket types, which have their own permissions for each event type. Someone who managed whole events in Events 2 needs those as well.

In Events 2, **Check-in tickets** also let someone check tickets in and out through the control panel's actions. That now needs **Edit purchased tickets**. **Check in purchased tickets** is only for the check-in page that a ticket's QR code opens, when the `checkinLogin` setting is on.

To check a group, sign in as one of its members and open **Events** and **Purchased Tickets**. [Permissions](docs:feature-tour/permissions) explains what each one allows.

### Zero Event Capacity

If your existing site used an event capacity of `0` to mean no event-wide limit, review those events before accepting bookings. An explicit zero prevents sales; a blank capacity leaves the session and ticket-type limits in control. See [Capacity](docs:feature-tour/capacity) for the calculation.

Change only events that were intended to be unlimited. Do not run a blanket update over every zero-capacity event: some may deliberately be closed for sales. Back up the database, clear the capacity on the affected events, and check availability for a representative session and ticket type before reopening sales.

### Ticket SKUs

The SKUs you set on tickets in Events 2 aren't carried over. Events 3 generates each ticket's SKU from the event type's **Ticket SKU Format** setting, and event types migrated from Events 2 don't have one, so every migrated ticket gets a new, random 10-character SKU. Tickets generated later get one too, until you set a format.

Orders placed before the upgrade keep the Events 2 SKU on their line items, including in each line item's snapshot, so past orders still show the SKU that was sold. Orders placed after the upgrade use the new SKUs, so a report that groups sales by SKU lists a ticket's Events 2 and Events 3 sales separately.

If a stock, accounting or fulfilment system, a template or a custom module looks tickets up by SKU, set a **Ticket SKU Format** on each event type that includes something different for each session, so every ticket gets its own SKU, then re-save the existing tickets with the [`resave/events-tickets`](docs:developers/console-commands#resave-events-tickets) console command to apply it. Update anything that stored the Events 2 SKUs to match. See [Title and SKU](docs:feature-tour/tickets#title-and-sku) for how ticket SKUs are generated.

### Tax and Shipping Categories

In Events 2, you chose a tax and shipping category for each ticket type. In Events 3, you choose one of each for the whole event type, and all of its tickets use them. If an event type's tickets all used the same category in Events 2, the upgrade sets it on the event type for you.

An event type can't keep more than one, so if its tickets used different categories, they're all charged at your store's default category after the upgrade. Suppose your **Conferences** event type had a standard-rated Adult ticket and a zero-rated Student ticket. Both would now use the default tax category, which could add tax to the Student ticket. The upgrade prints a message naming each event type this happened to, and adds it to Craft's logs. Tickets for past and disabled events count as well, so the one that's different may be an old one.

Before you sell tickets for those event types, go to **Events** → **Settings** → **Event Types**, open the event type, choose its **Tax Category** and **Shipping Category**, and save. If some of its tickets need a different category, sell them through an event that uses another event type.

If your site upgraded from Events 2 with Events 3.5.0 or earlier, none of the categories were carried over. Updating doesn't set them, because that would change what customers are charged on a live site. Check every event type whose tickets shouldn't use the store's default categories.

### Discounts and Sales

Commerce discounts and sales that are limited to certain tickets keep applying to them after the upgrade. The upgrade doesn't change conditions, so if one names a ticket, such as **Match Order** on a discount, choose the ticket there again.

If your site upgraded from Events 2 with Events 3.5.0 or earlier, these discounts and sales stopped applying. Updating doesn't change them, because an old coupon could start working again on a live site. The update adds their names to Craft's logs, and prints them if you update from the command line. Disabled and expired ones are included. To use one again, open it in Commerce, choose its tickets under **Only match certain purchasables…** and save.

Two kinds aren't listed, so check them yourself:

- Discounts and sales you've saved since the upgrade, because saving removed the old tickets.
- Discounts with a condition that names a ticket.

### Ticket Type Capacity on Sites Upgraded with Events 3.4.0 or Earlier

If your site upgraded from Events 2 with Events 3.4.0 or earlier, check the ticket type capacities on events that were live at the time and had tickets sold in Events 2. That upgrade set each ticket type's capacity to the quantity its ticket had left in Events 2, then counted the tickets already sold against it as well, so those sales were taken off twice. For example, a ticket with a quantity of 10 and 3 sold had 7 left in Events 2, but its ticket type got a capacity of 7 with 3 purchased, leaving only 4 on sale.

Upgrades from later releases set the capacity correctly. Updating doesn't change the capacity of events that were live when you upgraded, because Events can't tell whether you've already corrected one by hand. Ticket types with a blank capacity, tickets with no sales in Events 2, and events that weren't live on the primary site at the upgrade (such as expired, disabled or pending events) aren't affected by this. The next section covers events that weren't live.

For each affected event, compare each ticket type's **Capacity** with the total number of tickets you meant to sell for it. If you haven't already corrected it, it's short by the tickets sold for that ticket type in Events 2, which you can count from its purchased tickets created before the upgrade. Raise the capacity by that number, then check the **Available** column in the event's **Tickets** panel.

### Ticket Type Capacity on Sites Updated to Events 3.5.0

If your site upgraded from Events 2 with Events 3.4.0 or earlier, then updated to Events 3.5.0, check events that weren't live at the upgrade, had tickets sold in Events 2, and have more than one session. Events 3.5.0 raised the capacity of their ticket types by the number of tickets sold in Events 2. A ticket type's capacity applies to each session, so the other sessions could sell that many tickets too many. For example, with a capacity of 5 for each session and 2 tickets sold in Events 2, the capacity became 7.

This applies whether the sessions were added before or after that update. If one of these events still has a single session, its capacity is right for that session, but check it before you add another.

Updating doesn't lower these capacities, because Events can't tell whether you've already corrected one by hand. For each affected event, compare each ticket type's **Capacity** with the number of tickets you meant to sell for each session, and lower it if it's too high. Then check whether any other session has already sold more than that.

Later releases don't raise the capacity of an event with more than one session. If you update from Events 3.4.0 or earlier straight to one of those, the original session may show fewer seats left than before, and the ticket types are listed in Craft's logs.

## Architecture
The biggest change to Events 3 is the major change in content architecture for the plugin and managing events. It's best to familiarise yourself with the change in behaviour, particularly if you customise or extend the Events plugin.

The upgrade moves your events, tickets and purchased tickets to this structure for you. The changes it can't make for you are listed under [Breaking Changes](#breaking-changes), [Check In URL](#check-in-url) and [Changed Properties](#changed-properties).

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

## If the Upgrade Fails

On MySQL, an upgrade that fails can leave unfinished tables in your database, and they get in the way when you try again. `php craft up` can restore the backup it made, but that doesn't remove those tables. Updating from the control panel doesn't restore anything, so your database stays as it was when the upgrade failed.

In both cases, go back to a clean database before you try again:

1. Find the database backup from just before your **first** attempt. Craft keeps its backups in `storage/backups`, with the date and time (in UTC) in each filename. Don't choose the newest one, because Craft makes another each time you try, and the later ones contain the unfinished upgrade.
2. Copy that backup to another folder. Craft deletes its oldest backups once it has too many.
3. Run `php craft db/backup` to save a copy of the database as it is now, in case you need to come back to it.
4. Check whether anything else uses the same database, such as another Craft site. The next step removes **every table in the database**, including other software's. Only tables in your backup come back, as they were when it was made.
5. In a terminal in your Craft project root, restore the backup you copied:

    ```shell
    php craft db/restore /path/to/your-backup.sql --drop-all-tables
    ```

6. Fix the error that stopped the upgrade, then run `php craft up` again. Your site stays offline to visitors until that finishes.

If you don't have a backup from before your first attempt, don't run the upgrade again. The unfinished tables may hold the only copy of your purchased tickets, so contact support first.
