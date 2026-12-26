<?php
namespace verbb\events\migrations;

use verbb\events\elements\PurchasedTicket;
use verbb\events\jobs\UpdateSessionTitles;

use Craft;
use craft\db\Migration;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\Queue;
use craft\queue\jobs\UpdateSearchIndex;

class m261225_000000_update_outdated_titles extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        if (!$this->db->tableExists('{{%events_sessions}}') || !$this->db->tableExists('{{%events_purchased_tickets}}')) {
            return true;
        }

        // Session titles on other sites, ticket names in Commerce and purchased ticket search indexes used to go out of date
        // when an event, session or ticket type changed. Saving them now keeps them in step, so correct the ones from
        // before. This happens in the queue, in limited numbers, as there can be thousands of each.
        $sessionIds = (new Query())
            ->select(['sessions.id'])
            ->from(['sessions' => '{{%events_sessions}}'])
            ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[sessions.id]]')
            ->where([
                'elements.draftId' => null,
                'elements.revisionId' => null,
                'elements.dateDeleted' => null,
            ])
            ->orderBy(['sessions.id' => SORT_ASC])
            ->column($this->db);

        foreach (array_chunk($sessionIds, 500) as $ids) {
            Queue::push(new UpdateSessionTitles([
                'sessionIds' => array_map('intval', $ids),
            ]));
        }

        // Indexing a purchased ticket again drops the names of anything that doesn't load, such as an event in the trash. Leave
        // those as they are, so they can still be found. Purchased tickets are indexed in the primary site.
        $query = (new Query())
            ->select(['purchasedTickets.id'])
            ->from(['purchasedTickets' => '{{%events_purchased_tickets}}'])
            ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[purchasedTickets.id]]')
            ->innerJoin(['eventSites' => Table::ELEMENTS_SITES], '[[eventSites.elementId]] = [[purchasedTickets.eventId]]')
            ->leftJoin(['orders' => Table::ELEMENTS], '[[orders.id]] = [[purchasedTickets.orderId]]')
            ->where([
                'elements.dateDeleted' => null,
                'eventSites.siteId' => Craft::$app->getSites()->getPrimarySite()->id,
                'orders.dateDeleted' => null,
            ])
            ->orderBy(['purchasedTickets.id' => SORT_ASC]);

        foreach (['eventId', 'sessionId', 'ticketTypeId', 'ticketId'] as $column) {
            $query
                ->innerJoin([$column => Table::ELEMENTS], "[[$column.id]] = [[purchasedTickets.$column]]")
                ->andWhere(["$column.dateDeleted" => null]);
        }

        $purchasedTicketIds = $query->column($this->db);

        foreach (array_chunk($purchasedTicketIds, 500) as $ids) {
            Queue::push(new UpdateSearchIndex([
                'elementType' => PurchasedTicket::class,
                'elementId' => array_map('intval', $ids),
                'fieldHandles' => [],
            ]));
        }

        return true;
    }

    public function safeDown(): bool
    {
        return true;
    }
}
