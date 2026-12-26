<?php
namespace verbb\events\helpers;

use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Ticket;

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
     * Runs a callback that can save many sessions, and brings their tickets in line together afterwards. Each session does
     * its own otherwise. If the callback fails, its changes are rolled back, so there's nothing to do.
     *
     * Pass `$eventId` for an event that goes on to do all of its own tickets, so its sessions are left to that.
     */
    public static function syncTogether(callable $callback, ?int $eventId = null): void
    {
        $previous = self::$_sessionIds;
        self::$_sessionIds = [];

        try {
            $callback();
            $sessionIds = self::$_sessionIds;
        } finally {
            self::$_sessionIds = $previous;
        }

        foreach ($sessionIds as $siteId => $ids) {
            // Something listening to the save can save other events' sessions as well
            if ($eventId) {
                $ids = (new Query())
                    ->select(['id'])
                    ->from('{{%events_sessions}}')
                    ->where(['id' => $ids])
                    ->andWhere(['not', ['primaryOwnerId' => $eventId]])
                    ->column();
            }

            if ($ids) {
                self::sync(['sessionId' => array_values($ids), 'siteId' => $siteId]);
            }
        }
    }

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

        if (self::$_sessionIds !== null && isset($criteria['sessionId'], $criteria['siteId'])) {
            foreach ((array)$criteria['sessionId'] as $sessionId) {
                self::$_sessionIds[$criteria['siteId']][$sessionId] = $sessionId;
            }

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

            foreach ($tickets as $ticket) {
                // Leave tickets whose event, session or ticket type is gone as they are. Their title is a placeholder
                // until the missing parent is restored.
                if (!$ticket->getEvent() || !$ticket->getSession() || !$ticket->getType()) {
                    continue;
                }

                $description = TicketFormats::forStorage(fn(): string => $ticket->getDescription());

                if (array_key_exists($ticket->id, $stored) && $stored[$ticket->id] !== $description) {
                    Db::update('{{%commerce_purchasables}}', ['description' => $description], ['id' => $ticket->id]);
                    $changedTicketIds[] = $ticket->id;
                }
            }
        }

        self::_updateSearchIndexes($changedTicketIds, $renamedEventIds);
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


    // Properties
    // =========================================================================

    // The sessions saved so far during `syncTogether()`, by site
    private static ?array $_sessionIds = null;
}
