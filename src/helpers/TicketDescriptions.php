<?php
namespace verbb\events\helpers;

use verbb\events\elements\Ticket;

use Craft;
use craft\db\Query;
use craft\helpers\Db;

final class TicketDescriptions
{
    // Static Methods
    // =========================================================================

    /**
     * Brings the description Commerce stores for tickets (`commerce_purchasables.description`) in line with their
     * current titles. Commerce only writes it when a ticket is saved, but a ticket's title comes from its event,
     * session, ticket type and the event type's Ticket Title Format, which all change without saving the ticket. The
     * control panel's order editor lists and searches purchasables by this column.
     */
    public static function sync(array $criteria): void
    {
        if (!Craft::$app->getPlugins()->isPluginEnabled('commerce')) {
            return;
        }

        $query = Ticket::find()->status(null);
        Craft::configure($query, $criteria);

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

                $description = $ticket->getDescription();

                if (array_key_exists($ticket->id, $stored) && $stored[$ticket->id] !== $description) {
                    Db::update('{{%commerce_purchasables}}', ['description' => $description], ['id' => $ticket->id]);
                }
            }
        }
    }
}
