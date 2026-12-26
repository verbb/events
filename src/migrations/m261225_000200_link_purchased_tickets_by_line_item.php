<?php
namespace verbb\events\migrations;

use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

use Craft;
use craft\db\Migration;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\Json;

use yii\db\Expression;

class m261225_000200_link_purchased_tickets_by_line_item extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        if (
            !$this->db->tableExists('{{%events_purchased_tickets}}') ||
            !$this->db->tableExists('{{%events_ticket_types}}') ||
            !$this->db->tableExists('{{%events_tickets}}') ||
            !$this->db->tableExists('{{%commerce_lineitems}}') ||
            !$this->db->columnExists('{{%events_purchased_tickets}}', 'legacyTicketId') ||
            !$this->db->columnExists('{{%events_ticket_types}}', 'legacyTicketId')
        ) {
            return true;
        }

        // Until 3.0.21, the Events 2 upgrade on MySQL stored the word `ticketId` on each purchased ticket, not the ID of its
        // Events 2 ticket, which left it without a ticket or ticket type. `m260507_000000_fix_purchased_ticket_relations` only
        // repaired those whose line item already had an Events 3 ticket, and `m261209_000002_link_upgraded_purchased_tickets`
        // needs the ticket type. The rest are for events that weren't live, and their line items still have the Events 2 ticket.
        $purchases = (new Query())
            ->select(['pt.eventId', 'pt.sessionId', 'li.purchasableId'])
            ->distinct()
            ->from(['pt' => '{{%events_purchased_tickets}}'])
            ->innerJoin(['li' => '{{%commerce_lineitems}}'], '[[li.id]] = [[pt.lineItemId]]')
            ->where(['pt.legacyTicketId' => 'ticketId', 'pt.ticketId' => null, 'pt.ticketTypeId' => null])
            ->andWhere(['not', ['pt.eventId' => null]])
            ->andWhere(['not', ['pt.sessionId' => null]])
            ->andWhere(['not', ['li.purchasableId' => null]])
            ->all($this->db);

        $ticketIds = [];
        $unchangedCapacityIds = [];

        foreach ($purchases as $purchase) {
            $ticketTypes = (new Query())
                ->select(['id', 'legacyTicketTypeId'])
                ->from('{{%events_ticket_types}}')
                ->where(['legacyTicketId' => (string)$purchase['purchasableId'], 'primaryOwnerId' => $purchase['eventId']])
                ->all($this->db);

            // Anything but one match is a guess
            if (count($ticketTypes) !== 1) {
                continue;
            }

            $ticketTypeId = (int)$ticketTypes[0]['id'];
            $ticket = $this->_getTicket((int)$purchase['eventId'], (int)$purchase['sessionId'], $ticketTypeId);

            if (!$ticket) {
                continue;
            }

            $this->update('{{%events_tickets}}', [
                'legacyTicketId' => (string)$purchase['purchasableId'],
                'legacyTicketTypeId' => $ticketTypes[0]['legacyTicketTypeId'],
            ], ['id' => $ticket->id, 'legacyTicketId' => null]);

            $purchasedTicketIds = (new Query())
                ->select(['pt.id'])
                ->from(['pt' => '{{%events_purchased_tickets}}'])
                ->innerJoin(['li' => '{{%commerce_lineitems}}'], '[[li.id]] = [[pt.lineItemId]]')
                ->where([
                    'pt.legacyTicketId' => 'ticketId',
                    'pt.ticketId' => null,
                    'pt.ticketTypeId' => null,
                    'pt.eventId' => $purchase['eventId'],
                    'pt.sessionId' => $purchase['sessionId'],
                    'li.purchasableId' => $purchase['purchasableId'],
                ])
                ->column($this->db);

            if (!$this->_addCapacity((int)$purchase['eventId'], $ticketTypeId, $purchasedTicketIds)) {
                $unchangedCapacityIds[$ticketTypeId] = $ticketTypeId;
            }

            $this->update('{{%events_purchased_tickets}}', [
                'ticketId' => $ticket->id,
                'ticketTypeId' => $ticketTypeId,
                'legacyTicketId' => (string)$purchase['purchasableId'],
            ], ['id' => $purchasedTicketIds]);

            $ticketIds[$purchase['purchasableId']] ??= $ticket->id;
        }

        // Purchased tickets are found by these, so change them once they're all linked
        foreach ($ticketIds as $legacyTicketId => $ticketId) {
            $this->update('{{%commerce_lineitems}}', ['purchasableId' => $ticketId], ['purchasableId' => $legacyTicketId]);
        }

        if ($unchangedCapacityIds) {
            Craft::warning('Linked purchased tickets upgraded from Events 2 without raising the capacity of their ticket types, as their events have more than one session: ' . implode(', ', $unchangedCapacityIds) . '.', __METHOD__);
        }

        // Such as when their order was deleted, or their event is in the trash
        $query = (new Query())
            ->select(['id'])
            ->from('{{%events_purchased_tickets}}')
            ->where(['legacyTicketId' => 'ticketId', 'ticketId' => null, 'ticketTypeId' => null])
            ->orderBy(['id' => SORT_ASC]);

        foreach ($query->batch(500, $this->db) as $rows) {
            Craft::warning('Skipped linking purchased tickets upgraded from Events 2, as nothing says for certain which ticket they were for, or it couldn’t be created: ' . implode(', ', array_column($rows, 'id')) . '.', __METHOD__);
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261225_000200_link_purchased_tickets_by_line_item cannot be reverted.\n";

        return false;
    }


    // Private Methods
    // =========================================================================

    /**
     * Returns the ticket for an event's session and ticket type, creating it if the upgrade didn't. Returns `null` where
     * `m261209_000002_link_upgraded_purchased_tickets` would skip it too, such as for an event in the trash.
     */
    private function _getTicket(int $eventId, int $sessionId, int $ticketTypeId): ?Ticket
    {
        $session = Session::find()->id($sessionId)->eventId($eventId)->status(null)->site('*')->unique()->one();
        $ticketType = TicketType::find()->id($ticketTypeId)->status(null)->site('*')->unique()->one();
        $event = Event::find()->id($eventId)->status(null)->site('*')->unique()->one();

        if (!$session || !$ticketType || !$event) {
            return null;
        }

        $ticket = Ticket::find()
            ->eventId($eventId)
            ->sessionId($sessionId)
            ->typeId($ticketTypeId)
            ->status(null)
            ->site('*')
            ->unique()
            ->one();

        if ($ticket) {
            return $ticket;
        }

        // A new ticket looks its event up on the primary site
        if (!Event::find()->id($eventId)->siteId(Craft::$app->getSites()->getPrimarySite()->id)->status(null)->exists()) {
            return null;
        }

        $ticket = new Ticket([
            'eventId' => $eventId,
            'sessionId' => $sessionId,
            'typeId' => $ticketTypeId,
            'enabled' => $session->enabled && $ticketType->enabled,
        ]);

        if (!Craft::$app->getElements()->saveElement($ticket)) {
            Craft::warning("Unable to create a ticket for event $eventId, session $sessionId and ticket type $ticketTypeId: " . Json::encode($ticket->getErrors()), __METHOD__);

            return null;
        }

        return $ticket;
    }

    /**
     * Adds newly linked purchases to their ticket type's capacity, so that the same seats stay on sale. Purchases only count
     * against their own session, but the capacity applies to every session. Returns `false` if the event has more than one, even
     * a disabled one, as raising it could oversell the others.
     */
    private function _addCapacity(int $eventId, int $ticketTypeId, array $purchasedTicketIds): bool
    {
        $purchases = (int)(new Query())
            ->from(['pt' => '{{%events_purchased_tickets}}'])
            ->innerJoin(['el' => Table::ELEMENTS], '[[el.id]] = [[pt.id]]')
            ->where([
                'pt.id' => $purchasedTicketIds,
                'pt.reservationStatus' => PurchasedTicket::RESERVATION_STATUS_ACTIVE,
                'el.dateDeleted' => null,
                'el.enabled' => true,
            ])
            ->count('*', $this->db);

        $hasCapacity = (new Query())
            ->from('{{%events_ticket_types}}')
            ->where(['id' => $ticketTypeId])
            ->andWhere(['not', ['capacity' => null]])
            ->exists($this->db);

        if (!$purchases || !$hasCapacity) {
            return true;
        }

        if (Session::find()->eventId($eventId)->status(null)->site('*')->unique()->count() > 1) {
            return false;
        }

        $this->update('{{%events_ticket_types}}', [
            'capacity' => new Expression('[[capacity]] + :purchases', [':purchases' => $purchases]),
        ], ['id' => $ticketTypeId]);

        return true;
    }
}
