# Changelog

## Unreleased

### Fixed
- Fixed waiting Events jobs, and Craft’s own jobs for events, sessions and tickets, stopping the rest of Craft’s queue while Events is disabled. Those jobs now fail instead, and can be retried from the queue manager once Events is enabled again.
- Fixed code that’s deprecated in PHP 8.4 and later.

## 3.6.0 - 2026-12-28

> {warning} If your site upgraded from Events 2 with Events 3.4.0 or earlier, then updated to 3.5.0, events that weren’t live at that upgrade, had tickets sold in Events 2 and have more than one session may have too many seats on sale. This release fixes that for sites updating from 3.4.0 or earlier, but doesn’t change capacities that 3.5.0 has already raised, as some may have been corrected by hand. Check them, and check the capacity before adding a session to one of these events, as described in [Upgrading from v2](https://verbb.io/craft-plugins/events/docs/v3/get-started/upgrading-from-v2).

### Added
- Added the `sessionEnded` ticket query param.
- Added `url` to events in GraphQL.

### Changed
- The ticket picker on purchased tickets now opens on tickets for current and upcoming sessions. Tickets for past sessions are still under “All tickets”. ([#202](https://github.com/verbb/events/issues/202))
- Ticket types deleted while editing a live event are now deleted when the event is saved, rather than straight away.
- On Craft 5.12.8 and later, creating, editing, duplicating, restoring and deleting the sessions and ticket types of existing events now needs the “Edit events” permission. Craft already refuses to save them without it, but the control panel still offered to. Give “Edit events” to users who only manage sessions or ticket types.
- Ticket queries with the `hasEvent` param now take each ticket’s title, event, session and ticket type from the site named in the event criteria, instead of the current site. This includes GraphQL ticket queries with a `site` argument.
- Event types can no longer be deleted in the control panel while they have purchased tickets for events that have been permanently deleted, as deleting the event type would remove the fields for their attendee details.
- `verbb\events\elements\Event::updateTickets()` now throws an exception when a ticket can’t be created.
- Improved the performance of ticket listings when a catalog pricing rule changes the regular price.
- Improved the performance of ticket queries with the `hasEvent` param.
- Improved the performance of GraphQL queries for sessions and ticket types, and for tickets that include their session.
- Improved the performance of tickets and purchased tickets when their event, session or ticket type has been deleted.
- Improved the performance of deleting and restoring events with a lot of sessions, and of deleting all occurrences of a recurring session.
- Updated Plugin Kit to 2.6.2 and the frontend build toolchain to Vite 8.4.6.
- Updated the required version of `verbb/base` to 3.2.1.
- Existing sessions and ticket types opened from a draft of a published event now say that saving them changes the live event straight away.

### Fixed
- Fixed a high-severity SQL injection vulnerability affecting sites with Craft’s MCP server enabled.
- Fixed the Events 2 upgrade only keeping one ticket type’s custom fields for each event type, which hid attendee details on purchased tickets. Updating restores details for fields that are still in the event type’s field layout. Any it can’t restore are listed in Craft’s logs, so check those before resaving or editing purchased tickets, as that removes the details for good.
- Fixed attendee details missing from purchased tickets upgraded from Events 2 with Events 3.0.20 or earlier.
- Fixed purchased tickets losing their attendee details once Craft permanently deletes a deleted event or ticket type, which is after 30 days by default. The details no longer showed, and resaving the purchased ticket removed them for good. Any that were removed can’t be restored. For events that are already permanently deleted, updating shows the details again if it can tell which event type they were for, which it usually can’t for purchased tickets from Events 2. If it can’t, the purchased tickets are listed in Craft’s logs, so check those before resaving or editing them.
- Fixed ticket queries with the `hasEvent` param, and GraphQL ticket queries, returning nothing on secondary sites.
- Fixed deleting a session or ticket type from an event draft also deleting it from the live event. It’s now deleted from the live event when the draft is applied.
- Fixed applying an event draft, or saving unsaved edits, putting back an older Capacity, Post Date or Expiry Date when they’d since been changed on the live event. Check these fields before applying drafts that were open during the update.
- Fixed an error when opening or applying an event draft, or an event with unsaved changes, after a session had been added to the live event. Drafts that were already affected can be opened again.
- Fixed changing the Session Title Format, or resaving sessions or ticket types, moving their event’s Date Updated back on Craft 5.12.0 to 5.12.8. Applying an older event draft could then overwrite newer changes to the live event.
- Fixed an event’s start and end dates including sessions that are disabled for the site, which kept past events in lists of upcoming events and sorted others by the wrong date. If your Event URI Format uses `startDate` or `endDate`, the URLs of events with sessions that are disabled for a site can change the next time they’re saved.
- Fixed catalog pricing promotions ignoring changes to a ticket type’s Promotable setting for tickets that already exist. Updating corrects existing tickets once the queue has run, so some may start or stop being discounted.
- Fixed session queries with `owner(event)` or `primaryOwner(event)`, and ticket type queries with `owner(event)`, returning the wrong site for results on other sites, which could overwrite content when saving them.
- Fixed resaving or saving a purchased ticket undoing a cancellation, restore, check-in or check-out made after it was loaded.
- Fixed ticket names in Commerce’s order editor, purchased ticket search results and session titles on other sites staying out of date after updating, when an event, session or ticket type was renamed or rescheduled before 3.5.0. They’re corrected in the queue after updating. ([#182](https://github.com/verbb/events/issues/182))
- Fixed cached templates showing the wrong availability after tickets were sold, cancelled or restored.
- Fixed cached event lists and GraphQL results that eager-load tickets not including new tickets.
- Fixed cached event lists and GraphQL results not updating when a session’s dates changed.
- Fixed changes to several occurrences of a recurring session removing or sharing the other occurrences’ Matrix, Addresses and Content Block content, or entries in their CKEditor fields.
- Fixed partial refunds cancelling tickets that were still paid for, such as when the refunded ticket had already been cancelled, its line item had been removed, or the order had been refunded before.
- Fixed refunds not cancelling purchased tickets whose ticket had been permanently deleted, or cancelling another ticket on the order instead.
- Fixed full refunds not cancelling purchased tickets that no longer had a line item on the order.
- Fixed ticket downloads and partial refunds missing a purchased ticket after it was changed to another ticket on the same order.
- Fixed tickets keeping the old price or name in Commerce when a ticket type, session, event or the Ticket Title Format was changed while ticket updates were running.
- Fixed updating from 3.4.0 or earlier raising ticket type capacities for every session, on events upgraded from Events 2 that have had sessions added.
- Fixed the Events 2 upgrade not keeping tax and shipping categories, which charged tickets at the store’s default. Event types whose tickets used different categories still need to be set by hand, and the upgrade now names them.
- Fixed the Events 2 upgrade stopping Commerce discounts and sales that are limited to certain tickets from applying. Sites that have already upgraded aren’t changed, as old coupons could start working again. Instead, updating adds the ones to check to Craft’s logs. See [Upgrading from v2](https://verbb.io/craft-plugins/events/docs/v3/get-started/upgrading-from-v2).
- Fixed adding a site, or force-applying project config, removing event type field layouts on sites upgraded from Events 2.
- Fixed Craft being unable to restore its backup on MySQL when the Events 2 upgrade fails.
- Fixed running the Events 2 upgrade again after it failed creating duplicate sessions, ticket types and tickets. It now stops and explains how to restore the backup first.
- Fixed the Events 2 upgrade putting recently deleted tickets back on sale. Any that had been sold are kept but disabled, so their purchased tickets keep their details.
- Fixed events losing their titles in the Events 2 upgrade when their event type had no field layout. Updating restores the titles of events that are still missing one.
- Fixed some purchased tickets upgraded from Events 2 with Events 3.0.20 or earlier not being linked to their ticket and ticket type.
- Fixed the Events 2 upgrade replacing translated ticket fields and ticket type titles with the primary site’s. Translated Matrix fields still get the primary site’s entries, so check those after upgrading.
- Fixed an event’s `startDate` and `endDate` being empty or incomplete on drafts, revisions and previews.
- Fixed previews of edited events not listing the event’s tickets.
- Fixed session titles using the date format and month names of another site, or of the user who saved the session, instead of their own site’s. Titles that already have the wrong format update when sessions are re-saved, for example with `php craft resave/events-sessions --site='*' --update-search-index`.
- Fixed dates in downloaded ticket PDFs sometimes using another language’s format instead of their site’s.
- Fixed session titles, and the ticket names that include them, keeping an event’s old title or other details when the Session Title Format uses them and the event was changed.
- Fixed an event’s URL and Generated Fields changing to today’s date when applying a draft or reverting to a revision, if they use the event’s `startDate` or `endDate`. To correct any that are already wrong, run `php craft resave/events-events`.
- Fixed a refused save of an event’s changes still saving its live sessions, which could give them the event’s unpublished title when the Session Title Format uses it.
- Fixed a draft’s ticket type order being lost when it’s applied after the live event has been saved, on Craft 5.12.6 and later.
- Fixed the Tickets and Purchased Tickets panels going empty, and purchased tickets not cancelling, after an event’s edit page autosaved.
- Fixed the Ticket Status panel showing for events that haven’t been published yet, where its “Apply ticket updates” button published the event.
- Fixed the Ticket Status panel showing “Apply ticket updates” and “Retry ticket updates” buttons that did nothing to users who can view an event but not edit it.
- Fixed the pending ticket updates notice not clearing for event types on multiple sites that don’t include the primary site.
- Fixed ticket updates being marked as complete when a ticket couldn’t be created. The event now shows the reason, and the update can be retried.
- Fixed tickets staying enabled after their session or ticket type was disabled for every site, on event types enabled for more than one site. Enabling one again needs ticket updates applied, as it already does for event types on one site.
- Fixed saving an event type being slow when its Ticket Title Format changes and it has a lot of tickets. Ticket names are now updated in the queue.
- Fixed saving an event, or changing all occurrences of a session, checking ticket names separately for every session.
- Fixed ticket updates showing as running for an hour after their queue job was killed.
- Fixed an event’s edit page reloading while a session or ticket type was open when a ticket update finished, which lost its unsaved changes.
- Fixed the Sessions panel on an event revision letting sessions be added to the revision instead of the event.
- Fixed deleted events and ticket types not having a Restore action in the control panel.
- Fixed whole-number fields such as Capacity changing refused text like “1,000” to another number, which was then saved with the event the next time.
- Fixed changing the date or time of a recurring session not applying to other occurrences, when only the time was changed, or when editing from its own edit page or a mobile device.
- Fixed clearing the start date of a recurring session after changing it still moving other occurrences.
- Fixed moving several occurrences of a recurring session putting some of the others an hour out, when the user’s time zone has different daylight saving to the system time zone.
- Fixed changing several occurrences of a recurring session giving a server error when one of them couldn’t take the change. The form now says which one.
- Fixed a server error when moving all occurrences of a recurring session if a disabled one had no start date, or when deleting that one with “This and all future occurrences”.
- Fixed event drafts and autosaved edits offering to change several occurrences of a live event’s recurring session at once, which always failed. They now say what to do instead.
- Fixed status changes for other sites not being applied to the other occurrences when changing several occurrences of a recurring session.
- Fixed a recurring session losing its title when changes were applied to a custom range that didn’t include it.
- Fixed recurring sessions repeating on the wrong days of the week, or ending a day early or late, when a time zone was chosen for the session and its start falls on a different date in the user’s time zone.
- Fixed daily recurring sessions failing to save, or having the wrong length, when one starts in the hour skipped by daylight saving time.
- Fixed being unable to create monthly sessions on mobile devices.
- Fixed deleting a recurring session from its edit page doing nothing, but saying it had worked, when the session wasn’t on the primary site or the user couldn’t edit that site.
- Fixed the Delete session dialog for recurring sessions not mentioning purchased tickets before anything is deleted.
- Fixed an error page being shown after deleting recurring sessions from a session’s edit page, when another session couldn’t be deleted.
- Fixed restored sessions not being found when searching for their title.
- Fixed an error adding or saving sessions, or publishing events with sessions, when the Session Title Format can’t be rendered. The problem is now logged and the session’s dates are used as its title.
- Fixed partial refunds cancelling purchased tickets that had been moved to another order before Events 3.5, and those tickets’ download links not working.
- Fixed moving a purchased ticket to an event of another event type losing its custom field values.
- Fixed changes to a purchased ticket’s custom fields not saving in the control panel, when the field has a condition about the ticket type in the event type’s Ticket Type Fields. Fields that a user can’t edit are now read-only.
- Fixed custom fields in the Purchased Ticket Title Format always being blank.
- Fixed purchased tickets not being found by their order’s new reference after it’s changed, and still being found by the old one.
- Fixed tickets and purchased tickets not showing their event, session and ticket type in the control panel, or being found by them when searching, for event types that aren’t enabled for the primary site.
- Fixed purchased ticket lists loading the order and customer separately for every ticket when showing names or emails.
- Fixed purchased tickets running an extra query for every order when their title format uses `{order.reference}`.
- Fixed the Restore tickets and Cancel tickets actions saying all of the selected purchased tickets were restored or cancelled when some weren’t.
- Fixed the Purchased Tickets link in the order edit page’s warning opening an empty list when another source was last open on the Purchased Tickets index.
- Fixed the ticket check-in page not being able to check tickets in when Craft’s `asyncCsrfInputs` setting is on.
- Fixed a purchased ticket’s edit page showing it as checked in after a `beforeCheckIn` listener refused the check-in.
- Fixed the default Release Capacity Order Statuses coming back after the setting was cleared.
- Fixed ticket PDFs showing dates in the time zone of the control panel user whose request made them, rather than the system time zone.
- Fixed ticket PDFs downloaded from a secondary site showing the primary site’s event, or no event name and the wrong session date for events that aren’t on the primary site.
- Fixed ticket PDFs listing tickets out of order when an order’s tickets weren’t all created in the same second.
- Fixed order emails not including the ticket PDF when the ticket had been permanently deleted.
- Fixed calendar links on secondary sites returning the primary site’s events, or a 404 for events that aren’t live on the primary site. Links that are already in use keep working as they did, so calendars subscribed to a secondary site’s feed need to subscribe again.
- Fixed ICS exports listing every stored value of fields such as map addresses, instead of the address.
- Fixed an error, or text split into single letters, in ICS exports of a JSON field holding a single value.
- Fixed the ICS entry for an event with both timed and all-day sessions leaving out the last day when it’s an all-day session.
- Fixed calendar feeds running extra queries for every event.
- Fixed the ICS guide’s calendar feed example escaping event names for HTML. If you use `craft.events.getIcsFeed()` in a template, add the `raw` filter.
- Fixed tickets being called “Ticket” and their ID, or showing a blank price or description, when a session field’s handle matches a ticket property such as `type`.
- Fixed tickets getting a new random SKU each time they’re saved when a session field has the handle `sku`.
- Fixed dates in ticket titles, ticket SKUs and purchased ticket titles using the control panel user’s own time zone and date format, or US English on the command line, instead of the site’s. Some sessions could end up sharing a SKU.
- Fixed tickets that already exist being left out of a new Craft Commerce store’s catalog pricing. If you’ve already added a store since creating tickets, run `php craft resave/events-tickets`, which also applies each event type’s current Ticket SKU Format to its existing tickets.
- Fixed `resave/events-tickets` skipping tickets for event types that aren’t enabled for the primary site.
- Fixed the control panel’s order editor and search using a ticket’s outdated title after its session or ticket type was changed on a secondary site, and for event types that aren’t enabled for the primary site. ([#182](https://github.com/verbb/events/issues/182))
- Fixed events, sessions and ticket types staying on the primary site after it was turned off in their event type’s Site Settings. To clear any already there, run `php craft resave/events-events --site=<handle>` with the handle of a site that still has those events.
- Fixed event type settings showing, and then saving, the wrong tax and shipping category when the event type had none or its category had been deleted.
- Fixed saving an event type not showing a confirmation, or the warning about a Ticket SKU Format that gives every session the same SKU.
- Fixed event types not warning about a Ticket SKU Format that gives every session the same SKU, when it or the Ticket Title Format includes a ticket type’s custom field.
- Fixed the Ticket Title Format and Ticket SKU Format instructions giving a custom field example that doesn’t work. Use `{session.myCustomField}` or `{type.myCustomField}`.
- Fixed the Ticket SKU Format setting suggesting a format that can’t be used.
- Fixed a database error when saving an event type with a title or SKU format longer than 255 characters.
- Fixed event types accepting two fields with the same handle in Session Fields or Ticket Type Fields, which made the fields overwrite each other’s values. Event types that already have a duplicate need it renamed before they can be saved again.
- Fixed the event type settings not showing which tab has an error, when a field layout stops them from saving.
- Fixed an error when saving an event type with every site turned off, and when applying project config for an event type whose only site had been deleted.
- Fixed the Capacity and Remaining columns on the Events index leaving out disabled sessions when the Sessions column is shown, or when the event has unsaved session changes.
- Fixed the Sessions and Ticket Types columns on the Events index being blank, or showing `[]`.
- Fixed the Event Type filter being offered on a single event type’s source, where it listed events from other event types.
- Fixed the Price column in an event’s Ticket Types table using the primary store’s currency when editing the event on a site with a different store.
- Fixed sorting tickets by Title having no effect.
- Fixed sorting an event’s sessions by “Is Occurrence?” only sorting within each page.
- Fixed an error on an entry type’s settings page after showing an Events field on its cards.
- Fixed event queries returning the wrong events when sorting by `startDate` or `endDate` along with another column, and using a limit or pagination.
- Fixed the `owner` and `primaryOwner` ticket type query params ignoring the event’s site, which could return another site’s content. Saving ticket types found with `owner` could also overwrite that content on the event’s site.
- Fixed `craft.events.tickets()` and `craft.events.purchasedTickets()` failing or ignoring `event`, `session`, `type`, `ticket` and `ticketType` when they’re passed as a hash.
- Fixed an error when using an event query after passing it to `hasEvent` on a session, ticket or ticket type query.
- Fixed `hasEvent` on session and ticket type queries only finding results for the current site when the query is for another site.
- Fixed an error when querying sessions or ticket types by `typeId`, including through MCP.
- Fixed cached ticket lists that leave out events by ID not updating when new tickets are added.
- Fixed event reference tags that use a slug, such as `{event:workshops/my-event:title}`, not being replaced.
- Fixed event types’ Generated Fields not being available to select in GraphQL.
- Fixed an error when querying an Events field in GraphQL, if it has events of a type the schema doesn’t include.
- Fixed GraphQL queries for events, sessions, ticket types, tickets and purchased tickets failing when Craft’s `gqlTypePrefix` config setting is used.
- Fixed an error on Feed Me’s Feeds page and mapping screen when an event feed had no event type set.
- Fixed new events imported with Feed Me ignoring their event type’s Default Status. To import events as enabled when Default Status is off, map the feed’s Enabled field.
- Fixed staff being unable to add tickets to orders for any site but the primary one, as Commerce’s order editor didn’t list them.
- Fixed the tickets of an event, session or ticket type loaded from another site using the current site’s titles, including in GraphQL and when eager-loaded.
- Fixed `capacity(':empty:')` including sessions and ticket types with a capacity of 0, `price(':empty:')` including free ticket types, and `':notempty:'` leaving them out, on MySQL.
- Fixed purchased tickets being restored from the trash with `php craft elements/restore` when their seat had been sold again, or their order had been deleted or cancelled.
- Fixed the messages for deleting purchased tickets saying they’re permanently deleted, when they go to the trash.

## 3.5.0 - 2026-12-19

> {warning} If your site upgraded from Events 2 with Events 3.4.0 or earlier, ticket types on events that were live at that upgrade and had tickets sold in Events 2 may have too few seats left. This release fixes the upgrade, but doesn’t change those capacities, as some may already have been corrected by hand. Check them as described in [Upgrading from v2](https://verbb.io/craft-plugins/events/docs/v3/get-started/upgrading-from-v2).

### Added
- Added the `allDay` session query param.
- Added `verbb\events\elements\PurchasedTicket::getFirstName()`, `getLastName()` and `getEmail()`, so purchased tickets have `firstName`, `lastName` and `email`.
- Added `verbb\events\elements\PurchasedTicket::$seats`.
- Added the Stop Sales When Sessions End setting, which stops selling a session’s tickets once it has ended. It’s on for new installs and off for existing sites, so check it after updating, especially for recurring events.
- Added support for `{order.reference}` in the Purchased Ticket Title Format. Other order and line item details still can’t be used.

### Changed
- Sessions with purchased tickets can no longer be deleted on their own, and the message says how many they have. Deleting one from its edit page or a slideout says so before anything is deleted. Deleting the whole event still deletes its sessions.
- Purchased tickets can no longer be restored or made active while their session is in the trash.
- Deleting a completed order now cancels its purchased tickets, which releases their seats. They can’t be restored while the order is in the trash.
- Moving a purchased ticket to another ticket in the control panel now needs a free seat on that ticket, as restoring one does.
- Commerce’s order edit page now warns that changing a completed order’s ticket line items doesn’t add or cancel purchased tickets.
- Ticket and purchased ticket searches now find the new name or date after an event, session or ticket type is renamed or rescheduled. Their search indexes are updated in the queue.
- New event types now include the event title in their default Ticket Title Format, so line items for different events can be told apart. Their default Purchased Ticket Title Format is `{ticket.title}`. Existing event types keep their formats.
- Saving an event type now warns when its Ticket SKU Format would give the tickets for every session of an event the same SKU.
- Improved the performance of ticket capacity checks on cart updates, checkout and purchased ticket restores for events with many purchased tickets. Used seats are now counted in the database and shared across the checks in a request.
- Improved the performance of checking whether sessions and ticket types are available.
- Improved the performance of ticket updates for events with many sessions and ticket types.
- Improved memory use and performance of the Capacity, Purchased and Remaining columns on the Events index, for events with many sessions and ticket types.
- Improved the performance of GraphQL event queries that include sessions, ticket types or tickets.
- Improved the performance of GraphQL queries for tickets and purchased tickets that include their event, session, ticket type or ticket. Permission checks for these relations now run once per related element in each query, rather than once per result.
- Improved the performance of the `events_purchased_tickets_list` MCP tool.
- Improved the performance of garbage collection for sites with many trashed purchased tickets. Purchased tickets that are still inside the retention period are no longer loaded on every run.
- Improved the performance of upgrading from Events 2 on sites with many purchased tickets.

### Fixed
- Fixed purchased tickets being cancelled when a Commerce refund failed at the gateway.
- Fixed refunds cancelling the wrong number of purchased tickets. Small partial refunds no longer cancel a ticket, partial refunds are measured against the discounted ticket price in the store’s currency, and fully refunding an order (including over several refunds) now cancels all of its tickets.
- Fixed an error when refunding an order with a custom line item, which also left the order’s tickets uncancelled (Commerce 5.1+).
- Fixed ticket PDFs not being attached to emails for orders whose custom line item came before their tickets (Commerce 5.1+).
- Fixed an error in the Klaviyo Connect integration for orders with custom line items (Commerce 5.1+).
- Fixed purchased tickets that couldn’t be cancelled, restored or checked in from their check-in link, and weren’t cancelled with their order, when an attendee detail entered at checkout wasn’t valid for its field.
- Fixed cancelled tickets being included in ticket PDF downloads and in PDFs attached to order emails.
- Fixed a ticket check-in or check-out that overlapped a cancellation or refund restoring the cancelled ticket and retaking its seat.
- Fixed purchased tickets moved to another order in the control panel keeping the old order’s line item, which broke their download link and let a refund of the old order cancel them.
- Fixed seats already sold changing when a ticket type’s Seats Per Ticket was edited, or the ticket type was permanently deleted, which could oversell an event. Purchased tickets now keep the number of seats they were sold with.
- Fixed deleting an event type removing the event, session and ticket details of its purchased tickets. Event types with purchased tickets can no longer be deleted in the control panel.
- Fixed duplicating a purchased ticket, or enabling a disabled one, ignoring event, session and ticket type capacity.
- Fixed the purchased ticket edit page suggesting that disabled purchased tickets keep their seat.
- Fixed `checkedIn(false)` (including the GraphQL `checkedIn: false` argument) not returning purchased tickets that had never been checked in.
- Fixed the Active and Cancelled status filters on the Purchased Tickets index always showing no results.
- Fixed the control panel reporting a purchased ticket as checked out when the check-out was prevented.
- Fixed upgrading from Events 2 setting each ticket type’s capacity to the ticket’s remaining quantity, which counted tickets sold before the upgrade twice.
- Fixed upgrading from Events 2 not generating tickets for events that weren’t live on the primary site (for example expired, disabled or pending events), which left their purchased tickets and order line items without an Events 3 ticket. Sites that have already upgraded are repaired automatically.
- Fixed purchased tickets that were in the trash when upgrading to 3.1.5 or later staying in the trash, where garbage collection would permanently delete them. They’re now restored as cancelled purchased tickets, including on sites that have already upgraded.
- Fixed event types losing their thumbnail and card fields when project config from before Craft 5.9 was applied.
- Fixed reverting an event to an earlier revision trashing the sessions and ticket types in that revision.
- Fixed “Delete event for this site” overwriting the event’s content for that site with another site’s content. The action is no longer available.
- Fixed resaving purchased tickets clearing their custom field values when their ticket type was in the trash or not available on the primary site.
- Fixed purchased tickets not receiving their ticket type’s custom field values. Line item options still replace them.
- Fixed the Trashed Purchased Ticket Retention setting’s description, which said it could keep purchased tickets for longer than Craft’s `softDeleteDuration` config setting.
- Fixed the “View all revisions” link on an event’s edit page returning a 404.
- Fixed tickets keeping their old price in Commerce after their ticket type’s price changed, which made catalog pricing rules and the `price` ticket query param use the old price.
- Fixed an error when adding tickets to a cart on a site that uses a non-primary Craft Commerce store, and tickets using the primary store’s catalog pricing on those sites.
- Fixed Craft Commerce catalog pricing rules that set the regular price (not a promotional price) having no effect on ticket prices. Existing rules that cover tickets, including rules with no product condition, now change ticket prices.
- Fixed saving a ticket type from a site whose Craft Commerce store uses a currency with a different number of decimals (such as JPY) rounding and changing its price for every store.
- Fixed Settings › Emails only listing the primary store’s Commerce emails on multi-store installs.
- Fixed event types’ per-site Default Status being ignored for new events, always showing as on, and being reset when the event type was saved. If an event type has Default Status off for a site, new events now start disabled on that site, so check this setting after updating.
- Fixed session titles only updating on the site the session was saved in, leaving other sites (and their ticket line item descriptions) with outdated dates.
- Fixed session titles showing times in the time zone of the user who last saved the session, rather than the system time zone.
- Fixed an error when creating an event from a site the event type isn’t enabled for.
- Fixed an error when adding a site while an event type wasn’t enabled for the primary site.
- Fixed an error when adding tickets to a cart, and when updating Events, on Craft Commerce 5.0–5.2.
- Fixed an error when adding a ticket to the cart after its event had been deleted.
- Fixed ticket updates staying queued forever when their event was deleted before the queue ran them, or when the update’s job was lost. Applying ticket updates again now queues a new update.
- Fixed tickets never being generated for event types that aren’t enabled for the primary site.
- Fixed sessions and ticket types that were changed while ticket updates were running being reported as up to date. The event now shows pending ticket updates afterwards, or queues another update when Apply Pending Ticket Updates is enabled.
- Fixed events reporting pending ticket updates after their ticket types were reordered.
- Fixed events reporting pending ticket updates after a draft that was started before the last ticket update was applied.
- Fixed the Ticket Status panel showing an earlier failed ticket update for new changes after a later update had succeeded.
- Fixed `one()`, `limit` and `offset` on ticket queries returning tickets out of session and ticket type order after sessions or ticket types were reordered.
- Fixed eager-loaded event tickets not following the session and ticket type order.
- Fixed `Session::getTickets()` and `TicketType::getTickets()` missing unavailable tickets after `getIsAvailable()` or `getAvailableTickets()` was called on the same session or ticket type.
- Fixed cached ticket listings for an event not updating when ticket updates created or disabled tickets.
- Fixed tickets staying disabled after restoring a session or ticket type if they were resaved while it was in the trash.
- Fixed capacity, allowed quantity and seats per ticket inputs saving non-integer text such as “1,000” or “unlimited” as a different number. They now show a validation error.
- Fixed ticket types accepting an Allowed Qty minimum greater than the maximum, or a negative limit, which made their tickets impossible to buy.
- Fixed an error when saving sessions, tickets or purchased tickets whose title format rendered more than 255 characters. Their titles are now cut to fit.
- Fixed purchased tickets losing their titles when the Purchased Ticket Title Format used properties such as `session`, `ticketType` or `reservationStatus`. Formats that can’t be rendered, including those using line item details or order details other than the reference, or that render to nothing, are now logged and the default title is used instead.
- Fixed Commerce’s order editor listing and searching tickets by an outdated title after their ticket type, session, event or Ticket Title Format changed. ([#182](https://github.com/verbb/events/issues/182))
- Fixed tickets not being found by their name or event when searching for them in the control panel. ([#202](https://github.com/verbb/events/issues/202))
- Fixed purchased tickets still being found by their old event, ticket or order in control panel searches after they were moved to another one.
- Fixed `resave/events-tickets` not applying the event type’s Ticket SKU Format to existing tickets.
- Fixed `resave/events-tickets` failing for tickets of events in the trash. These tickets are now skipped until their event is restored.
- Fixed `events/tickets/cleanup-orphaned` not finding tickets left behind when a session or ticket type was permanently deleted.
- Fixed `Ticket::getCpEditUrl()` always returning `null`. It now returns the ticket’s event edit URL, as in Events 2.
- Fixed monthly recurring sessions starting on the 29th, 30th or 31st, or on a fifth weekday, being created in the following month. Shorter months now use their last day or last weekday.
- Fixed “This and all future occurrences” skipping or wrongly moving occurrences when an occurrence was moved by a day or more.
- Fixed editing a recurring session for all, future or a range of occurrences not copying Capacity or All Day to the other sessions.
- Fixed “All occurrences” and the other occurrence ranges skipping disabled occurrences when editing or deleting recurring sessions.
- Fixed moving a recurring session’s occurrence across a daylight saving change shifting the other occurrences’ times by an hour.
- Fixed weekly and monthly recurring sessions ending an hour early or late when the first session spans a daylight saving change.
- Fixed sessions saved as new from a recurring session being moved or deleted with the original’s other occurrences.
- Fixed duplicated events’ recurring sessions sharing a series ID with the original event’s sessions.
- Fixed deleting sessions with a custom range not deleting selected one-off sessions.
- Fixed deleting several selected occurrences of a recurring session with “All occurrences” or “This and future” deleting each session many times over, which could make the request time out.
- Fixed a server error when creating a disabled recurring session with an invalid or missing “Recurring Ends” date.
- Fixed the End Date and Available To validation errors saying they must be before the start date, instead of after.
- Fixed session and ticket type queries throwing an error for the documented `'not 1'` and `['not', 1, 2]` values of `eventId`, `ownerId` and `primaryOwnerId`.
- Fixed session and ticket type queries returning every session or ticket type when `eventId`, `ownerId` or `primaryOwnerId` was an empty array. They now return nothing.
- Fixed paginated session, event, purchased ticket and ticket type listings repeating or skipping items when items shared the same sort value.
- Fixed ICS exports writing session times without a time zone, which showed them at the wrong time in calendars set to a different time zone. Times are now exported in UTC, so the Forced ICS Event Timezone setting only applies to custom exports that use `getIcsEvent()`.
- Fixed ICS exports using `craft\elements\db\ElementQuery` as the location or description when the chosen field was a relation or Addresses field. They now use the related elements’ titles or the address.
- Fixed ticket PDF template errors causing an error instead of the “An error occurred while generating this PDF.” fallback, and not being logged.
- Fixed GraphQL errors when using the `allDay` session argument, the `ticketTypeId` ticket argument, the `userId` purchased ticket argument, or the `firstName`, `lastName` and `email` purchased ticket fields.
- Fixed GraphQL errors when querying the `allDay` event field, `quantity` ticket field or `user` purchased ticket field.
- Fixed GraphQL queries for purchased tickets returning errors when the ticket’s event was in the trash.
- Fixed GraphQL purchased ticket types not including the ticket type field layout’s fields, so attendee details couldn’t be queried.
- Fixed the Events index Capacity column showing a total when one of the event’s ticket types had unlimited capacity.
- Fixed the Capacity column on the Events index leaving out disabled ticket types while the Remaining column counted them.
- Fixed tickets without a capacity limit showing a very large number for Capacity and Available in an event’s Tickets field.
- Fixed the MCP sales summary reporting more remaining seats for an event or session than its ticket types could sell.
- Fixed Cmd/Ctrl-clicking or middle-clicking the “New event” button on the Events index not opening a new tab.
- Fixed an error when accessing `eventType` on a purchased ticket.
- Fixed the `afterSaveEventType` event always reporting `isNew` as `false`.
- Fixed the Feed Me mapping screen for events causing an error when ticket types exist, and removed the date and ticket fields that Events 3 can’t import.
- Fixed Feed Me imports of other element types failing when they map a field with the handle `tickets`.
- Fixed Klaviyo Connect order events losing line item IDs, options and pricing details for tickets.
- Fixed SEOmatic’s SEO Preview not showing in the event edit sidebar.
- Fixed event draft autosaves saving every session of the event again after a session was added, duplicated or deleted, which could also put an unpublished event title into live session titles.
- Fixed tickets keeping an outdated price in Commerce from before their ticket type’s price changed. Updating corrects the stored prices and recalculates catalog pricing for those tickets once the queue has run, so their promotional and sale prices change to match the current price.
- Fixed event type tax and shipping categories not matching between environments when deployed with project config. Project config now stores each category’s handle beside its ID and applies by handle, falling back to the ID. Commit `config/project` after updating.
- Fixed ticket and purchased ticket queries returning every ticket when given an empty list, such as `eventId([])`. They now return nothing, like session and ticket type queries.
- Fixed ticket queries ignoring `orderBy`, `fixedOrder` and `inReverse`. Tickets still follow their session, then their ticket type, when no order is given, and the control panel sorts them with a new Session Order option.
- Fixed recurring sessions following the time zone of the person who created them, which moved occurrences by an hour or two around daylight saving. They now keep their time in the system time zone, or in the time zone chosen for the start date.
- Fixed all-day sessions and events exporting to calendars as timed events, and all-day session titles showing midnight times. Existing titles update when sessions are re-saved, for example with `php craft resave/events-sessions`.
- Fixed cancelling a checked-in purchased ticket clearing its check-in when a `beforeCheckOut` listener prevented the check-out.
- Fixed event drafts and previews not listing the tickets of the sessions and ticket types they share with the live event. They’re shown with their price, but can’t be purchased.
- Fixed event titles containing backslashes, commas or semicolons not being escaped in ICS exports.
- Fixed the Tickets, Purchased Tickets and Ticket Status panels disappearing while editing a draft of a published event. Drafts now show the live event’s panels, read-only.
- Fixed an error when the `ticketType` purchased ticket query param was given a ticket type ID.

### Deprecated
- Deprecated the `allDay` event, `quantity` ticket and `user` purchased ticket GraphQL fields, which always return `null`.

## 3.4.0 - 2026-12-02

### Added
- Added support for Craft’s MCP server (Craft 5.12+). AI clients can create, edit, delete and restore events and sessions, read ticket types, report ticket sales against capacity, look up purchased tickets and their attendees, and check tickets in or out, following Events’ permissions. Ticketing tools are available while Craft Commerce is enabled. ([Docs](https://verbb.io/craft-plugins/events/docs/v3/integrations/mcp))

### Fixed
- Fixed a low-severity information disclosure vulnerability.
- Fixed restoring a deleted event leaving its sessions and ticket types in the trash.
- Fixed an error when loading ticket types while Craft Commerce is disabled, which prevented deleting events that had ticket types.

## 3.3.1 - 2026-11-30

### Changed
- Mark 3.1.13 as a critical release in the changelog.

## 3.3.0 - 2026-11-29

### Added
- Added `verbb\events\services\PurchasedTickets::clearCountCaches()`, for code that changes purchased tickets directly in the database.

### Changed
- Event, session, ticket type, ticket and purchased ticket queries no longer keep results for the rest of the request. Their `count()` now returns the same value type as Craft’s own element queries.
- Improved the performance of event pages, ticket listings, purchased ticket lists and the Events index’s capacity columns. Ticket and purchased ticket queries now load their events, sessions, ticket types and tickets once for all results, rather than once per ticket.
- Improved the performance of ticket availability and capacity checks. Purchase counts are now loaded once for all tickets, sessions or events fetched together, and are refreshed whenever Events elements are saved, deleted or restored.
- Event queries no longer aggregate every session in the database unless they filter or sort by session dates.

### Fixed
- Fixed event, session, ticket type, ticket and purchased ticket queries returning results from an earlier query with a different limit, offset, order, condition or `asArray()` setting. ([#231](https://github.com/verbb/events/issues/231))
- Fixed Events queries returning stale results after a save, direct database update or rolled-back transaction in the same request, console command or queue worker. ([#231](https://github.com/verbb/events/issues/231))
- Fixed ticket syncing missing new sessions and ticket types when tickets were updated more than once in the same request or queue worker.

## 3.2.0 - 2026-11-24

### Added
- Added a setup checklist to the Events landing page on new installs, which shows until the first event is saved. It covers creating an event type and an event, then selling the first ticket. Sites updating Events don’t see it.

### Changed
- Settings › Emails now explains how to attach PDF tickets when Commerce has no emails yet.

## 3.1.21 - 2026-11-14

### Fixed
- Fixed an error when calling `craft.events.getTicketTypes()` or `craft.events.getEditableTicketTypes()`.
- Fixed an error when calling `craft.events.availableTickets()`.
- Fixed an error when calling `craft.events.getEditableEventTypes()` without a signed-in user.

### Deprecated
- Deprecated `craft.events.availableTickets()`. Use `event.availableTickets()` instead.

## 3.1.20 - 2026-11-05

### Fixed
- Fixed Events element indexes showing no results for non-admin users on single-site installs. ([#230](https://github.com/verbb/events/issues/230))

## 3.1.19 - 2026-11-01

### Fixed
- Fixed ticket orders incorrectly reporting that Commerce inventory had gone below zero. ([#229](https://github.com/verbb/events/issues/229))
- Fixed Events user permissions not being available on Craft Team and Enterprise editions.
- Fixed the “Delete session” action on a recurring session’s edit page not working.
- Fixed cancelling a checked-in purchased ticket checking it out, even when a `beforeCancel` event handler prevented the cancellation.
- Fixed deleting a purchased ticket via an Ajax request not returning a JSON response when the ticket couldn’t be deleted.
- Fixed ticket PDFs not using the template set by the `beforeRenderPdf` event.
- Fixed an error when logging a ticket PDF rendering error.
- Fixed an error when using the `owner` param on ticket type queries.
- Fixed an error when querying ticket types with the `eventId` criteria.
- Fixed an error when uninstalling the plugin.
- Fixed uninstalling the plugin not removing legacy ticket tables on sites upgraded from Events 2.
- Fixed an error when a second Commerce email was sent in the same request or queue job after ticket PDFs were attached.
- Fixed a database error when resolving events by `typeHandle/slug` reference tags.
- Fixed a database error when using the `isRecurring` session query param.
- Fixed a database error when filtering purchased tickets by the Ticket Type condition rule.
- Fixed ticket type quantity, promotable and seat settings being ignored on installs that use a database table prefix.

## 3.1.18 - 2026-10-22

### Changed
- Ticket `stock` now reports purchasable ticket quantities for multi-seat tickets. Use `remainingSeats` for seat counts.
- Orders whose event tickets cannot be allocated now retain an order notice for fulfillment review.
- Purchased ticket GraphQL `uid` and `title` fields, UID filtering and UID ordering now require the event type’s “View purchased ticket check-in identifiers and titles” schema permission in addition to existing read permissions.
- Purchased ticket GraphQL relations now return `null` when the related content is outside the schema’s permissions. Purchase history and counts remain available.
- Updated the frontend build toolchain to Vite 8.3.4.

### Fixed
- Fixed an SQL injection vulnerability.
- Fixed a moderate-severity authorization bypass vulnerability.
- Fixed a moderate-severity information disclosure vulnerability.
- Fixed an information disclosure vulnerability.
- Fixed an authorization bypass vulnerability.
- Fixed a low-severity authorization bypass vulnerability.
- Fixed a low-severity information disclosure vulnerability.
- Fixed a low-severity information disclosure vulnerability.
- Fixed a low-severity business logic vulnerability.
- Fixed saving and applying session changes in event drafts, including recurring sessions and localized content.

## 3.1.17 - 2026-10-17

### Fixed
- Fixed missing class references in ticket relationships, queries, GraphQL inputs and error handling.

## 3.1.16 - 2026-10-15

### Changed
- Updated Craft API usage to avoid deprecated calls.

## 3.1.15 - 2026-10-07

### Changed
- Require Verbb Base 3.0.20 or later so shared control-panel layouts use the current asset bundle namespace. ([verbb-base#3](https://github.com/verbb/verbb-base/issues/3))

## 3.1.14 - 2026-10-05

### Changed
- Updated the required version of `verbb/base` to 3.0.19.
- Replaced the CodeKit asset build with Vite and moved web assets to `src/web`.

### Fixed
- Fixed a high-severity authorization vulnerability affecting event type management.
- Fixed a moderate-severity denial-of-service vulnerability.
- Fixed a moderate-severity authorization vulnerability affecting session deletion.
- Fixed a moderate-severity information disclosure vulnerability affecting unpublished event data.
- Fixed a moderate-severity stored cross-site scripting vulnerability.
- Fixed a low-severity information disclosure vulnerability.
- Fixed a low-severity supply-chain vulnerability.
- Fixed a low-severity authorization vulnerability affecting GraphQL ticket queries.
- Fixed a low-severity authorization vulnerability affecting event creation and duplication.
- Fixed a low-severity authorization vulnerability affecting session creation.
- Fixed a low-severity authorization vulnerability affecting ticket type creation.

## 3.1.13 - 2026-09-30 [CRITICAL]

### Changed
- Route plugin settings through the plugin’s authorized settings controller.

### Fixed
- Fixed information disclosure vulnerabilities affecting purchased ticket access.
- Fixed a high-severity ticket check-in authorization vulnerability. ([GHSA-v9q8-ccpc-5cqp](https://github.com/verbb/events/security/advisories/GHSA-v9q8-ccpc-5cqp))
- Fixed a critical-severity information disclosure vulnerability.
- Fixed purchased ticket management actions not enforcing their registered permissions. ([GHSA-8xf8-hjjp-xx95](https://github.com/verbb/events/security/advisories/GHSA-8xf8-hjjp-xx95))
- Fixed session recurrence requests accepting properties outside each model’s validated attributes.

## 3.1.12 - 2026-09-23

### Changed
- Render session and ticket title and SKU formats in Twig sandbox.

### Fixed
- Fix saving one settings page resetting settings on the other pages.

## 3.1.11 - 2026-09-20

### Fixed
- Cancelled purchased tickets no longer count against a ticket type's capacity.

## 3.1.10 - 2026-09-14

### Changed
- Align documentation filenames with page titles and update internal links.
- Updated documentation for clearer, more consistent guidance.

## 3.1.9 - 2026-09-13

### Changed
- Normalize plugin settings.

## 3.1.8 - 2026-09-04

### Fixed
- Fix ticket type price of 0 rendering as blank in the control panel and failing validation on save. (#227)

## 3.1.7 - 2026-08-20

### Added
- Add support for `dompdf/dompdf` v3.

## 3.1.6 - 2026-07-27

### Added
- Add session-scoped ICS export via `Session::getIcsUrl()` / `Session::getIcsEvent()`, with optional `sessionId` on the `events/ics` action.

### Fixed
- Fix ICS description and location custom fields not being applied when building calendar events.
- Fix null ticket ID when counting purchased tickets during sync.
- Fix Craft 5 Event Type resave query criteria.

## 3.1.5 - 2026-07-15

### Added
- Add reservation system to Purchased Tickets for active/cancelled state.
- Add purchased ticket reservation statuses (`active`, `cancelled`) with cancellation metadata and CP cancel/restore actions.
- Add `./craft events/purchased-tickets/purge-trashed` console command to permanently delete trashed purchased tickets.
- Add settings to auto-cancel purchased tickets on order status changes and refunds, plus optional restore restrictions.
- Add GraphQL fields and filters for purchased ticket reservation status.
- Document cancelling purchased tickets and releasing event capacity.

### Changed
- Capacity counts now use active purchased ticket reservations instead of relying on element trash state.
- Existing trashed purchased tickets are migrated to cancelled reservations and restored from the element trash.

### Fixed
- Fix multisite resave queue progress exceeding 100% by using unique element criteria.
- Fix trashed purchased tickets still consuming event/session capacity and add purge command with order-status auto-trash.
- Fix event and session capacity still counting soft-deleted purchased tickets.
- Fix ticket purchasables being deletable when purchased tickets only exist in the trash.

## 3.1.4 - 2026-06-27

### Added
- Add `dompdf/dompdf:^3.0` support for PHP 8.5 compatibility.
- Add queued ticket updates with live CP progress panel and optional auto-apply setting.

## 3.1.3 - 2026-06-20

### Fixed
- Fix Ticket::getStatus() to return STATUS_DISABLED for disabled parent elements.
- Fix disabled tickets still reporting as available for purchase during checkout.
- Fix ticket type price field locale decimal separator handling in CP edit form.

## 3.1.2 - 2026-05-30

### Changed
- Tweak for session/event capacity trigger.
- Rename the event sidebar “Event Capacity” field to “Capacity” to better fit Craft’s meta layout.
- Clarify event, session and ticket type capacity behaviour in the control panel and docs.

### Fixed
- Fix ticket update sync to avoid duplicate generated tickets.
- Fix event capacity `0` being treated inconsistently in some capacity summary calculations.
- Fix an error with session-capacity checks.

## 3.1.1 - 2026-05-19

### Changed
- Bump `schemaVersion`.

## 3.1.0 - 2026-05-14

### Changed
- Now requires Craft `5.10.0+`.
- Bump `endroid/qr-code` to be compatible with Craft 5.10+.

## 3.0.22 - 2026-05-14

### Fixed
- Fix session-level capacity not saving correctly, and improve UI.

## 3.0.21 - 2026-05-10

### Fixed
- Fix Purchased Ticket customer-related columns.
- Fix purchased ticket relation backfill for Events 3 upgrades.

## 3.0.20 - 2026-05-03

### Fixed
- Fix an Events 2 to 3 migration error.

## 3.0.19 - 2026-04-29

### Added
- Add “Default Event Index Status” plugin setting.
- Add the ability to set capacity on sessions.

### Changed
- Improve `events_sessions.capacity` element query check to be more guarded.

### Fixed
- Fix an error with migration and ticket purchasable store propagation.

## 3.0.18 - 2026-04-11

### Added
- Add sync ticket handling to all Commerce stores for CP manual orders.
- Add Capacity, Purchased and Remaining columns to Events element index.

### Fixed
- Fix weekly recurrence day order so occurrence 0 matches session start.

## 3.0.17 - 2026-03-28

### Added
- Add support for Event Types to have “Generated Fields”.

## 3.0.16 - 2026-03-24

### Added
- Add `events/tickets/cleanup-orphaned` console command.

### Fixed
- Fix handling of event tickets for deleted/disabled events/sessions/ticket types.

## 3.0.15 - 2026-03-15

### Added
- Add `Ticket::getPromotionRelationSource()` for promotion category handling.

### Changed
- FIXED: Fix double quote issue on migration of events.

### Fixed
- Fix tickets not being propogated on multi-store installs.
- Fix an issue where legacy tickets could be added to new orders in the control panel.
- Fix an error where the base/price of a ticket wasn’t enforced correctly.
- Fix an error where ticket shipping/tax categories didn’t always resolve.

## 3.0.14 - 2026-03-03

### Fixed
- Fix an error when sorting events by start/end date for paginated requests.
- Fix incorrect error format for the downloads/pdf controller when an order cannot be found.

## 3.0.13 - 2026-02-13

### Changed
- Tickets now make use of the parent session, ticket type, or event’s enabled state to infer their own enabled state.

## 3.0.12 - 2026-01-23

### Fixed
- Fix Purchased Ticket title’s not including disabled or non-live status elements.

## 3.0.11 - 2026-01-13

### Changed
- Editing a Purchased Ticket from the control panel no longer allows for event/session/ticket type changes - instead change the ticket.

### Fixed
- Fix an issue when changing the Ticket value of a Purchased Ticket.

## 3.0.10 - 2025-11-06

### Added
- Add `Ticket::getPromotionRelationSource()` for promotion category handling.

### Changed
- Update English translations.

### Fixed
- Fixed a Mutex exception that could occur in certain scenarios when retrieving a cart.

## 3.0.9 - 2025-08-13

### Added
- Add the ability to set ticket type capacity to unlimited.

### Fixed
- Fix lack of supported site handling for a sessions and ticket types.
- Fix an error when creating sessions.

## 3.0.8 - 2025-07-18

### Added
- Add Start/End Date columns as sortable to Events element index.
- Add `Session::getIsAvailable()`, `Session::getAvailableTickets()`, `TicketType::getIsAvailable()`, `TicketType::getAvailableTickets()`.
- Add `craft.events.sessions()`.

### Changed
- Update English translations.
- Improve element query performance for events/sessions/tickets/etc with cached element queries.
- Improve performance when querying ticket quantity/stock.

### Fixed
- Fix lack of supported site handling for an event.
- Fix an error when creating new Event Types.
- Fix an error for `craft.events.isTicket()` for some line item types.
- Fix `Event::getIsAvailable()` type check.
- Fix generating an ICS for an event.
- Fix missing `Event::getIcsUrl()`.
- Fix an error when querying tickets by their event.

## 3.0.7 - 2025-05-01

### Added
- Add Shipping and Tax Category support for Event Types

### Changed
- Tickets are now ordered by their Ticket Type and Session order.
- Update GraphQL resolvers to use `ElementCollection` correctly.

### Fixed
- Fix PDF handling for Craft Cloud.
- Fix an error when sorting Ticket Types in their element tables.
- Fix an error when upgrading to Craft 5 and the `m250315_131608_unlimited_authors` Craft migration.
- Fix an SQL error.

## 3.0.6 - 2025-03-05

### Changed
- Use `allTicketTypes` as the attribute that manages ticket types on events.
- Use `allSessions` as the attribute that manages sessions on events.
- Improve event session and ticket type query performance.
- Override the ownerType to speed up nested element trait lookup.

### Fixed
- Fix routing error when visiting the top-level Events page.
- Fix references to `availableCapacity` and `capacity` for GraphQL queries for `events` and `sessions`.
- Fix a query performance degradation bug for sessions and ticket types.
- Fix a PHP error when eager loading a session or ticket type’s owner.
- Fix a PHP error for invalid owners of sessions and ticket types.

## 3.0.5 - 2025-02-02

### Fixed
- Fix tickets being marked as shippable, and not respecting the `ticketsShippable` config setting.
- Fix an error with Postgres when querying events.
- Fix Purchased Tickets element table not escaping some values correctly.
- Fix an issue where querying events by `startDate` or `endDate` wouldn’t work correctly in some scenarios.
- Fix Post and Expiry Date values not saving correctly for Events.

## 3.0.4 - 2024-12-27

### Fixed
- Fix Ticket generation when Events, Sessions or Ticket Types were disabled.
- Fix some misc typos and dependency issues.
- Fix an error when downloading event PDFs.
- Fix Session and Ticket Type custom fields not working for indexes.
- Fix stock availability checks. (thanks @kennethormandy).

## 3.0.3 - 2024-11-19

### Changed
- Update element translations for display names.

### Fixed
- Fix an error for installs that use a database prefix.
- Fix an error when handling order-creation with legacy ticket purchasables.
- Fix incorrect checks for some Ticket Type properties, not saving correctly.
- Fix default “Seats Per Ticket” value for Ticket Types.
- Fix some translation strings.
- Fix an error when sorting events via `startDate` or `endDate`.
- Fix ordering by “Is Occurrence” for Sessions.
- Fix an error when editing the settings of the Purchased Tickets field.
- Fix “Purchased Tickets” index title not translatable.
- Fix email link, referring to the Commerce email in the control panel.
- Fix a migration error for sessions and ticket types.

## 3.0.2 - 2024-11-13

### Added
- Add error handling for when being unable to check in or check out Purchased Ticket.
- Add before/after check-in/check-out events for Purchased Tickets.

### Fixed
- Fix compatibility with `nystudio107/craft-seomatic` 5.1.6+.

## 3.0.1 - 2024-11-13

### Fixed
- Fix an Events 2 migration error for sessions and ticket types.
- Fix Ticket pricing not updating when changing Ticket Type.

## 3.0.0 - 2024-10-31

> {warning} This release introduces Sessions and re-purposed Ticket Types. As such, it's a major architectural change to how you structure events, which should be largely intuitive. All your existing events and tickets will be migrated. Read through the changes [here](https://github.com/verbb/events/blob/craft-5/docs/get-started/upgrading-from-v2.md).

### Added
- Add Sessions inside events to manage multiple dates per Event.
- Add recurring Sessions to handle your recurring Events. Pick from Once, Daily, Weekly and Monthly.
- Add GraphQL support.
- Add the ability to register your own recurring frequency logic.
- Add helper to events for checking when to automatically generate new Tickets when Sessions or Ticket Types have changed.
- Add the ability when editing a Session to pick how to update it (just the occurrence, all, future, etc).
- Add the ability when deleting a Session to pick how to handle it (just the occurrence, all, future, etc).
- Add Ticket and Purchased Ticket element index tables as custom fields, if you want to attach them to various element screens.
- Add the ability to set a default time for sessions.
- Add allowed quantity to tickets types to control the minimum or maximum number of tickets to be purchased.
- Add download button to purchased ticket interface.
- Add the ability to attach ticket PDFs to Commerce emails.
- Add the ability to set the timezone on start/end dates for sessions.
- Add Events element conditions.
- Add Purchased Ticket element conditions.
- Add Promotable field to Ticket Types to control whether tickets should be promotable.
- Add the ability to set a “Seats per Ticket” setting for tickets.
- Add `Purchased` and `Available` columns for Ticket elements.

### Changed
- Now requires PHP `8.2.0+`.
- Now requires Craft `5.0.0+`.
- Events now no longer house the start/end dates for an event. These are managed in a Session.
- Ticket Types are now defined in your Event, and have been re-puposed to be more powerful. This replaces what was Tickets in Events 2.x, and is where you define your pricing and capacity.
- Tickets are now automatically generated for every event, based on the Event Sessions and Ticket Types. Previously, you defined the tickets themselves.
- Tickets and Ticket Types from Events 2.x have been archived as legacy elements. These are re-created in Events 3.x in their new format.
- Event capacity is now optional. It can now be used to override the automatically calculated capacity based off Ticket Types.
- Ticket Type capacity is now required.
- Checking in a ticket now shows a prompt to check in, rather than automatically checking in a user.
- Updated the look and content of the check in template.
- Revamp permissions, include event/session/ticket type view/create/edit/delete permissions.
- Event element cards now show the event type and start/end date/times of events
- Deleting a Ticket element is now prevented if any purchased tickets exist.

## 2.0.13 - 2026-08-20

### Added
- Add support for `dompdf/dompdf` v3.

## 2.0.12 - 2026-01-23

### Fixed
- Fixed a Mutex exception that could occur in certain scenarios when retrieving a cart.

## 2.0.11 - 2025-09-02

### Added
- Add `Ticket::getPromotionRelationSource()` for promotion category handling.

## 2.0.10 - 2025-07-18

### Changed
- Update English translations.

## 2.0.9 - 2025-05-01

### Fixed
- Fix PDF handling for Craft Cloud.

## 2.0.8 - 2025-02-02

### Fixed
- Allow capacity to be set to null.
- Fix an issue where event ticket types couldn’t be removed.
- Fix an issue where Ticket Types with a Matrix field couldn’t using the Matrix block settings.

## 2.0.7 - 2024-11-13

### Fixed
- Fix compatibility with `nystudio107/craft-seomatic` 4.1.6+.

## 2.0.6 - 2024-07-21

### Added
- Add error handling for when being unable to check in or check out Purchased Ticket.
- Add before/after check-in/check-out events for Purchased Tickets.

### Changed
- Update English translations.

### Fixed
- Fix some validation errors when saving events.
- Fix an error when saving events where ticket SKUs were being re-generated.
- Fix an error importing tickets with Feed Me, and only specifying defaults.
- Fix an error when saving a new site.
- Fix an error when creating new events for the non-default site.
- Fix events always being re-saved when updating a site or force-applying project config.

## 2.0.5 - 2024-03-04

### Fixed
- Fix order of operations when uninstalling the plugin.

## 2.0.4 - 2024-01-30

### Added
- PDFs now support using the current site’s locale language and formatting.

### Fixed
- Fix an error when viewing purchased tickets.
- Fix type for `Ticket::availableQuantity()`.

## 2.0.3 - 2024-01-12

### Added
- Add `Ticket::getShippingCategory()`, `Ticket::getTaxCategory()`, `TicketType::getShippingCategory()` and `TicketType::getTaxCategory()`.
- Add `setType()` for tickets.

### Changed
- Rename `Share` button to `View` when editing an event in the control panel.

### Fixed
- Fix duplicated events not duplicating their tickets.
- Fix incorrect edit link for events.
- Fix an error when requesting PDF tickets when no order was specified.
- Fix a Ticket’s Ticket Type not loading the correct site according to the Ticket’s own site.
- Fix when editing an event - tickets weren’t loaded for the correct site.
- Fix lack of proper multi-site support when editing events.
- Fix ticket capacity checks not working for multiple ticket types in cart.
- Fix incorrectly checking for ticket quantity when using unique ticket line items.
- Fix being unable to set ticket quantity to `null`.

## 2.0.2 - 2023-11-14

### Changed
- Allow event types to customise the Title attribute in field layouts.
- Allow event types to use UI elements in their field layout.

## 2.0.1 - 2023-10-25

### Fixed
- Implement `Element::trackChanges()` for Blitz compatibility.

## 2.0.0 - 2023-10-08

### Added
- Add missing English Translations.
- Add resave console command for elements.
- Add checks for registering events for performance.
- Add `archiveTableIfExists()` to install migration.

### Changed
- Now requires PHP `^8.0.2`.
- Now requires Craft `^4.0.0`.
- Now requires Craft Commerce `^4.0.0`.
- Update `endroid/qr-code:^4.0.0` dependancy.
- Use `defineRules()` instead of `rules()` to allow validation overrides properly.
- Update `Endroid\QrCode` code for new `endroid/qr-code` package version.
- Only admins are now allowed to access plugin settings.
- Memoize all services for performance.
- Rename record classes.
- Rename base plugin methods.
- `jsvrcek/ics` dependency updated for php 8.0 support.
- Now requires Events `1.4.20` in order to update from Craft 3.

### Fixed
- Fix an error for Feed Me when no event type is set.
- Update PDF rendering to use correct events.
- Fix expired events still showing their front-end templates.
- Fix type for `customer()` purchased ticket element query.
- Fix Customer changeover to User.
- Fix errors when saving events with invalid tickets.
- Fix Customer changeover to User (Commerce change).
- Fix an error when editing an event with validation errors.
- Fix an error when editing an event.
- Fix an error when creating an event with empty ticket quantities.
- Fix an error when deleting an event type.
- Fix being unable to manage Events and Purchased tickets in the control panel due to Craft 4.3.2 changes.
- Fix an error when creating an event with an empty capacity.
- Fix an error running `resave` console commands.
- Fix querying events by type not working correctly for multiple ticket types.
- Fix querying purchased tickets by event type not working correctly for multiple ticket types.
- Fix an error when uninstalling.
- Fix being unable to view purchased ticket in the control panel.
- Fix an incompatibility with SEOmatic.
- Fix welcome screen icon alignment.
- Fix `project-config/rebuild` support.
- Fix Feed Me support.
- Fix an error when uninstalling.
- Fix an error with Craft 4.
- Fix an error with Commerce.
- Fix deprecations.

### Removed
- Removed `Ticket::getPurchasedTicketsForLineItem`.
- Update `minVersionRequired`.
- Remove unneeded migrations.

## 1.4.27 - 2024-04-07

### Fixed
- Fix some validation errors when saving events
- Fix an error when saving events where ticket SKUs were being re-generated..
- Fix an issue when creating new sites and not propagating event types correctly.

## 1.4.26 - 2023-10-08

### Fixed
- Fix an issue when creating new sites and not propagating event types correctly.

## 1.4.25 - 2023-05-27

### Added
- Add resave commands for events.

## 1.4.24 - 2022-12-25

### Added
- Add error state to the Date/Time tab if a field has errors. (thanks @anchovy).

### Fixed
- Fix an error when saving an event with un-selected ticket type for a ticket.

## 1.4.23 - 2022-09-25

### Added
- Add validation to event ticket available from/to in relation to each other and the event end datetime.
- Add validation for events when setting the start date to be later than the end date.
- Add tabs for events not working correctly in the control panel.

### Fixed
- Fix a validation error with ticket pricing in the control panel.
- Fix an issue when checkin/uncheckin for purchased tickets wasn’t working.
- Fix a potential issue when generating QR codes.

## 1.4.22 - 2022-08-25

### Fixed
- Fix querying events by type not working correctly for multiple ticket types.
- Fix querying purchased tickets by event type not working correctly for multiple ticket types.

## 1.4.21 - 2022-06-28

### Changed
- `jsvrcek/ics` dependency updated for php 8.0 support.

### Fixed
- Fix PDF generation URLs not being correct in headless environments.

## 1.4.20 - 2021-10-30

### Fixed
- Fix an error with querying customer tickets with `sql_mode=only_full_group_by`.

## 1.4.19.2 - 2021-10-12

### Fixed
- Fix an error being thrown when SEOmatic wasn't installed.

## 1.4.19.1 - 2021-10-05

### Fixed
- Fix an error when saving a Event type and the SEOmatic integration.

## 1.4.19 - 2021-10-01

### Added
- Add support for SEOmatic.

### Changed
- Update "Ticket PDF Template" plugin setting field to auto-suggest templates.
- Update "Check-in Template" plugin setting field to auto-suggest templates.

### Fixed
- Fix check-in URL shortcut in control panel (when editing a purchased ticket) not being correct.
- Fix redirecting back to the purchased ticket index when checking/unchecking in from the control panel.

## 1.4.18 - 2021-09-02

### Added
- Add `ticketsShippable` plugin setting.
- Add `craft.events.ticketTypes()`.
- Add order email to "Customer" column for purchased tickets, when ordered by a guest.
- Allow custom fields to be saved when calling `events/purchased-tickets/checkin`.
- Allow `checkedIn` and `checkedIn` attributes to be saved when calling `events/purchased-tickets/save`.

### Fixed
- Fix customer email column.

## 1.4.17 - 2021-07-08

### Added
- Add “Require User Login” plugin setting for checking-in tickets.
- Add “Check-in tickets” user permission.

### Fixed
- Fix an error when generating PDFs and custom fonts, where the temporary folder isn’t writable (or created).
- Fix an error when viewing purchased tickets index where users may not have a first/last name.

## 1.4.16 - 2021-06-04

### Fixed
- Fix an error with purchased tickets when no field layout was set.
- Fix an error when generating an ICS link and setting the location.

## 1.4.15 - 2021-01-15

### Added
- Add `events.edit.details` hook to the edit event page. (thanks @joshangell).
- Add `events.edit.actionbutton` hook to event edit page. (thanks @joshangell).
- Add `ticketType` and `ticketTypeId` query params to Purchase Ticket elements.
- Add `pluralDisplayName` to Event, Purchased Ticket, Ticket and Ticket Type elements.
- Add duplicate element action for Purchased Ticket elements.
- Add duplicate element action for Event elements.
- Add `ticketType` and `ticketTypeId` query params to Purchase Ticket element queries.

## 1.4.14 - 2020-08-20

### Fixed
- Fix migration error for older installs where event types had not re-saved to populate ICS settings.

## 1.4.13 - 2020-08-15

### Fixed
- Fix migration error in Postgres.

## 1.4.12 - 2020-06-17

### Fixed
- Allow `ticketTypes` to be edited with `allowAdminChanges` set to false.

## 1.4.11 - 2020-05-14

### Fixed
- Fix tickets not being site-aware.
- Fix potential error for purchased tickets with no ticket.

## 1.4.10 - 2020-05-10

### Fixed
- Fix saving event content in the incorrect site.

## 1.4.9 - 2020-05-05

### Fixed
- Fix checkin controller redirecting incorrectly.
- Fix site dropdown redirecting incorrectly for events.

## 1.4.8 - 2020-04-28

### Fixed
- Fix typo for Feed Me mapping.

## 1.4.7 - 2020-04-16

### Fixed
- Fix logging error `Call to undefined method setFileLogging()`.

## 1.4.6 - 2020-04-15

### Changed
- File logging now checks if the overall Craft app uses file logging.
- Log files now only include `GET` and `POST` additional variables.

## 1.4.5 - 2020-04-14

### Added
- Add Feed Me support for importing events.
- Add ICS support. See [docs](https://verbb.io/craft-plugins/events/docs/template-guides/ics-exporting).

### Fixed
- Only allow editing of event/ticket types if editable.
- Ensure plugin project config is removed when uninstalling.

## 1.4.4 - 2020-03-16

### Fixed
- Allows getting the ticket download via the purchasedTicket id. (thanks @samuelbirch).
- Use existing `ticketSku` if not passed when saving purchasedTicket. (thanks @samuelbirch).
- Fix error in `purchasedTicket->getTicketType()`. (thanks @samuelbirch).

## 1.4.3 - 2020-03-06

### Fixed
- When generating purchased tickets use serialized field values so that elements etc get regenerated. (thanks @joshangell).
- Fix incorrect error from failed ticket validation.

## 1.4.2 - 2020-02-28

### Changed
- Updated ticket element sources to match that of purchased tickets. (thanks @samuelbirch).

### Fixed
- Fix fatal migration error.
- Fix saving of custom fields for a purchased ticket. (thanks @samuelbirch).

## 1.4.1 - 2020-02-26

### Fixed
- Fix purchased ticket custom fields in element index.

## 1.4.0 - 2020-02-25

### Added 
- Add un-checkin function for purchased tickets. (thanks @samuelbirch).
- Add custom fields to purchased tickets (inherited from the ticket's type). (thanks @samuelbirch).
- Add controller action for manual purchased ticket checkin or un-checkin. (thanks @samuelbirch).
- Add checkin/un-checkin button on the purchased ticket detail page. (thanks @samuelbirch).
- Add checkin action to the purchased ticket index page. (thanks @samuelbirch).
- Upon checkout completion, if a line item option matches the handle of a custom field on a purchased ticket, it'll now push that value onto the custom field. This means you won't have to dive through line item options from now on, instead accessing that info on a purchased ticket element.
- Add customer email and name to purchased ticket element index table, for viewing event attendees.

### Changed
- Update ticket `availableCapacity` to return the events availableCapacity if not quantity is not set. (thanks @samuelbirch).
- Tickets are un-editable by default. (thanks @samuelbirch).
- Purchased tickets are now grouped by their event type in the control panel. (thanks @samuelbirch).

### Fixed
- Fix some translations in the CP not being to the Events plugin's scope.
- Fix minor style issue for meta sidebar for purchased tickets

## 1.3.2 - 2020-02-02

### Fixed
- Fix potential errors when no event or ticket exists anymore for a purchased ticket

## 1.3.1 - 2020-01-30

### Fixed
- Fix check-in error when no ticket is found.

## 1.3.0 - 2020-01-29

### Added
- Craft 3.4 compatibility.
- Commerce 3.0 compatibility.

## 1.2.1 - 2020-01-18

### Added
- Add `customer` query param to `craft.events.purchasedTickets()`.
- Add `customer` query param to `craft.events.tickets()`.
- Add `customer` query param to `craft.events.events()`.
- Add `craft.events.hasTicket(order)`.
- Add Event name, Ticket name, or Order reference to list of searchable attributes for purchased ticket elements.

## 1.2.0 - 2020-01-07

### Added
- Add purchased tickets screen to CP, showing individual tickets and purchases.
- Purchased tickets are now elements! Edit and delete purchased tickets is supported.
- Show purchased tickets in the CP with their quantity, and a summary table below the ticket definitions.

### Changed
- Improve ticket-type custom field display. Now, whenever a ticket type is selected, all ticket type fields are shown, rather than having to save and reload the event.

### Fixed
- Cleanup purchasable options.
- Fix event types permission.
- Fix available ticket quantity checks.

## 1.1.7.1 - 2019-12-02

### Fixed
- Fixed typo. (thanks @samuelbirch).

## 1.1.7 - 2019-12-02

### Added
- Add `cp.events.event.edit.details` template hook. (thanks @samuelbirch).
- Add better warning when Commerce isn’t installed.
- Add `hasTickets` to event types.
- Add confirm when deleting an events’ ticket type.

### Changed
- No longer override Total Capacity field when changing ticket type quantity.
- Provide better handling for either event capacity or ticket quantity not being set.
- Do not include custom fields in ticket snapshot.

### Fixed
- Fix ticket type permissions.
- Fix ticket check-in not working.
- Fix error thrown in `isTicket`.

## 1.1.6 - 2019-09-03

### Added
- Add Check-in template and nicer default template instead of JSON.

### Fixed
- Fix error when running live preview on an event.

## 1.1.5 - 2019-08-09

### Fixed 
- Fix incorrect available ticket calculation when adding to cart (again).

## 1.1.4 - 2019-08-08

### Fixed 
- Fixed sharing preview not working correctly for anonymous requests.
- Fix capacity database column set incorrectly, in some cases (upgrading from older plugin versions).
- Fix lack of total event capacity checks when adding to cart.
- Fix `isAvailable` checks on event and ticket incorrectly reporting what’s available.
- Fix incorrect available ticket calculation when adding to cart.

## 1.1.3 - 2019-07-28

### Fixed
- Fix `craft.events.events()` not including currently-on events.

## 1.1.2 - 2019-07-25

### Added
- Add support for Klaviyo Connect plugin.

### Fixed
- Fix error when trying to save an event after validation failed.
- Fix deleting ticket type not deleting associated tickets.
- Fix error with empty tickets for an event.
- Allow Commerce 3 to work.
- Fix invalid element type class being registered for events.
- Fix error with project config rebuild. (thanks @ttempleton).
- Fix incorrectly reporting tickets as unavailable.
- Fix being unable to delete tickets from event.

## 1.1.1 - 2019-05-17

### Fixed
- Fix error thrown when creating new tickets for event.
- Show an error settings icon when saving an event with required ticket type fields not set.

## 1.1.0 - 2019-05-12

### Added
- Add Title Format to event types.

### Changed
- When calling `craft.events.events()` in your templates, it will now only show events with a start date after today.
- Change default sort to be the startDate ascending (oldest first).
- Tickets are now not required when saving an event.

### Fixed
- Fix incorrect editable event types being returned.
- Fix error occurring in an events field modal.
- Add missing `startDate` and `endDate` query params.
- Ensure tickets have a title value.

## 1.0.2.1 - 2019-04-30

### Fixed
- Fix incorrect casing of `events.js`. (thanks @johnnynotsolucky).

## 1.0.2 - 2019-04-30

### Changed
- Quantity for tickets is no longer required.

### Fixed
- Fix deprecation error. 
- Fix filtering events by event type.
- Fix errors when trying to view tickets in an element select interface.
- Fix being unable to add new events in some instances.

## 1.0.1 - 2019-04-24

### Fixed
- Ensure Commerce 2.1 is required.
- Update `endroid/qrcode` to `endroid/qr-code`.
- Fixed some issues during install.

## 1.0.0 - 2019-04-23

### Added
- Craft 3 version.

## 0.1.1 - 2018-07-31

### Fixed
- Ensure cart-adding supports notes and options.
- Switch events to be output ascending by default.
- Fix incorrect references for PDF config files.
- Fix displaying price incorrectly for some locales.

## 0.1.0 - 2018-02-09

### Added
- Initial beta release.
