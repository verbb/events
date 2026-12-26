# Tickets
Once you’ve created your [Sessions](docs:feature-tour/sessions) and [Ticket Types](docs:feature-tour/ticket-types) for an event, you can generate **Tickets**. Tickets are actual, [purchasable](https://craftcms.com/docs/commerce/5.x/system/purchasables.html) items in Craft Commerce, and are what you add to your cart.

To handle recurring sessions, Tickets are automatically generated based on your Sessions and Ticket Types. As such, you don't need to manage them directly.

## Ticket Generation
When viewing an event in the control panel, and you have at least one Session and one Ticket Type, the **Ticket Status** panel in the sidebar shows whether your generated tickets are in sync.

Whenever you add or remove a Session or Ticket Type, the panel will notify you that ticket updates are pending. Click **Apply ticket updates** to queue a sync job. While the job runs, the panel shows live progress including the current step and a progress bar.

Ticket updates are processed in Craft’s queue, so larger events won’t block the control panel while tickets are being created or removed.

Tickets belong to the live event, not its drafts. While you edit a draft of a published event, the **Tickets**, **Purchased Tickets** and **Ticket Status** panels show the live event’s tickets and sales, read-only. Ticket updates are applied from the live event, once the draft has been applied. A new event that hasn’t been published yet has no tickets, so it doesn’t show these panels.

Changing element attributes such as Session dates or Ticket Type pricing doesn't require tickets to be regenerated, as they are dynamically resolved.

Enabling a session or ticket type is the exception. Disabling one takes its tickets off sale straight away, and applying ticket updates while it's disabled saves its tickets as disabled as well. When you enable it again, those tickets stay off sale until ticket updates are applied again, and the **Ticket Status** panel shows that ticket updates are pending.

This matters when you prepare a ticket type to go on sale later. Say an event has an Early Bird ticket type, and you add a Standard ticket type that's disabled until Early Bird sells out, then apply ticket updates. When Standard goes on sale, enable it, save the event and click **Apply ticket updates**. Until the update finishes, Standard tickets can't be added to a cart. The same applies to a session you enable after ticket updates were applied.

### Auto-Apply
By default, ticket updates must be applied manually. To automatically queue updates when saving an event with pending changes, enable **Apply Pending Ticket Updates** under Settings → Events → Tickets, or set `applyPendingTicketUpdates` to `true` in your [config file](docs:get-started/configuration).

## Title and SKU
A ticket’s title and SKU is automatically generated based on your Event Type’s **Ticket Title Format** and **Ticket SKU Format** settings.

The ticket’s title is also its description in Commerce, which is what carts, orders and order emails show for the line item. New event types use `{event.title} - {type.title} - {session.title}`, so tickets for two events on the same date can be told apart. Existing event types keep the format they already have, which for most is the earlier default `{type.title} - {session.title}`. If your customers buy tickets for more than one event at a time, add `{event.title}` to it, and change the **Purchased Ticket Title Format** to `{ticket.title}` so purchased tickets don’t name the event twice.

A blank **Ticket SKU Format** gives each ticket a random SKU. If you set one, include something that differs between sessions, such as `{sessionId}`, and between ticket types, such as `{typeId}`. Otherwise several tickets share one SKU, and looking a ticket up by its SKU can find the wrong one. Saving an event type warns you when its format would give every session’s tickets the same SKU. It doesn’t change the SKUs of tickets that already exist.

Either format can include custom fields from the ticket’s event, session or ticket type, such as `{event.region}`, `{session.room}` or `{type.tier}`. For a relation field, choose what to show, such as `{event.venue.one().title}`. Set those fields to required, so every ticket has a value for them. Tickets have no custom field values of their own, so a field’s handle by itself, such as `{room}`, doesn’t work.

## Purchased Ticket
Once a Ticket has been added to a cart, and the user completes checkout, these tickets are converted to a [Purchased Ticket](docs:reference/purchased-ticket) which differentiate between a Ticket available for sale, and one that's been reserved.

A purchased ticket’s title comes from the event type’s **Purchased Ticket Title Format**, which is `{ticket.title}` for new event types, as their ticket titles already name the event. It can use the purchased ticket’s [properties](docs:reference/purchased-ticket#properties), such as `{event.title} - {session.title}`, and the order’s reference with `{order.reference}`. The reference is shown as the store’s **Order Reference Number Format** builds it, wherever titles appear, including to anyone holding the ticket, so check that format holds nothing you wouldn’t print on a ticket. Other order and line item details can’t be used, because titles can appear on the ticket check-in page. If the format can’t be rendered, the purchased ticket uses its event and ticket titles instead, and the reason is logged.

## Stock
Ticket stock is calculated from the most restrictive remaining capacity available to the generated ticket. That can include the ticket type, the ticket’s session, and the parent event.

See [Capacity](docs:feature-tour/capacity) for the full calculation rules and multi-session behavior.