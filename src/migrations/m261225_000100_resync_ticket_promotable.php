<?php
namespace verbb\events\migrations;

use verbb\events\helpers\TicketPurchasableStoreSync;
use verbb\events\jobs\QueueTicketCatalogPricing;

use Craft;
use craft\db\Migration;

use craft\commerce\Plugin as Commerce;

class m261225_000100_resync_ticket_promotable extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        if (!Commerce::getInstance() || !$this->db->tableExists('{{%commerce_purchasables_stores}}') || !$this->db->tableExists('{{%events_tickets}}')) {
            return true;
        }

        // Ticket type saves didn't used to update whether Commerce treats each existing ticket as promotable, which its
        // promotional catalog pricing rules read. Saving a ticket type now keeps it in step, so correct the rows that went
        // stale before. Catalog pricing for the corrected tickets is queued through a job, which waits for Commerce's own
        // update if that hasn't run yet.
        $ticketIdsByStore = TicketPurchasableStoreSync::syncAllTicketTypePromotable();

        if ($ticketIdsByStore) {
            Craft::$app->getQueue()->push(new QueueTicketCatalogPricing(['ticketIdsByStore' => $ticketIdsByStore]));
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261225_000100_resync_ticket_promotable cannot be reverted.\n";

        return false;
    }
}
