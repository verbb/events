<?php
namespace verbb\events\migrations;

use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

use Craft;
use craft\db\Migration;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\Json;

use yii\db\Expression;

class m261209_000002_link_upgraded_purchased_tickets extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        if (
            !$this->db->tableExists('{{%events_purchased_tickets}}') ||
            !$this->db->tableExists('{{%events_ticket_types}}') ||
            !$this->db->tableExists('{{%events_tickets}}') ||
            !$this->db->columnExists('{{%events_purchased_tickets}}', 'legacyTicketId') ||
            !$this->db->columnExists('{{%events_ticket_types}}', 'legacyTicketId')
        ) {
            return true;
        }

        // The Events 2 upgrade only generated tickets for events that were live on the primary site, so purchases of
        // other events kept their session and ticket type but lost their ticket. Find each session and ticket type
        // those purchases still need a ticket for.
        $pairs = (new Query())
            ->select(['pt.sessionId', 'pt.ticketTypeId', 'tt.legacyTicketId', 'tt.legacyTicketTypeId'])
            ->distinct()
            ->from(['pt' => '{{%events_purchased_tickets}}'])
            ->innerJoin(['tt' => '{{%events_ticket_types}}'], '[[tt.id]] = [[pt.ticketTypeId]]')
            ->where(['pt.ticketId' => null])
            ->andWhere(['not', ['pt.legacyTicketId' => null]])
            ->andWhere(['not', ['pt.sessionId' => null]])
            ->andWhere(['not', ['tt.legacyTicketId' => null]])
            ->all();

        foreach ($pairs as $pair) {
            $session = Session::find()->id($pair['sessionId'])->status(null)->site('*')->unique()->one();
            $ticketType = TicketType::find()->id($pair['ticketTypeId'])->status(null)->site('*')->unique()->one();

            if (!$session || !$ticketType) {
                continue;
            }

            // Events in the trash are left alone, as the upgrade itself doesn't generate tickets for them
            $event = Event::find()->id($session->primaryOwnerId)->status(null)->site('*')->unique()->one();

            if (!$event) {
                continue;
            }

            // An admin saving the event since the upgrade may already have generated the ticket, just without the links
            $ticket = Ticket::find()
                ->eventId($event->id)
                ->sessionId($session->id)
                ->typeId($ticketType->id)
                ->status(null)
                ->site('*')
                ->unique()
                ->one();

            if (!$ticket) {
                // A new ticket looks its event up on the primary site, so it can't be saved for an event that has no
                // primary-site row, for example where the primary site was later removed from the event type. Leave
                // those purchases unlinked rather than stop the update.
                $onPrimarySite = Event::find()
                    ->id($event->id)
                    ->siteId(Craft::$app->getSites()->getPrimarySite()->id)
                    ->status(null)
                    ->exists();

                if (!$onPrimarySite) {
                    Craft::warning("Skipped linking upgraded purchased tickets for event {$event->id}, session {$session->id} and ticket type {$ticketType->id}, as the event isn't on the primary site.", __METHOD__);

                    continue;
                }

                $ticket = new Ticket([
                    'eventId' => $event->id,
                    'sessionId' => $session->id,
                    'typeId' => $ticketType->id,
                    'enabled' => $session->enabled && $ticketType->enabled,
                ]);

                // A ticket that fails validation leaves its purchases unlinked, as they were, rather than stop the update
                if (!Craft::$app->getElements()->saveElement($ticket)) {
                    Craft::warning("Skipped linking upgraded purchased tickets for event {$event->id}, session {$session->id} and ticket type {$ticketType->id}, as the ticket couldn't be saved: " . Json::encode($ticket->getErrors()), __METHOD__);

                    continue;
                }
            }

            $this->update('{{%events_tickets}}', [
                'legacyTicketId' => $pair['legacyTicketId'],
                'legacyTicketTypeId' => $pair['legacyTicketTypeId'],
            ], ['id' => $ticket->id, 'legacyTicketId' => null]);

            $purchasedTicketIds = (new Query())
                ->select(['id'])
                ->from('{{%events_purchased_tickets}}')
                ->where([
                    'ticketId' => null,
                    'sessionId' => $session->id,
                    'ticketTypeId' => $ticketType->id,
                ])
                ->andWhere(['not', ['legacyTicketId' => null]])
                ->column();

            $this->update('{{%events_purchased_tickets}}', ['ticketId' => $ticket->id], ['id' => $purchasedTicketIds]);
            $this->update('{{%commerce_lineitems}}', ['purchasableId' => $ticket->id], ['purchasableId' => (int)$pair['legacyTicketId']]);

            // The type's capacity was set while none of these purchases counted against it, so linking them would
            // take their seats away a second time. If the event has one session, add the newly linked active purchases
            // to the capacity, which leaves the same seats on sale as before this migration. Only the purchases Events
            // 3 counts against capacity are added: trashed, disabled and cancelled ones (including Events 2 purchases
            // restored as cancelled) don't take a seat. A null capacity is unlimited and stays that way.
            $activePurchasesQuery = (new Query())
                ->from(['pt' => '{{%events_purchased_tickets}}'])
                ->innerJoin(['el' => Table::ELEMENTS], '[[el.id]] = [[pt.id]]')
                ->where([
                    'pt.id' => $purchasedTicketIds,
                    'el.dateDeleted' => null,
                    'el.enabled' => true,
                ]);

            if ($this->db->columnExists('{{%events_purchased_tickets}}', 'reservationStatus')) {
                $activePurchasesQuery->andWhere(['pt.reservationStatus' => PurchasedTicket::RESERVATION_STATUS_ACTIVE]);
            }

            $activePurchases = (int)$activePurchasesQuery->count('*');

            if ($activePurchases > 0 && $ticketType->capacity !== null) {
                // The capacity applies to each session, but these purchases only take seats from this one. Raising it for an
                // event that's since been given more sessions would oversell the others, including any that are disabled.
                if (Session::find()->eventId($event->id)->status(null)->site('*')->unique()->count() > 1) {
                    Craft::warning("Linked upgraded purchased tickets for event {$event->id} and session {$session->id} without raising the capacity of ticket type {$ticketType->id}, as the event has more than one session. The session may have fewer seats left than before.", __METHOD__);

                    continue;
                }

                $this->update('{{%events_ticket_types}}', [
                    'capacity' => new Expression('[[capacity]] + :purchases', [':purchases' => $activePurchases]),
                ], ['id' => $ticketType->id]);
            }
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261209_000002_link_upgraded_purchased_tickets cannot be reverted.\n";

        return false;
    }
}
