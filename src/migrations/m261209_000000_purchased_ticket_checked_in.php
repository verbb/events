<?php
namespace verbb\events\migrations;

use craft\db\Migration;

class m261209_000000_purchased_ticket_checked_in extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        if (!$this->db->tableExists('{{%events_purchased_tickets}}')) {
            return true;
        }

        // Purchased tickets created at checkout were stored with `checkedIn` null. Store them as not checked in, the
        // same as a ticket that was checked out.
        $this->update('{{%events_purchased_tickets}}', ['checkedIn' => false], ['checkedIn' => null], [], false);

        return true;
    }

    public function safeDown(): bool
    {
        return true;
    }
}
