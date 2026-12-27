# Event Types

An Event Type defines the settings and field layouts shared by a kind of event. For example, a Workshops type can provide fields for an instructor and required materials, while a Concerts type can provide an artist lineup. Each event uses one of these types.

The type also defines the layouts for its sessions and ticket types. This lets you decide which information editors should supply at each level: the workshop description belongs to the event, its date belongs to a session, and the admission price belongs to a ticket type. [Creating Your First Event](docs:get-started/creating-your-first-event) shows how these parts produce a ticket someone can purchase.

## Event Fields
You can define what sort of fields should be available to your events.

Mandatory fields are:
- Title
- Sessions
- Ticket Types

## Session Fields
You can define what sort of fields should be available to your sessions.

Mandatory fields are:
- Start Date
- End Date
- All Day
- Frequency

## Ticket Type Fields
You can define what sort of fields should be available to your ticket types.

Mandatory fields are:
- Title
- Price
- Capacity

## Moving an Event Type to Another Site
On a multi-site install, an event type’s **Site Settings** decide which sites its events are on. To move them from one site to another, turn the new site on before you turn the old one off:

1. Publish or apply any drafts of its events, as drafts aren’t copied to the new site.
2. Turn on the new site and leave its **Default Status** on, or the events will be disabled there. Save the event type and wait for Craft’s queue to finish, which copies the events, sessions and ticket types to the new site.
3. Check that the events are on the new site and enabled or disabled as you expect, then turn off the old site and save. Once the queue finishes, the events and their content are removed from the old site.

If you change both sites in one save, there’s nothing on the new site to keep, so the new site is empty and the events stay on the old one, where their pages can’t be found. To fix that, turn the old site back on as well, save and let the queue finish, then turn the old site off again.

Changes that are deployed together through project config count as one save, even if you made them separately. Deploy the new site first, let the queue finish on the site you’re deploying to, then deploy the change that turns off the old one.

## Deleting an Event Type
Deleting an event type also deletes all of its events, and neither can be restored.

An event type with purchased tickets can’t be deleted from **Events → Event Types**, because its purchased tickets would lose their event, session and ticket details. This includes cancelled purchased tickets, and purchased tickets for events that have been [permanently deleted](docs:feature-tour/events#deleting-events). Those are listed under **All purchased tickets** without an event. Ones whose event was permanently deleted before Events kept track of this might not be counted.

Removing an event type from project config isn’t checked in the same way. If you deploy event types with project config, make sure the event type has no purchased tickets on the site you’re deploying to before you remove it.
