<?php
namespace verbb\events\helpers;

use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

use Craft;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Queue;
use craft\queue\jobs\UpdateSearchIndex;

final class TicketDescriptions
{
    // Static Methods
    // =========================================================================

    /**
     * Brings the description Commerce stores for tickets (`commerce_purchasables.description`) in line with their
     * current titles. Commerce only writes it when a ticket is saved, but a ticket's title comes from its event,
     * session, ticket type and the event type's Ticket Title Format, which all change without saving the ticket. The
     * control panel's order editor lists and searches purchasables by this column.
     *
     * The search indexes of tickets whose title changed, and of their purchased tickets, are queued to be updated as
     * well. Pass `$renamedEventIds` for events whose own title changed, as tickets and purchased tickets are also
     * indexed by their event's title.
     */
    public static function sync(array $criteria, array $renamedEventIds = []): void
    {
        if (!Craft::$app->getPlugins()->isPluginEnabled('commerce')) {
            return;
        }

        $query = Ticket::find()->status(null);
        Craft::configure($query, $criteria);
        $changedTicketIds = [];

        foreach ($query->batch(100) as $tickets) {
            $stored = (new Query())
                ->select(['description', 'id'])
                ->from('{{%commerce_purchasables}}')
                ->where(['id' => array_map(fn(Ticket $ticket) => $ticket->id, $tickets)])
                ->indexBy('id')
                ->column();
            $otherSiteTicketIds = self::_loadParentsFromOtherSites($tickets);

            foreach ($tickets as $ticket) {
                // Leave tickets whose event, session or ticket type is gone as they are. Their title is a placeholder
                // until the missing parent is restored.
                if (!$ticket->getEvent() || !$ticket->getSession() || !$ticket->getType()) {
                    continue;
                }

                $description = $ticket->getDescription();

                if (array_key_exists($ticket->id, $stored) && $stored[$ticket->id] !== $description) {
                    Db::update('{{%commerce_purchasables}}', ['description' => $description], ['id' => $ticket->id]);

                    // The search index job loads tickets again on its own current site, where these have no event, and
                    // would replace their keywords with a placeholder
                    if (!in_array($ticket->id, $otherSiteTicketIds, true)) {
                        $changedTicketIds[] = $ticket->id;
                    }
                }
            }
        }

        self::_updateSearchIndexes($changedTicketIds, $renamedEventIds);
    }

    /**
     * Tickets load their event, session and ticket type from the current site, which is the primary site in the control
     * panel and the queue. An event type might not be enabled for that site, so its tickets get theirs from the first
     * site they're on instead. Returns the IDs of those tickets.
     */
    private static function _loadParentsFromOtherSites(array $tickets): array
    {
        $tickets = array_filter($tickets, fn(Ticket $ticket) => !$ticket->getEvent());

        if (!$tickets) {
            return [];
        }

        $parents = [];

        foreach ([Event::class => 'eventId', Session::class => 'sessionId', TicketType::class => 'typeId'] as $class => $attribute) {
            // Use one site order for every class, so a ticket's parents come from the same site
            $parents[$class] = $class::find()
                ->id(array_map(fn(Ticket $ticket) => $ticket->$attribute, $tickets))
                ->siteId('*')
                ->unique()
                ->preferSites(Craft::$app->getSites()->getAllSiteIds())
                ->status(null)
                ->indexBy('id')
                ->all();
        }

        $ticketIds = [];

        foreach ($tickets as $ticket) {
            $event = $parents[Event::class][$ticket->eventId] ?? null;
            $session = $parents[Session::class][$ticket->sessionId] ?? null;
            $type = $parents[TicketType::class][$ticket->typeId] ?? null;

            if ($event && $session && $type) {
                $ticket->setEvent($event);
                $ticket->setSession($session);
                $ticket->setType($type);
                $ticketIds[] = $ticket->id;
            }
        }

        return $ticketIds;
    }

    /**
     * Tickets are indexed by their title and event, and purchased tickets by their event and ticket, so their indexes
     * go out of date when an event, session or ticket type is renamed or rescheduled. Craft's job only updates the
     * index, so the tickets aren't saved again, which could change their content. It loads all of its elements at
     * once, so each job gets a limited number of them. Only their attributes are indexed again, as their custom fields
     * haven't changed. Tickets and purchased tickets aren't localized, so Craft keeps and finds them in the primary
     * site whichever site the event is saved in. The lookups ask for every site so they'd still find them otherwise.
     */
    private static function _updateSearchIndexes(array $ticketIds, array $eventIds): void
    {
        if (!$ticketIds && !$eventIds) {
            return;
        }

        if ($eventIds) {
            $ticketIds = array_merge($ticketIds, Ticket::find()->eventId($eventIds)->siteId('*')->status(null)->ids());
        }

        $purchasedTicketIds = [];

        if ($ticketIds) {
            $purchasedTicketIds = PurchasedTicket::find()->ticketId($ticketIds)->siteId('*')->status(null)->ids();
        }

        // A purchased ticket can outlive its ticket, but it keeps its event
        if ($eventIds) {
            $purchasedTicketIds = array_merge($purchasedTicketIds, PurchasedTicket::find()->eventId($eventIds)->siteId('*')->status(null)->ids());
        }

        foreach ([Ticket::class => $ticketIds, PurchasedTicket::class => $purchasedTicketIds] as $elementType => $ids) {
            $ids = array_values(array_unique(array_map('intval', $ids)));
            sort($ids);

            foreach (array_chunk($ids, 500) as $chunk) {
                Queue::push(new UpdateSearchIndex([
                    'elementType' => $elementType,
                    'elementId' => $chunk,
                    'fieldHandles' => [],
                ]));
            }
        }
    }
}
