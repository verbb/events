<?php
namespace verbb\events\migrations;

use craft\db\Migration;

use yii\db\Expression;

class m261215_000000_purchased_ticket_seats extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        if (!$this->db->tableExists('{{%events_purchased_tickets}}')) {
            return true;
        }

        if (!$this->db->columnExists('{{%events_purchased_tickets}}', 'seats')) {
            $this->addColumn('{{%events_purchased_tickets}}', 'seats', $this->integer()->after('lineItemId'));
        }

        // Purchased tickets were counted with their ticket type's current Seats Per Ticket, so store that to keep every
        // count as it is. Those whose ticket type is already gone were counted as one seat.
        $this->update('{{%events_purchased_tickets}}', [
            'seats' => new Expression('COALESCE((SELECT CASE WHEN [[tt.seatsPerTicket]] > 1 THEN [[tt.seatsPerTicket]] ELSE 1 END FROM {{%events_ticket_types}} {{tt}} WHERE [[tt.id]] = {{%events_purchased_tickets}}.[[ticketTypeId]]), 1)'),
        ], ['seats' => null], [], false);

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261215_000000_purchased_ticket_seats cannot be reverted.\n";

        return false;
    }
}
