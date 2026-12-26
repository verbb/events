<?php
namespace verbb\events\migrations;

use verbb\events\elements\PurchasedTicket;

use Craft;
use craft\db\Migration;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\Db;
use craft\helpers\Json;

class m261225_000300_move_upgraded_field_values extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        if (
            !$this->db->tableExists('{{%events_legacy_ticket_types}}') ||
            !$this->db->columnExists('{{%events_purchased_tickets}}', 'legacyTicketId')
        ) {
            return true;
        }

        // Events 2 had a field layout for each ticket type, and Events 3 has one for all of an event type's ticket types.
        // Field values are stored by the field's ID in its layout, so where several ticket types had the same field, only
        // one of them has its purchased tickets' values under the ID that's still used. Move the others to it.
        $legacyHandles = [];

        foreach ((new Query())->select(['fieldLayoutId'])->distinct()->from('{{%events_legacy_ticket_types}}')->column() as $fieldLayoutId) {
            $legacyHandles += array_flip($this->_getFieldUids($fieldLayoutId));
        }

        $ticketTypes = (new Query())
            ->select(['purchasedTickets.ticketTypeId', 'eventTypes.ticketTypeFieldLayoutId', 'eventTypes.handle'])
            ->distinct()
            ->from(['purchasedTickets' => '{{%events_purchased_tickets}}'])
            ->innerJoin(['ticketTypes' => '{{%events_ticket_types}}'], '[[ticketTypes.id]] = [[purchasedTickets.ticketTypeId]]')
            ->innerJoin(['events' => '{{%events_events}}'], '[[events.id]] = [[ticketTypes.primaryOwnerId]]')
            ->innerJoin(['eventTypes' => '{{%events_event_types}}'], '[[eventTypes.id]] = [[events.typeId]]')
            ->where(['not', ['purchasedTickets.legacyTicketId' => null]])
            ->all();

        $hidden = [];

        foreach ($ticketTypes as $ticketType) {
            $uids = $this->_getFieldUids($ticketType['ticketTypeFieldLayoutId']);
            $oldHandles = array_diff_key($legacyHandles, array_flip($uids));

            foreach ($this->_getContent($ticketType['ticketTypeId']) as $id => $content) {
                $newContent = $content;

                foreach (array_intersect_key($oldHandles, $content) as $uid => $handle) {
                    $newUid = $uids[$handle] ?? null;

                    if (!$newUid) {
                        $hidden[$ticketType['handle']][$handle] = ($hidden[$ticketType['handle']][$handle] ?? 0) + 1;
                    } elseif (in_array($content[$newUid] ?? null, [null, '', []], true)) {
                        // Anything already there was entered since the upgrade, so it stays. A blank is only what the
                        // purchased ticket's edit page saved while the old value was hidden
                        $newContent[$newUid] = $content[$uid];
                        unset($newContent[$uid]);
                    }
                }

                if ($newContent !== $content) {
                    Db::update(Table::ELEMENTS_SITES, ['content' => $newContent], ['id' => $id], updateTimestamp: false, db: $this->db);
                }
            }
        }

        // The upgrade used to leave out fields that only some of the ticket types had. Adding one back is up to an admin
        foreach ($hidden as $eventType => $fields) {
            foreach ($fields as $field => $count) {
                Craft::warning("The ticket type field layout of the “{$eventType}” event type doesn’t have the “{$field}” field, but purchased tickets from Events 2 have values for it ({$count} found). They’re still stored, but resaving the purchased tickets removes them.", __METHOD__);
            }
        }

        // Such as when an admin has deleted the ticket type since, so nothing says which fields these had
        $query = (new Query())
            ->select(['id'])
            ->from('{{%events_purchased_tickets}}')
            ->where(['ticketTypeId' => null])
            ->andWhere(['not', ['legacyTicketId' => null]]);

        foreach (array_chunk($query->column(), 500) as $ids) {
            Craft::warning('Skipped moving the field values of purchased tickets from Events 2 that no longer have a ticket type: ' . implode(', ', $ids) . '.', __METHOD__);
        }

        Craft::$app->getElements()->invalidateCachesForElementType(PurchasedTicket::class);

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261225_000300_move_upgraded_field_values cannot be reverted.\n";

        return false;
    }


    // Private Methods
    // =========================================================================

    private function _getFieldUids(int|string|null $fieldLayoutId): array
    {
        $fieldLayout = $fieldLayoutId ? Craft::$app->getFields()->getLayoutById((int)$fieldLayoutId) : null;
        $uids = [];

        foreach ($fieldLayout?->getCustomFieldElements() ?? [] as $element) {
            $uids[$element->getField()->handle] = $element->uid;
        }

        return $uids;
    }

    private function _getContent(int|string $ticketTypeId): array
    {
        $content = (new Query())
            ->select(['elementsSites.id', 'elementsSites.content'])
            ->from(['elementsSites' => Table::ELEMENTS_SITES])
            ->innerJoin(['purchasedTickets' => '{{%events_purchased_tickets}}'], '[[purchasedTickets.id]] = [[elementsSites.elementId]]')
            ->where(['purchasedTickets.ticketTypeId' => $ticketTypeId])
            ->andWhere(['not', ['purchasedTickets.legacyTicketId' => null]])
            ->andWhere(['not', ['elementsSites.content' => null]])
            ->pairs();

        return array_map(fn($value) => Json::decodeIfJson($value) ?: [], $content);
    }
}
