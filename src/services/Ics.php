<?php
namespace verbb\events\services;

use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\helpers\TimeZones;

use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Address;
use craft\elements\db\ElementQueryInterface;
use craft\fields\data\JsonData;
use craft\helpers\ArrayHelper;

use yii\base\Component;
use yii\base\Model;

use DateTime;
use DateTimeZone;
use Stringable;

use Twig\Markup;

use Jsvrcek\ICS\Model\Calendar;
use Jsvrcek\ICS\Model\CalendarEvent;
use Jsvrcek\ICS\Model\Description\Location;
use Jsvrcek\ICS\Utility\Formatter;
use Jsvrcek\ICS\CalendarStream;
use Jsvrcek\ICS\CalendarExport;

class Ics extends Component
{
    // Constants
    // =========================================================================

    // RFC 5545 TEXT escaping. The ICS library escapes DESCRIPTION and LOCATION, but writes SUMMARY as given, and its own
    // escaper leaves `\n`, `\,` and `\;` alone, which a plain-text title can contain.
    private const TEXT_ESCAPES = ['\\' => '\\\\', ';' => '\;', ',' => '\,', "\r\n" => '\n', "\r" => '\n', "\n" => '\n'];


    // Properties
    // =========================================================================

    // What `_getSessionDays()` returns for the events in the calendar being built
    private array $_sessionDays = [];


    // Public Methods
    // =========================================================================

    public function getCalendar(array $events): string
    {
        // Set the overall timezone to UTC. Individual events take care of timezone
        $timezone = new DateTimeZone('UTC');

        $calendar = new Calendar();
        $calendar->setProdId('-//Verbb//Events//EN')
            ->setTimezone($timezone);

        // Look up which events are all-day together, as a feed can have thousands of them
        $feedEvents = array_filter($events, fn($event) => $event instanceof Event);
        $this->_sessionDays = $feedEvents ? $this->_getSessionDays($feedEvents) : [];

        try {
            foreach ($events as $event) {
                $icsEvent = $event->getIcsEvent();

                if ($icsEvent) {
                    $calendar->addEvent($icsEvent);
                }
            }
        } finally {
            $this->_sessionDays = [];
        }

        $calendarExport = new CalendarExport(new CalendarStream(), new Formatter());

        // Write absolute UTC times (`20270310T150000Z`). The library's default writes floating times with no zone, which
        // calendars show at the same wall-clock time in whatever time zone they're in.
        $calendarExport->setDateTimeFormat('utc');
        $calendarExport->addCalendar($calendar);

        // The library writes all-day dates without the `VALUE=DATE` parameter, which calendars need to read a date
        // rather than a date and time. Timed entries are UTC (`T...Z`), so only all-day dates are 8 digits.
        return preg_replace('/^(DTSTART|DTEND):(\d{8})(\r?)$/m', '$1;VALUE=DATE:$2$3', $calendarExport->getStream());
    }

    public function getIcsEvent(Event|Session $element): ?CalendarEvent
    {
        if ($element instanceof Session) {
            $event = $element->getEvent();

            if (!$event) {
                return null;
            }
        } else {
            $event = $element;
        }

        // ICS data can be returned through anonymous routes, so never format an unpublished owner.
        if (
            !$event->getIsCanonical() ||
            $event->getIsDraft() ||
            $event->getIsRevision() ||
            $event->dateDeleted !== null ||
            $event->getStatus() !== Event::STATUS_LIVE
        ) {
            return null;
        }

        if (!$element->startDate || !$element->endDate) {
            return null;
        }

        $eventType = $event->getType();

        $descriptionFieldHandle = $eventType->icsDescriptionFieldHandle;
        $locationFieldHandle = $eventType->icsLocationFieldHandle;

        // See if we need to override the timezone for events
        $icsTimezone = $eventType->icsTimezone ?? '';

        // Clone the dates, as both the time zone change and the UTC export change the objects they're given
        $startDate = clone $element->startDate;
        $endDate = clone $element->endDate;

        if ($icsTimezone != '') {
            $timezone = new DateTimeZone($icsTimezone);

            $startDate->setTimeZone($timezone);
            $endDate->setTimeZone($timezone);
        }

        // All Day sessions are exported as dates, in the system time zone their titles use. The end date is exclusive in
        // ICS, so it's the day after the session's last day. An event is all-day when every session its dates come from
        // is, and its dates already run from the first session's start to the last one's end.
        $allDay = $element instanceof Session && $element->allDay;
        $allDayEnd = null;
        $systemTimeZone = new DateTimeZone(TimeZones::system());

        if ($element instanceof Event) {
            $key = "$element->siteId:$element->id";
            $sessionDays = $this->_sessionDays[$key] ?? $this->_getSessionDays([$element])[$key] ?? [];
            $allDayEnd = $sessionDays['allDayEnd'] ?? null;
            $allDay = $allDayEnd && !(int)$sessionDays['timed'];
        }

        if ($allDay) {
            $dateTimeZone = $startDate->getTimezone();
            $firstDay = (clone $element->startDate)->setTimezone($systemTimeZone)->format('Y-m-d');
            $lastDay = max($firstDay, (clone $element->endDate)->setTimezone($systemTimeZone)->format('Y-m-d'));

            $startDate = new DateTime($firstDay, $dateTimeZone);
            $endDate = (new DateTime($lastDay, $dateTimeZone))->modify('+1 day');
        } elseif ($allDayEnd) {
            // The event has timed sessions too. An all-day session is stored as ending at the start of its last day, so
            // make sure the event covers that day.
            $lastDayEnd = (new DateTime($allDayEnd, new DateTimeZone('UTC')))->setTimezone($systemTimeZone)->modify('tomorrow');
            $endDate = max($endDate, $lastDayEnd->setTimezone($endDate->getTimezone()));
        }

        $icsEvent = (new CalendarEvent())
            ->setAllDay($allDay)
            ->setStart($startDate)
            ->setEnd($endDate)
            ->setCreated($element->dateCreated)
            ->setLastModified($element->dateUpdated)
            ->setSummary(strtr((string)$event->title, self::TEXT_ESCAPES))
            ->setStatus($element->status)
            ->setUrl($event->url)
            ->setUid($element->uid);

        if ($descriptionFieldHandle && isset($event->{$descriptionFieldHandle})) {
            $description = $this->_getFieldText($event->{$descriptionFieldHandle});

            if ($description !== '') {
                $icsEvent->setDescription($description);
            }
        }

        if ($locationFieldHandle && isset($event->{$locationFieldHandle})) {
            $locationName = $this->_getFieldText($event->{$locationFieldHandle});

            if ($locationName !== '') {
                $location = new Location();
                $location->setName($locationName);

                $icsEvent->addLocation($location);
            }
        }

        return $icsEvent;
    }


    // Private Methods
    // =========================================================================

    /**
     * Returns the number of timed sessions and the end of the last all-day one for each event, by site and event ID. Events
     * without sessions are left out.
     */
    private function _getSessionDays(array $events): array
    {
        // The sessions `EventQuery` takes the event's dates from: enabled for its site, not trashed and not a session's own draft
        $rows = (new Query())
            ->select([
                'eventId' => 'sessions.primaryOwnerId',
                'siteId' => 'elements_sites.siteId',
                'timed' => 'SUM(CASE WHEN [[sessions.allDay]] THEN 0 ELSE 1 END)',
                'allDayEnd' => 'MAX(CASE WHEN [[sessions.allDay]] THEN [[sessions.endDate]] END)',
            ])
            ->from(['sessions' => '{{%events_sessions}}'])
            ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[sessions.id]]')
            ->innerJoin(['elements_sites' => Table::ELEMENTS_SITES], '[[elements_sites.elementId]] = [[sessions.id]]')
            ->where([
                'sessions.primaryOwnerId' => array_values(array_unique(array_map(fn(Event $event) => $event->id, $events))),
                'elements_sites.siteId' => array_values(array_unique(array_map(fn(Event $event) => $event->siteId, $events))),
                'elements_sites.enabled' => true,
                'elements.enabled' => true,
                'elements.dateDeleted' => null,
                'elements.draftId' => null,
            ])
            ->groupBy(['sessions.primaryOwnerId', 'elements_sites.siteId'])
            ->all();

        return ArrayHelper::index($rows, fn(array $row) => "{$row['siteId']}:{$row['eventId']}");
    }

    private function _getFieldText(mixed $value): string
    {
        // JSON field data is always iterable, even when it holds a single value
        if ($value instanceof JsonData) {
            $value = $value->getValue();
        }

        // Relation and Addresses fields hold element queries (or eager-loaded collections), which would otherwise
        // export their class name, so use the related elements' text instead
        if ($value instanceof ElementQueryInterface) {
            $value = $value->all();
        }

        if ($value instanceof Address) {
            return implode(', ', array_filter([
                $value->organization,
                $value->addressLine1,
                $value->addressLine2,
                $value->locality,
                $value->administrativeArea,
                $value->postalCode,
                $value->countryCode,
            ]));
        }

        if ($value instanceof ElementInterface) {
            return trim((string)$value);
        }

        // Rich text field data (such as CKEditor's) is HTML markup that's also iterable by content chunk, so use it whole
        if ($value instanceof Markup) {
            return trim((string)$value);
        }

        // Models are iterable by property, so one that prints as text (such as a map field's address) is used as that text
        if ($value instanceof Model && $value instanceof Stringable) {
            return trim((string)$value);
        }

        // Arrays and eager-loaded collections of related elements
        if (is_iterable($value)) {
            $values = [];

            foreach ($value as $item) {
                $values[] = $this->_getFieldText($item);
            }

            return implode(', ', array_filter($values, fn($text) => $text !== ''));
        }

        if (is_scalar($value) || $value instanceof Stringable) {
            return trim((string)$value);
        }

        return '';
    }

}
