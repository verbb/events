<?php
namespace verbb\events\helpers;

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\models\EventType;

use DateTime;
use Throwable;

final class TicketSkuFormat
{
    // Static Methods
    // =========================================================================

    /**
     * Whether an event type's Ticket SKU Format gives every session of an event the same SKU. Commerce only checks that
     * SKUs are unique when a purchasable is saved as live, which generated tickets aren't, so such a format leaves
     * several tickets sharing one SKU.
     *
     * The format is rendered for a ticket in each of two made-up sessions of the same made-up event and ticket type,
     * with different IDs, dates and titles, so anything in it that differs between sessions changes the result. A
     * format that can't be rendered this way isn't reported. Nor is one that renders to nothing, as each ticket then
     * gets a random SKU, or one that names a custom field from the session field layout, which tickets use too, as
     * only real sessions and tickets have values for it.
     */
    public static function isSameForEverySession(EventType $eventType): bool
    {
        if (!$eventType->id || trim($eventType->ticketSkuFormat) === '') {
            return false;
        }

        foreach ($eventType->getSessionFieldLayout()->getCustomFields() as $field) {
            if (preg_match('/\b' . preg_quote($field->handle, '/') . '\b/', $eventType->ticketSkuFormat)) {
                return false;
            }
        }

        $templates = Events::$plugin->getTemplates();
        $skus = [];

        try {
            $event = new Event(['typeId' => $eventType->id, 'title' => 'Event', 'slug' => 'event']);
            $ticketType = new TicketType(['id' => 1, 'title' => 'Ticket type']);
            // Its custom fields come from its event's type
            $ticketType->setOwner($event);

            foreach ([[1, '2030-01-01 10:00', '2030-01-01 12:00'], [2, '2030-01-02 14:00', '2030-01-02 17:00']] as [$id, $start, $end]) {
                $session = new Session(['id' => $id, 'startDate' => new DateTime($start), 'endDate' => new DateTime($end)]);
                $session->setOwner($event);
                $session->title = $templates->renderSandboxedObjectTemplate($eventType->sessionTitleFormat, $session);

                // As `Event::updateTickets()` creates a ticket, with its title set before its SKU is rendered
                $ticket = new Ticket();
                $ticket->setEvent($event);
                $ticket->setSession($session);
                $ticket->setType($ticketType);
                $ticket->title = $templates->renderSandboxedObjectTemplate($eventType->ticketTitleFormat, $ticket);

                $skus[] = $templates->renderSandboxedObjectTemplate($eventType->ticketSkuFormat, $ticket);
            }
        } catch (Throwable) {
            return false;
        }

        // A ticket whose SKU renders to nothing is given a random one when it's saved
        return $skus[0] !== '' && $skus[0] === $skus[1];
    }
}
