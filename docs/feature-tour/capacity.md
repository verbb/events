# Capacity

Events supports capacity limits at three levels: ticket type, session, and event. Each limit is optional, and a blank capacity means that level does not add a limit.

When a ticket is checked for availability, Events uses the most restrictive remaining limit:

```
min(ticket type remaining, session remaining if set, event remaining if set)
```

For example, if a ticket type has 12 seats remaining, its session has 8 seats remaining, and the event has 5 seats remaining, the ticket has 5 seats available.

For tickets that admit more than one person, `ticket.stock` reports the number of whole tickets available to purchase. `ticket.remainingSeats` reports the remaining seats. For example, nine remaining seats allow two tickets that each admit four people. The control panel’s Available column continues to show seats.

Each purchased ticket keeps the number of seats it was sold with. Changing **Seats Per Ticket** on a ticket type that already has sales only affects tickets sold afterwards, and deleting the ticket type doesn’t release its seats.

Purchased counts only include **active** purchased tickets. Cancelled reservations are kept for reporting, but no longer consume capacity.

## Ticket Type Capacity

Ticket type capacity limits the seats sold for that type. If the capacity is blank, that ticket type is treated as unlimited unless a session or event capacity also applies.

Purchased counts for this limit are scoped to the generated ticket, which represents a specific session and ticket type combination.

## Session Capacity

Session capacity is a shared pool across all ticket types for a single session. Use this when each class, course date, performance, or session has its own attendee limit.

If the session capacity is blank, the session does not add a capacity limit and availability falls back to ticket type capacity, plus event capacity if set.

## Event Capacity

Event capacity is a shared pool across the whole event. This includes all sessions and all ticket types.

For multi-session events, leave event capacity blank unless every session should draw from the same event-wide pool. For example, an event capacity of 20 means 20 seats total across the event, not 20 seats per session.

## Auto and Zero Values

Blank capacity values are treated as auto/no limit for that level.

A value of `0` is an explicit zero-capacity limit. Leave a capacity blank to omit that level from the availability calculation.

## Capacity, Purchased and Remaining on the Events Index

The Events index in the control panel can show **Capacity**, **Purchased** and **Remaining** columns, which give a quick total for each event. They're worked out differently from ticket availability. Instead of taking the most restrictive limit, they use the highest level that has a capacity and add up the levels below it only where none is set.

**Capacity** shows the event's capacity when it has one. Otherwise it adds up the event's sessions. A session with a capacity adds that capacity, and a session without one adds the capacity of every ticket type on the event, as ticket type capacity applies to each session separately. If one of those ticket types has a blank capacity, the column shows **Unlimited**.

**Purchased** shows the seats held by the event's active purchased tickets, followed by the number of cancelled seats in brackets when there are any.

**Remaining** follows the same rule as Capacity, with the seats already sold taken off. With an event capacity, it's the event capacity minus the Purchased figure. Otherwise it adds up the sessions. A session with a capacity adds that capacity minus the seats sold for the session, and a session without one adds, for each of its tickets, the ticket type's capacity minus the seats sold for that ticket. If one of those ticket types has a blank capacity, the column shows a dash. For a session without a capacity, Remaining is worked out from the generated tickets, so a ticket type added since ticket updates were last applied isn't included until ticket updates are applied again. An oversold event, session or ticket counts as zero rather than a negative number.

Capacity and Remaining both include disabled sessions and ticket types.

Because a capacity at a higher level replaces the levels below it, neither column accounts for ticket types that run out first. For example, a session with a capacity of 50 and one ticket type with a capacity of 10 shows a Capacity of 50 and 50 Remaining, even though only 10 tickets can be sold. In the same way, an event capacity of 100 shows 100 even when its sessions only allow 40 in total. For the number of seats that can actually be sold, check the **Available** column in the event's **Tickets** panel, which uses the full availability calculation for each ticket.

## Checkout and Fulfillment

Events checks the combined seat requirements of the cart before payment. Adding tickets to a cart does not reserve seats.

When an order completes, Events allocates its event tickets together. If capacity changes while an external payment is pending, the completed order is retained and no partial set of event tickets is issued. An order notice identifies the fulfillment problem so staff can review availability and arrange fulfillment or a refund before confirming attendance. Commerce 5.7 and later show this as an admin notice; earlier supported versions use an ordinary order notice.

Purchased tickets are only issued when an order completes. Changing a completed order’s ticket line items in Commerce’s order editor doesn’t add or cancel purchased tickets or check capacity, so the order edit page shows a warning in its sidebar on completed orders with tickets. Cancel, duplicate or move purchased tickets in **Events → Purchased Tickets** instead. The warning links there, searching for the order’s reference, for staff who can view purchased tickets.

## Releasing Capacity

When an order is cancelled or refunded, its purchased tickets should be **cancelled** so they no longer count toward capacity.

### Cancelling Purchased Tickets

Use the **Cancel tickets** action in **Events → Purchased Tickets**. Cancelled tickets:

- Stop counting toward ticket type, session, and event capacity
- Remain visible for reporting and audit history
- Cannot be checked in

Use **Restore tickets** to make a cancelled reservation active again, as long as the related order has not been moved to a release-capacity status.

Restoring a ticket also requires enough remaining capacity. If another order has used the released seats, the reservation stays cancelled.

Deleting a purchased ticket moves it to the trash, and it can’t be restored from the control panel. A developer can bring it back with `php craft elements/restore`, which makes the same checks when the reservation was active.

A purchased ticket disabled with its **Enabled in System** switch doesn’t hold a seat, though its reservation stays active. Enabling it again, or duplicating an enabled active purchased ticket, needs enough remaining capacity.

Moving an enabled, active purchased ticket to another ticket on its edit page also needs enough remaining capacity for that ticket. The seats it holds before the move count as free, so it can move within a full session or event. A move to another ticket type needs that type’s **Seats Per Ticket**.

Refunds and ticket downloads go by the order’s line items. To swap a ticket for another one on the same order, change the order’s line items first, then change **Ticket** on the purchased ticket. Saving it moves it to the new ticket’s line item, if that has fewer purchased tickets than its quantity. Otherwise it stays on the line item it was bought with. If you changed the purchased ticket first, save it again after changing the order.

Do this before refunding any of those tickets, so the refund can find them. If the new tickets cost less, refund the difference first, then refund a ticket.

### Order Status Changes

When a Commerce order moves to one of the configured **Release Capacity Order Statuses** (Settings → Events → Tickets), Events automatically cancels all active purchased tickets for that order.

The default handles are `cancelled`, `canceled`, and `refunded`. Update these to match your store’s order statuses.

### Refunds

When **Cancel Purchased Tickets on Refund** is enabled (Settings → Events → Tickets), Events cancels purchased tickets automatically when Commerce refunds are processed.

For orders with a single ticket line item, Events cancels tickets based on the refunded amount. For full transaction refunds on orders with multiple ticket line items, all active purchased tickets are cancelled.

If an order is only for tickets, with no products, shipping or tax added to the order as a whole, a partial refund keeps the tickets that are still paid for:

- Cancelling a ticket and then refunding it doesn’t cancel another one.
- Refunding a ticket line item you’ve removed from the order doesn’t cancel tickets on the line item that’s left. If the tickets that are left are free, refunding the whole payment does cancel them.

If you cancel a ticket without refunding it, or move it to another order, a later refund on the original order may not cancel the refunded ticket. Check the order’s purchased tickets after the refund, and cancel that ticket yourself.

### Deleted Orders

Deleting a completed order cancels its active purchased tickets with the reason “Order deleted.”, whether the order goes to the trash or is deleted permanently. They release their seats and can’t be checked in. Restoring the order leaves them cancelled. Once the order is back, use **Restore tickets** to make them active again, which needs enough remaining capacity as usual. They can’t be restored while the order is in the trash. Purchased tickets of a permanently deleted order no longer have an order, so they can be restored at any time.

Commerce’s `commerce/reset-data` console command is an exception. It deletes every order straight from the database, so Events can’t cancel their purchased tickets. They stay active without an order, keep their seats and can still be checked in. If you use the command to clear test orders before launch, go to **Events → Purchased Tickets** afterwards and delete the purchased tickets it left behind, or cancel them to keep a record. Otherwise your events can show as sold out before anyone has bought a ticket.

### Deleting Purchased Tickets

Deleting a purchased ticket is separate from cancellation. Use deletion only to remove mistaken records or for GDPR cleanup. Cancelled tickets can be permanently deleted from the trash, or with:

```bash
./craft events/purchased-tickets/purge-trashed --dry-run=0
```

Trashed records can also be purged automatically after a retention period via **Trashed Purchased Ticket Retention** in plugin settings.
