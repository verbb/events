# ICS Exporting
Events has support for ICS files for single events, entire event types, or for [Event Queries](docs:getting-elements/event-queries). It can also generate the ICS content in its raw fashion, allowing linking directly to the feed, or complete customisation in templates.

For each Event Type, you can define some additional properties for the ICS feeds:

**Forced ICS Event Timezone**
Choose the time zone for the dates on the calendar events returned by `event.getIcsEvent()` and `session.getIcsEvent()`, for when you build your own ICS export. It doesn’t change the ICS files and feeds that Events generates, which always use UTC so that calendars show each session at the right time wherever the reader is.

**ICS Description Field**
Set the field to be used for event description when exporting ICS file.

**ICS Location Field**
Set the field to be used for event location when exporting ICS file.

For relation fields, such as an Entries field for a venue, the export uses the titles of the related elements. For an Addresses field, it uses each address’s lines.

## Single Event
Use `{{ event.getIcsUrl() }}` to generate the URL for a single event, as an ICS file. Use this URL to either download ICS files on-demand, or subscribing to them. See [Event](docs:reference/event).

For multi-session events, this spans the earliest session start through the latest session end. Prefer a session-scoped export when an attendee has booked a specific session. An event whose sessions are all all-day exports as an all-day entry, from its first session’s date to its last one’s. An event with both all-day and timed sessions exports as a timed entry, which includes the whole last day of its all-day sessions.

## Single Session
Use `{{ session.getIcsUrl() }}` to generate the URL for a single session, as an ICS file. `DTSTART`/`DTEND` use that session’s dates. See [Session](docs:reference/session).

For an all-day session they’re dates without times, such as `DTSTART;VALUE=DATE:20270310`. `DTEND` is the day after the session’s last day, as calendars expect.

```twig
{% set purchasedTicket = craft.events.purchasedTickets.id(123).one() %}

{% if purchasedTicket.session %}
    <a href="{{ purchasedTicket.session.getIcsUrl() }}">Add to calendar</a>
{% endif %}
```

## Event Types
You can also generate an ICS file for all events in an event type.

```twig
{% set eventType = craft.events.getEventTypeByHandle('myEvents') %}

{{ eventType.getIcsUrl() }}
```

On multi-site installs, event and session links are for the site the event or session was loaded for. An event type link is for the current site.

## Event Queries
You can also generate an ICS feed for arbitrary [Event Queries](docs:getting-elements/event-queries). This directly outputs the content of the ICS data on the page, so you'll likely want to create a separate template just for this content.

For example, you might have the following in a `templates/events/export.html` template file:

```twig
{% set events = craft.events.events.type('general').all() %}

{% header "Content-Type: text/calendar; charset=utf-8" %}

{{ craft.events.getIcsFeed(events) | raw }}
```

Which would output the raw ICS data. Keep the `raw` filter, as Twig would otherwise escape the feed for HTML, and an event called `Food & Wine` would show as `Food &amp; Wine` in calendars. You could also change this to force downloading of the ICS file, by adding some PHP headers with Twig:

```twig
{% set events = craft.events.events.type('general').all() %}

{% header "Content-Type: application/octet-stream" %}
{% header "Content-Transfer-Encoding: binary" %}
{% header "Content-Disposition: attachment; filename=calendar.ics" %}

{{ craft.events.getIcsFeed(events) | raw }}
```