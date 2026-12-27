<?php
namespace verbb\events\migrations;

use verbb\events\elements\PurchasedTicket;

use Craft;
use craft\db\Migration;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\Json;

use yii\db\Expression;

class m261227_000000_purchased_ticket_event_types extends Migration
{
    // Constants
    // =========================================================================

    private const BATCH_SIZE = 500;


    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        if (!$this->db->tableExists('{{%events_purchased_tickets}}')) {
            return true;
        }

        if (!$this->db->columnExists('{{%events_purchased_tickets}}', 'eventTypeId')) {
            $this->addColumn('{{%events_purchased_tickets}}', 'eventTypeId', $this->integer()->after('eventId'));
        }

        // MySQL keeps the column if the update is interrupted here, so check this separately
        $this->createIndexIfMissing('{{%events_purchased_tickets}}', 'eventTypeId');

        // This includes events in the trash
        $this->update('{{%events_purchased_tickets}}', [
            'eventTypeId' => new Expression('(SELECT [[e.typeId]] FROM {{%events_events}} {{e}} WHERE [[e.id]] = {{%events_purchased_tickets}}.[[eventId]])'),
        ], ['and', ['eventTypeId' => null], ['not', ['eventId' => null]]], [], false);

        $this->_findPurgedEventTypes();

        Craft::$app->getElements()->invalidateCachesForElementType(PurchasedTicket::class);

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261227_000000_purchased_ticket_event_types cannot be reverted.\n";

        return false;
    }


    // Private Methods
    // =========================================================================

    /**
     * Finds the event type of purchased tickets whose event has already been permanently deleted. Field values are stored by
     * the field's ID in its layout, which says which event type's ticket type field layout they were saved with.
     *
     * That doesn't work for the Events 2 fields of purchased tickets from Events 2. Event types could share its ticket types, and
     * the upgrade kept their fields' IDs, but only one of them for each field. An event type with one of those IDs may not be the
     * only one that had it. Purchased tickets sold since only have IDs that their event type kept.
     */
    private function _findPurgedEventTypes(): void
    {
        $eventTypeIds = $this->_getEventTypeIdsByField();
        $legacyFields = $this->_getLegacyFields();
        $hasLegacyTicketId = $this->db->columnExists('{{%events_purchased_tickets}}', 'legacyTicketId');
        $unknownIds = [];
        $hiddenIds = [];

        $query = (new Query())
            ->select(['purchasedTickets.id', 'elementsSites.content', ...($hasLegacyTicketId ? ['purchasedTickets.legacyTicketId'] : [])])
            ->from(['purchasedTickets' => '{{%events_purchased_tickets}}'])
            ->innerJoin(['elementsSites' => Table::ELEMENTS_SITES], '[[elementsSites.elementId]] = [[purchasedTickets.id]]')
            ->where(['purchasedTickets.eventId' => null, 'purchasedTickets.eventTypeId' => null])
            ->andWhere(['not', ['elementsSites.content' => null]])
            ->orderBy(['purchasedTickets.id' => SORT_ASC])
            ->limit(self::BATCH_SIZE);

        $lastId = 0;

        // Go by ID rather than an offset, as the ones that are found drop out of the query
        while ($rows = (clone $query)->andWhere(['>', 'purchasedTickets.id', $lastId])->all($this->db)) {
            $lastId = end($rows)['id'];
            $foundIds = [];

            foreach ($rows as $row) {
                $content = Json::decodeIfJson($row['content']);
                $content = is_array($content) ? $content : [];
                $values = array_filter($content, static fn($value) => !in_array($value, [null, '', []], true));
                $unsureFields = isset($row['legacyTicketId']) ? $legacyFields : [];
                $matches = array_values(array_intersect_key(array_diff_key($eventTypeIds, $unsureFields), $content));

                // Event types copied in project config can have the same IDs, so only go by them when one event type has them all
                $matches = $matches ? array_values(array_intersect(...$matches)) : [];

                if (count($matches) !== 1) {
                    if ($values) {
                        $unknownIds[] = $row['id'];
                    }

                    continue;
                }

                $foundIds[$matches[0]][] = $row['id'];

                // `m261225_000300_move_upgraded_field_values` only moves these for purchased tickets that have an event
                foreach (array_keys(array_intersect_key($values, $unsureFields)) as $uid) {
                    if (!in_array($matches[0], $eventTypeIds[$uid] ?? [], true)) {
                        $hiddenIds[] = $row['id'];

                        break;
                    }
                }
            }

            foreach ($foundIds as $eventTypeId => $ids) {
                $this->update('{{%events_purchased_tickets}}', ['eventTypeId' => $eventTypeId], ['id' => $ids], [], false);
            }
        }

        foreach (array_chunk($unknownIds, self::BATCH_SIZE) as $ids) {
            Craft::warning('Couldn’t tell which event type some purchased tickets were for, as their event has been permanently deleted. Their custom field values are still stored, but resaving or editing the purchased tickets removes them: ' . implode(', ', $ids) . '.', __METHOD__);
        }

        foreach (array_chunk($hiddenIds, self::BATCH_SIZE) as $ids) {
            Craft::warning('Some custom field values from Events 2 can’t be shown on purchased tickets whose event has been permanently deleted. They’re still stored, but resaving or editing the purchased tickets removes them: ' . implode(', ', $ids) . '.', __METHOD__);
        }
    }

    /**
     * Returns the fields in Events 2's ticket type field layouts, by the field's ID in them.
     */
    private function _getLegacyFields(): array
    {
        if (!$this->db->tableExists('{{%events_legacy_ticket_types}}')) {
            return [];
        }

        $fields = [];

        $fieldLayoutIds = (new Query())
            ->select(['fieldLayoutId'])
            ->distinct()
            ->from('{{%events_legacy_ticket_types}}')
            ->where(['not', ['fieldLayoutId' => null]])
            ->column($this->db);

        foreach ($fieldLayoutIds as $fieldLayoutId) {
            foreach (Craft::$app->getFields()->getLayoutById((int)$fieldLayoutId)?->getCustomFieldElements() ?? [] as $layoutElement) {
                $fields[$layoutElement->uid] = true;
            }
        }

        return $fields;
    }

    /**
     * Returns the IDs of the event types that have each field in their ticket type field layout, by the field's ID in it.
     */
    private function _getEventTypeIdsByField(): array
    {
        $eventTypeIds = [];

        $fieldLayoutIds = (new Query())
            ->select(['id', 'ticketTypeFieldLayoutId'])
            ->from('{{%events_event_types}}')
            ->where(['not', ['ticketTypeFieldLayoutId' => null]])
            ->pairs($this->db);

        foreach ($fieldLayoutIds as $eventTypeId => $fieldLayoutId) {
            foreach (Craft::$app->getFields()->getLayoutById((int)$fieldLayoutId)?->getCustomFieldElements() ?? [] as $layoutElement) {
                $eventTypeIds[$layoutElement->uid][] = (int)$eventTypeId;
            }
        }

        return $eventTypeIds;
    }
}
