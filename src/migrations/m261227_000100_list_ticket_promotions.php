<?php
namespace verbb\events\migrations;

use verbb\events\elements\LegacyTicket;

use Craft;
use craft\db\Migration;
use craft\db\Query;
use craft\db\Table;

class m261227_000100_list_ticket_promotions extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        // The Events 2 upgrade used to leave Commerce discounts and sales on the old tickets, so ones limited to certain tickets
        // stopped applying. It moves them now. On a site that's already upgraded that would change what customers pay, and there
        // may be a replacement by now, so only say which ones they are.
        foreach (['discount' => 'discounts', 'sale' => 'sales'] as $type => $label) {
            if (!$this->db->tableExists("{{%commerce_{$type}_purchasables}}")) {
                continue;
            }

            // Go by the old tickets themselves, as not every new ticket has a link to its old one
            $promotions = (new Query())
                ->select(['promotions.id', 'promotions.name'])
                ->distinct()
                ->from(['promotions' => "{{%commerce_$label}}"])
                ->innerJoin(['purchasables' => "{{%commerce_{$type}_purchasables}}"], "[[purchasables.{$type}Id]] = [[promotions.id]]")
                ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[purchasables.purchasableId]]')
                ->where(['elements.type' => LegacyTicket::class, 'elements.dateDeleted' => null])
                ->orderBy(['promotions.id' => SORT_ASC])
                ->all($this->db);

            $names = array_map(fn($promotion) => "“{$promotion['name']}” (ID {$promotion['id']})", $promotions);

            if ($names) {
                $message = "These Commerce $label are limited to tickets from Events 2, so they haven’t applied to those tickets since the upgrade. To use one again, open it, choose the tickets and save it: " . implode(', ', $names) . '.';

                echo "    > $message\n";
                Craft::warning($message, __METHOD__);
            }
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261227_000100_list_ticket_promotions cannot be reverted.\n";

        return false;
    }
}
