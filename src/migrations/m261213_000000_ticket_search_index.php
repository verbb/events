<?php
namespace verbb\events\migrations;

use verbb\events\elements\Ticket;

use craft\db\Migration;
use craft\db\Query;
use craft\helpers\Queue;
use craft\queue\jobs\UpdateSearchIndex;

class m261213_000000_ticket_search_index extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        if (!$this->db->tableExists('{{%events_tickets}}')) {
            return true;
        }

        // Existing tickets were indexed without their names. They're only saved again when resaved, so index them here.
        // The job loads all of its tickets at once, so give it a limited number of them.
        $ticketIds = (new Query())
            ->select(['id'])
            ->from('{{%events_tickets}}')
            ->orderBy(['id' => SORT_ASC])
            ->column($this->db);

        foreach (array_chunk($ticketIds, 500) as $ids) {
            Queue::push(new UpdateSearchIndex([
                'elementType' => Ticket::class,
                'elementId' => array_map('intval', $ids),
            ]));
        }

        return true;
    }

    public function safeDown(): bool
    {
        return true;
    }
}
