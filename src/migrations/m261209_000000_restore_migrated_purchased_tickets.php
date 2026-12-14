<?php
namespace verbb\events\migrations;

use verbb\events\elements\PurchasedTicket;

use Craft;
use craft\db\Migration;
use craft\db\Query;
use craft\db\Table as CraftTable;

class m261209_000000_restore_migrated_purchased_tickets extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        if (
            !$this->db->tableExists('{{%events_purchased_tickets}}') ||
            !$this->db->columnExists('{{%events_purchased_tickets}}', 'cancelledReason')
        ) {
            return true;
        }

        // `m260708_000000_purchased_ticket_reservation_status` cancelled trashed purchased tickets but never restored
        // them from the trash, so garbage collection would purge them. Only restore tickets still in the trash from
        // that migration: it copied each trash date into `cancelledAt`, so a ticket trashed again since has a newer one.
        $ids = (new Query())
            ->select(['pt.id'])
            ->from(['pt' => '{{%events_purchased_tickets}}'])
            ->innerJoin(['el' => CraftTable::ELEMENTS], '[[el.id]] = [[pt.id]]')
            ->where([
                'pt.reservationStatus' => PurchasedTicket::RESERVATION_STATUS_CANCELLED,
                'pt.cancelledReason' => 'Migrated from trashed purchased ticket.',
            ])
            ->andWhere(['not', ['el.dateDeleted' => null]])
            ->andWhere('[[el.dateDeleted]] = [[pt.cancelledAt]]')
            ->column();

        $elementsService = Craft::$app->getElements();

        foreach ($ids as $id) {
            $purchasedTicket = $elementsService->getElementById($id, PurchasedTicket::class, null, ['trashed' => true]);

            if ($purchasedTicket) {
                $elementsService->restoreElement($purchasedTicket);
            }
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261209_000000_restore_migrated_purchased_tickets cannot be reverted.\n";

        return false;
    }
}
