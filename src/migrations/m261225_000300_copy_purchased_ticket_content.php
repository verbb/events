<?php
namespace verbb\events\migrations;

use verbb\events\elements\PurchasedTicket;

use Craft;
use craft\db\Migration;
use craft\db\Query;
use craft\db\Table;
use craft\fields\BaseRelationField;
use craft\fields\Lightswitch;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\migrations\BaseContentRefactorMigration;
use craft\models\FieldLayout;

class m261225_000300_copy_purchased_ticket_content extends Migration
{
    // Constants
    // =========================================================================

    private const BATCH_SIZE = 500;


    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        // Until 3.0.21, the Events 2 upgrade on MySQL couldn't tell which ticket each purchased ticket was for, so it never moved
        // their field values from Craft 4's content table. Craft only drops that table once it's empty, so they're still there.
        if (
            !$this->db->tableExists('{{%content}}') ||
            !$this->db->tableExists('{{%events_event_types}}') ||
            !$this->db->tableExists('{{%events_purchased_tickets}}')
        ) {
            return true;
        }

        $eventTypes = (new Query())
            ->select(['id', 'handle', 'ticketTypeFieldLayoutId'])
            ->from('{{%events_event_types}}')
            ->all($this->db);

        foreach ($eventTypes as $eventType) {
            $this->_copyContent($eventType);
        }

        // Without its event, there's no telling which field layout a purchased ticket uses
        $query = $this->_getContentQuery(null);

        if ($this->_getColumnsWithValues($query)) {
            foreach (array_chunk($query->select(['pt.id'])->distinct()->column($this->db), self::BATCH_SIZE) as $ids) {
                Craft::warning('Skipped copying Events 2 details to purchased tickets whose event no longer exists: ' . implode(', ', $ids) . '.', __METHOD__);
            }
        }

        Craft::$app->getElements()->invalidateCachesForElementType(PurchasedTicket::class);

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261225_000300_copy_purchased_ticket_content cannot be reverted.\n";

        return false;
    }


    // Private Methods
    // =========================================================================

    /**
     * Purchased tickets with a row in the old table, which only ones from Events 2 have.
     */
    private function _getContentQuery(?int $eventTypeId): Query
    {
        return (new Query())
            ->from(['pt' => '{{%events_purchased_tickets}}'])
            ->innerJoin(['c' => '{{%content}}'], '[[c.elementId]] = [[pt.id]]')
            ->leftJoin(['e' => '{{%events_events}}'], '[[e.id]] = [[pt.eventId]]')
            ->where(['e.typeId' => $eventTypeId]);
    }

    private function _copyContent(array $eventType): void
    {
        $query = $this->_getContentQuery((int)$eventType['id']);
        $columns = $this->_getColumnsWithValues($query);

        if (!$columns) {
            return;
        }

        $layout = $eventType['ticketTypeFieldLayoutId'] ? Craft::$app->getFields()->getLayoutById($eventType['ticketTypeFieldLayoutId']) : null;
        $layoutColumns = [];
        $blankValues = [];
        $relationFieldUids = [];

        foreach ($layout?->getCustomFieldElements() ?? [] as $layoutElement) {
            $field = $layoutElement->getField();
            $suffix = $field->columnSuffix ? "_$field->columnSuffix" : '';

            foreach ($columns as $column) {
                // Fields with more than one column have the name of each part before the suffix
                if ($column === "field_$field->handle$suffix" || ($suffix && str_starts_with($column, "field_{$field->handle}_") && str_ends_with($column, $suffix))) {
                    $layoutColumns[] = $column;
                }
            }

            if ($field instanceof Lightswitch) {
                $blankValues[$layoutElement->uid] = $field->default;
            } elseif ($field instanceof BaseRelationField) {
                $relationFieldUids[] = $layoutElement->uid;
            }
        }

        // A field that's been renamed since, or isn't in the event type's ticket type layout, has nowhere to go
        if ($missing = array_diff($columns, $layoutColumns)) {
            Craft::warning("Skipped copying some Events 2 purchased ticket details for the “{$eventType['handle']}” event type, as its ticket type field layout doesn't have a field for them. They're still in these columns of the content table: " . implode(', ', $missing) . '.', __METHOD__);
        }

        if (!$layoutColumns) {
            return;
        }

        $query
            ->select(['pt.id'])
            ->distinct()
            ->andWhere(['or', ...array_map(fn($column) => ['not', ["c.$column" => null]], $layoutColumns)])
            ->orderBy(['pt.id' => SORT_ASC]);

        foreach (array_chunk($query->column($this->db), self::BATCH_SIZE) as $ids) {
            $this->_copyBatch($ids, $layout, $blankValues, $relationFieldUids);
        }
    }

    private function _getColumnsWithValues(Query $query): array
    {
        $columns = array_values(array_filter($this->db->getTableSchema('{{%content}}')->getColumnNames(), fn($column) => str_starts_with($column, 'field_')));

        if (!$columns) {
            return [];
        }

        // `COUNT()` leaves out nulls, so this finds them all by reading the table once
        $counts = (clone $query)
            ->select(array_map(fn($column) => "COUNT([[c.$column]])", array_combine($columns, $columns)))
            ->one($this->db);

        return array_keys(array_filter($counts));
    }

    private function _copyBatch(array $ids, FieldLayout $layout, array $blankValues, array $relationFieldUids): void
    {
        $rows = (new Query())
            ->select(['id', 'elementId', 'siteId', 'title', 'content'])
            ->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => $ids])
            ->indexBy('id')
            ->all($this->db);

        $enteredIds = [];

        // Leave a purchased ticket alone if it's been given any details since the upgrade, as the old ones could be for someone
        // else by now. Saving a ticket, such as to check it in, also stores its blank fields and a lightswitch's default. It
        // stores the relations from Events 2 as well, but those were never in the old table, so they can't be different.
        foreach ($rows as $id => $row) {
            $content = is_string($row['content']) ? Json::decodeIfJson($row['content']) : $row['content'];
            $rows[$id]['content'] = $content = is_array($content) ? $content : [];

            foreach (array_diff_key($content, array_flip($relationFieldUids)) as $uid => $value) {
                if (!in_array($value, [null, '', [], $blankValues[$uid] ?? null], true)) {
                    $enteredIds[$row['elementId']] = $row['elementId'];
                }
            }
        }

        if ($enteredIds) {
            Craft::warning('Skipped copying Events 2 details to purchased tickets that have been given new ones since the upgrade: ' . implode(', ', $enteredIds) . '.', __METHOD__);
        }

        $rows = $this->_matchSites(array_filter($rows, fn($row) => !isset($enteredIds[$row['elementId']])));

        if (!$rows) {
            return;
        }

        $elementIds = array_column($rows, 'elementId');

        // Craft's migration gives all of a field's rows in this table the same layout element, as it expects nothing to have been
        // saved in Craft 5 yet. A ticket saved in both Craft 4 and 5 has two rows, which would then be duplicates. They're only
        // used to merge drafts, which purchased tickets don't have.
        $this->delete(Table::CHANGEDFIELDS, ['elementId' => $elementIds]);

        // Craft's own content migration, which is what the upgrade uses. Keep the old rows, in case they're needed again.
        $migration = new class () extends BaseContentRefactorMigration {
            protected bool $preserveOldData = true;

            public function copy(array $ids, FieldLayout $layout): void
            {
                $this->updateElements($ids, $layout);
            }
        };

        $migration->copy($elementIds, $layout);

        $copied = (new Query())
            ->select(['content', 'id'])
            ->from(Table::ELEMENTS_SITES)
            ->where(['id' => array_keys($rows)])
            ->indexBy('id')
            ->column($this->db);

        // That replaces everything stored for the ticket. Put back what the old table didn't have, such as relations, and the
        // title, which purchased tickets didn't have in the old table.
        foreach ($rows as $id => $row) {
            $content = is_string($copied[$id]) ? Json::decodeIfJson($copied[$id]) : $copied[$id];

            if ($row['content'] || $row['title'] !== null) {
                Db::update(Table::ELEMENTS_SITES, [
                    'title' => $row['title'],
                    'content' => (is_array($content) ? $content : []) + $row['content'] ?: null,
                ], ['id' => $id], updateTimestamp: false, db: $this->db);
            }
        }
    }

    /**
     * Purchased tickets are only on the primary site. When another site became the primary one after the upgrade, Craft moved
     * them to it, but not their rows in the old table, which it only matches on the same site. This moves them too, and returns
     * the purchased tickets that can be copied.
     */
    private function _matchSites(array $rows): array
    {
        $contentRows = (new Query())
            ->select(['id', 'elementId', 'siteId'])
            ->from('{{%content}}')
            ->where(['elementId' => array_column($rows, 'elementId')])
            ->orderBy(['id' => SORT_ASC])
            ->all($this->db);

        $siteIds = array_column($rows, 'siteId', 'elementId');
        $contentSiteIds = [];

        foreach ($contentRows as $contentRow) {
            $contentSiteIds[$contentRow['elementId']][$contentRow['id']] = (int)$contentRow['siteId'];
        }

        $moves = [];
        $uncertainIds = [];

        foreach ($contentSiteIds as $elementId => $oldSiteIds) {
            if (in_array((int)$siteIds[$elementId], $oldSiteIds, true)) {
                continue;
            }

            if (count($oldSiteIds) === 1) {
                $moves[$siteIds[$elementId]][] = array_key_first($oldSiteIds);
            } else {
                $uncertainIds[$elementId] = $elementId;
            }
        }

        if ($uncertainIds) {
            Craft::warning('Skipped copying Events 2 details to purchased tickets that have them for several other sites: ' . implode(', ', $uncertainIds) . '.', __METHOD__);
        }

        foreach ($moves as $siteId => $contentIds) {
            $this->update('{{%content}}', ['siteId' => $siteId], ['id' => $contentIds], updateTimestamp: false);
        }

        return array_filter($rows, fn($row) => !isset($uncertainIds[$row['elementId']]));
    }
}
