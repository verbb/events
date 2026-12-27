# Sessions
Events often take place over multiple times or locations, and that’s where **Sessions** come in. A session represents a single instance of the event happening at a specific time and place. It's in the session where you define the start and end date/times for your gathering, rather than on the event element itself.

For example, if you’re hosting a three-day conference, each day could be a separate session. Or, if you have multiple performances of a play, each performance would be a different session.

::: tip
A session’s title is automatically generated based on your Event Type’s **Session Title Format** setting.
:::

## Dates
Every session requires a **Start Date** and **End Date**. These dates control when the session begins and ends. They’re separate from the event itself, allowing you to define multiple occurrences under one event. For example, each session of a multi-day event will have its own specific dates.

If your session doesn’t need specific start and end times, and is simply running all day, you can enable the **All Day** option. When this is checked, the start and end times are removed, and the session is considered an all-day event.

An all-day session’s default title shows its dates without times, and its ICS file adds it to calendars as an all-day event from its start date to its end date. The dates are those in the system time zone, as with session titles.

This is useful for events that span an entire day without specific time slots, such as open festivals or exhibitions.

## Capacity
A session can have its own capacity limit. Session capacity is shared across all ticket types for that session, which is useful when each course date, workshop, performance, or occurrence has a fixed number of available seats.

Leave session capacity blank to let the generated tickets use ticket type capacity only, unless the event also has an event-wide capacity. See [Capacity](docs:feature-tour/capacity) for how ticket type, session, and event limits are combined.

## Frequency
Sessions can also occur on a recurring basis, which is where the **Frequency** setting comes into play. It's only available when you first create a session!

You can set a session to happen:
- Once
- Daily
- Weekly
- Monthly

These recurrence rules define how the session repeats over time, allowing you to easily manage events that happen more than once. Based on your selected frequency, individual sessions are automatically generated to match your recurrence settings.

Every occurrence starts and ends at the same time of day as the first session in the system time zone, set under **Settings → General → Time Zone**. Occurrences stay at that local time across daylight saving changes, even when the person creating them has a different time zone in their account preferences. If the start date in the session field layout has **Show Time Zone** turned on and a different time zone is picked there, occurrences follow that time zone instead.

::: tip
You can even register custom recurrence rules to extend this functionality.
:::

### Daily
The Daily option allows you to repeat a session every few days, giving you control over how many days apart each occurrence should be.

- **Repeat every X days**: Define how many days should pass between each session. For example, setting this to “2” will schedule the session every second day.
- **End on a specific date**: You can specify an exact end date for the recurring sessions.
- **End after a certain number of occurrences**: Alternatively, you can specify how many times the session should repeat (e.g., repeat 10 times).

### Weekly
The Weekly option provides flexibility for sessions that repeat on specific days of the week. You can control how many weeks to skip between occurrences and which days of the week the session should take place.

- **Repeat every X weeks**: Define how many weeks apart each occurrence is. For example, setting this to “2” will repeat the session every two weeks.
- **Choose specific days of the week**: Pick one or more days of the week for the session to occur. For instance, you might want a session every Monday and Wednesday. Note that you are required to pick the same day of the week the **Start Date** falls on.
- **End on a specific date**: Specify an end date for the recurring session.
- **End after a certain number of occurrences**: Specify how many total occurrences you want.

### Monthly
The Monthly option is perfect for events that repeat on a monthly basis. You can choose how many months to skip between occurrences, and whether the session should occur on a specific date or a specific weekday within the month.

- **Repeat every X months**: Define how many months should pass between occurrences. For example, setting this to “1” will repeat the session every month.
- **Choose a specific day of the month**: You can pick an exact day of the month for the session to occur (e.g., the 15th of each month).
- **Choose an ordinal weekday**: Alternatively, you can set the session to repeat on the first, second, third, etc., occurrence of a specific weekday in the month (e.g., the second Friday of each month).
- **End on a specific date**: You can specify an end date for the recurrence.
- **End after a certain number of occurrences**: Define how many total occurrences you want.

## Managing Recurring Sessions
When managing a recurring session, you may need to make changes that affect one or more occurrences. In a draft of a published event, or while the event has unsaved changes, its existing sessions can only be edited one at a time. Saving one changes the live event straight away, as saving an existing ticket type does. Sessions and ticket types you add or delete wait for the draft.

The plugin allows you to control which instances are updated or deleted when you make changes:

- **This occurrence**: Changes only apply to the current session you’re editing.
- **All occurrences**: Changes apply to all sessions in the series.
- **This and all future occurrences**: Changes apply to the session you’re editing and all future sessions in the series.
- **Custom range**: Apply changes to a specific range of sessions in the series.

When you change the dates of several occurrences, the others keep their time of day in the system time zone across daylight saving changes, as they do when they’re created. The session you’re editing is saved at the date and time you enter, unless you choose a custom range that doesn’t include it.

This ensures you can fine-tune your recurring events without impacting sessions you don’t want to change, and without the hassle of editing sessions one-by-one.

Some content always stays with its own session, so a change to it has to be made on each occurrence:

- **Matrix, Addresses and Content Block fields**: Changes only apply to the session you’re editing, and the other occurrences keep their own content.
- **CKEditor fields with entries in them**: Text is only copied when neither session has entries in it. Otherwise, each session keeps its own text.

## Deleting Sessions
A session with purchased tickets can’t be deleted on its own, because its purchased tickets would lose their session and ticket. This includes disabled and cancelled purchased tickets, but not ones in the trash. While a session is in the trash, its active purchased tickets can’t be restored from the trash, and its cancelled ones can’t be made active with **Restore tickets**, so restore the session first. The message says how many purchased tickets the session has. When you delete a range of recurring sessions, the ones without purchased tickets are still deleted.

Reverting an event to an earlier revision keeps any session added since that has purchased tickets. Deleting the whole event deletes its sessions too, and restoring the event brings them back.
