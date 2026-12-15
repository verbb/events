<?php
namespace verbb\events\helpers;

use verbb\events\Events;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Ticket;

use Craft;
use craft\db\Query;
use craft\db\Table;

use craft\commerce\elements\Order;
use craft\commerce\enums\LineItemType;
use craft\commerce\models\OrderNotice;
use craft\commerce\records\OrderNotice as OrderNoticeRecord;

use yii\db\Expression;

use RuntimeException;
use Throwable;

class TicketCapacity
{
    // Static Methods
    // =========================================================================

    public static function getOrderErrors(Order $order): array
    {
        if ($order->isCompleted) {
            return [];
        }

        $lines = self::_ticketLines($order);

        if (!$lines) {
            return [];
        }

        $state = self::_state(array_map(static fn($line) => $line->getPurchasable(), $lines));

        return self::_errors($lines, $state);
    }

    public static function allocateOrder(Order $order): bool
    {
        $lines = self::_ticketLines($order);

        if (!$lines) {
            return true;
        }

        $transaction = Craft::$app->getDb()->beginTransaction();

        try {
            if (!$order->id || array_filter($lines, static fn($line) => !$line->id)) {
                throw new RuntimeException('Save the order and its line items before allocating tickets.');
            }

            $tickets = array_map(static fn($line) => $line->getPurchasable(), $lines);
            $eventIds = array_map(static fn($ticket) => $ticket->eventId, $tickets);
            self::lockEvents($eventIds);
            $issued = [];

            // Released reservations still count as issued when completion is replayed. Commerce completes each line
            // item separately, so check this order's own purchases before reading the events' capacity.
            foreach (self::_rows((new Query())
                ->select(['pt.lineItemId'])
                ->from(['pt' => '{{%events_purchased_tickets}}'])
                ->innerJoin(['el' => Table::ELEMENTS], '[[el.id]] = [[pt.id]]')
                ->where(['pt.eventId' => array_unique($eventIds), 'pt.orderId' => $order->id])
                ->orderBy(['pt.id' => SORT_ASC]), true) as $reservation) {
                $id = (int)$reservation['lineItemId'];
                $issued[$id] = ($issued[$id] ?? 0) + 1;
            }

            if ($issued) {
                foreach ($lines as $line) {
                    if (($issued[$line->id] ?? 0) !== $line->qty) {
                        throw new RuntimeException('The order has a partial ticket allocation that requires review.');
                    }
                }

                $transaction->commit();
                self::_clearAllocationNotice($order);

                return true;
            }

            $state = self::_state($tickets, true);

            if (self::_errors($lines, $state)) {
                throw new RuntimeException('The remaining event or session capacity no longer covers this order.');
            }

            foreach ($lines as $line) {
                $ticket = $line->getPurchasable();
                $metadata = $state['metadata'][$ticket->id];

                for ($i = 0; $i < $line->qty; $i++) {
                    $purchase = new PurchasedTicket([
                        'eventId' => (int)$metadata['eventId'],
                        'sessionId' => (int)$metadata['sessionId'],
                        'ticketId' => $ticket->id,
                        'ticketTypeId' => (int)$metadata['typeId'],
                        'orderId' => $order->id,
                        'lineItemId' => $line->id,
                        'seats' => max(1, (int)$metadata['seatsPerTicket']),
                    ]);

                    // Purchased tickets use the ticket type's field layout, so they start with its values. Line item
                    // options (such as attendee details) are applied over them.
                    if ($ticketType = $ticket->getType()) {
                        $purchase->setFieldValues($ticketType->getSerializedFieldValues());
                    }

                    foreach ($line->options as $option => $value) {
                        try {
                            $purchase->setFieldValue($option, $value);
                        } catch (Throwable) {
                            continue;
                        }
                    }

                    if (!Craft::$app->getElements()->saveElement($purchase, false)) {
                        throw new RuntimeException('A purchased ticket could not be saved.');
                    }
                }
            }

            $transaction->commit();
            self::_clearAllocationNotice($order);

            return true;
        } catch (Throwable $e) {
            if ($transaction->getIsActive()) {
                $transaction->rollBack();
            }

            // A gateway may already have accepted payment. Keep that record and flag fulfillment.
            self::_allocationNotice($order);
            Events::error('Ticket allocation failed for order ' . $order->id . ': ' . $e->getMessage());

            return false;
        }
    }

    public static function canRestore(PurchasedTicket $purchase, bool $lock = false): bool
    {
        $ticket = $purchase->getTicket();

        if (!$ticket) {
            return false;
        }

        $state = self::_state([$ticket], $lock);

        // A purchased ticket takes back the seats it was sold with, whatever its ticket type's Seats Per Ticket is now
        return self::_fits([$ticket->id => 1], $state, $purchase->seats);
    }

    /**
     * Returns whether a purchased ticket fits the ticket it's being moved to. The seats it holds where it's stored now
     * are set aside, so it can move within a full session or event.
     */
    public static function canMove(PurchasedTicket $purchase, bool $lock = false): bool
    {
        $ticket = $purchase->getTicket();

        // A script may set only `ticketId`, leaving the ticket loaded before
        if ($ticket && $ticket->id !== (int)$purchase->ticketId) {
            $ticket = Ticket::find()->id($purchase->ticketId)->status(null)->one();
        }

        if (!$ticket || !$purchase->id) {
            return false;
        }

        // PostgreSQL can't lock the nullable side of an outer join, so only lock the purchased ticket's own rows
        $stored = self::_rows((new Query())
            ->select(['pt.eventId', 'pt.sessionId', 'pt.ticketId', 'pt.ticketTypeId', 'pt.seats', 'pt.reservationStatus', 'el.enabled', 'el.dateDeleted'])
            ->from(['pt' => '{{%events_purchased_tickets}}'])
            ->innerJoin(['el' => Table::ELEMENTS], '[[el.id]] = [[pt.id]]')
            ->where(['pt.id' => $purchase->id]), $lock)[0] ?? null;
        $state = self::_state([$ticket], $lock);

        // Take back the seats it holds now, counted as `_used()` counts them
        if ($stored && $stored['reservationStatus'] === PurchasedTicket::RESERVATION_STATUS_ACTIVE && $stored['enabled'] && $stored['dateDeleted'] === null) {
            $seats = $stored['seats'] !== null ? (int)$stored['seats'] : max(1, (int)(new Query())
                ->select(['seatsPerTicket'])
                ->from('{{%events_ticket_types}}')
                ->where(['id' => $stored['ticketTypeId']])
                ->scalar());

            foreach (['eventId', 'sessionId', 'ticketId'] as $key) {
                $id = (int)$stored[$key];

                if (isset($state['used'][$key][$id])) {
                    $state['used'][$key][$id] = max(0, $state['used'][$key][$id] - $seats);
                }
            }
        }

        // It takes the seats of the ticket type it's moving to, which `PurchasedTicket::beforeSave()` has already set
        return self::_fits([$ticket->id => 1], $state, $purchase->seats);
    }

    /**
     * Forgets the used seats memoised for cart validation. `PurchasedTickets::clearCountCaches()` calls this.
     */
    public static function clearCache(): void
    {
        self::$_used = [];
    }

    public static function lockEvents(array $ids): void
    {
        $ids = array_unique(array_map('intval', $ids));
        sort($ids, SORT_NUMERIC);
        $db = Craft::$app->getDb();

        foreach ($ids as $id) {
            // An unchanged write also detects stale PostgreSQL repeatable-read snapshots.
            $db->createCommand()->update('{{%events_events}}', ['capacity' => new Expression('[[capacity]]')], ['id' => $id])->execute();
        }
    }

    private static function _ticketLines(Order $order): array
    {
        return array_values(array_filter($order->getLineItems(), static function($line): bool {
            // Custom line-item types were introduced in Commerce 5.1.
            if (enum_exists(LineItemType::class) && $line->type !== LineItemType::Purchasable) {
                return false;
            }

            return $line->getPurchasable() instanceof Ticket;
        }));
    }

    private static function _rows(Query $query, bool $lock): array
    {
        $command = $query->createCommand();

        if ($lock) {
            $params = $command->params;
            $command->setSql($command->getSql() . ' FOR UPDATE')->bindValues($params);
        }

        return $command->noCache()->queryAll();
    }

    private static function _state(array $tickets, bool $lock = false): array
    {
        $eventIds = array_unique(array_map(static fn($ticket) => $ticket->eventId, $tickets));
        $rows = self::_rows((new Query())
            ->select(['t.id', 't.eventId', 't.sessionId', 't.typeId', 'ticketCapacity' => 'tt.capacity', 'tt.seatsPerTicket', 'sessionCapacity' => 's.capacity', 'eventCapacity' => 'e.capacity'])
            ->from(['t' => '{{%events_tickets}}'])
            ->innerJoin(['tt' => '{{%events_ticket_types}}'], '[[tt.id]] = [[t.typeId]]')
            ->innerJoin(['s' => '{{%events_sessions}}'], '[[s.id]] = [[t.sessionId]]')
            ->innerJoin(['e' => '{{%events_events}}'], '[[e.id]] = [[t.eventId]]')
            ->where(['t.id' => array_map(static fn($ticket) => $ticket->id, $tickets), 't.eventId' => $eventIds])
            ->orderBy(['t.id' => SORT_ASC]), $lock);
        $metadata = [];

        foreach ($rows as $row) {
            $metadata[(int)$row['id']] = $row;
        }

        // Locked reads always see current purchases. Unlocked ones run for every ticket line each time a cart is
        // validated, so they share one result until an Events element changes. They only advise the customer, as
        // allocation repeats the check under lock.
        if ($lock) {
            $used = self::_used($eventIds, true);
        } else {
            $key = array_map('intval', $eventIds);
            sort($key, SORT_NUMERIC);
            $key = implode(',', $key);
            $used = self::$_used[$key] ?? self::_used($eventIds, false);

            // Nothing read inside a transaction is kept, because it may still roll back.
            if (Craft::$app->getDb()->getTransaction() === null) {
                self::$_used[$key] = $used;
            }
        }

        return compact('metadata', 'used');
    }

    private static function _used(array $eventIds, bool $lock): array
    {
        $reservations = (new Query())
            ->from(['pt' => '{{%events_purchased_tickets}}'])
            ->innerJoin(['el' => Table::ELEMENTS], '[[el.id]] = [[pt.id]]')
            ->where(['pt.eventId' => $eventIds]);
        $pt = 'pt';
        $el = 'el';

        // PostgreSQL can't lock a grouped query, so lock the same rows in a subquery and group that.
        if ($lock && Craft::$app->getDb()->getIsPgsql()) {
            $command = $reservations->select(['pt.eventId', 'pt.sessionId', 'pt.ticketId', 'pt.ticketTypeId', 'pt.seats', 'pt.reservationStatus', 'el.enabled', 'el.dateDeleted'])->createCommand();
            $reservations = (new Query())->from(['r' => '(' . $command->getSql() . ' FOR UPDATE)'])->addParams($command->params);
            $pt = $el = 'r';
            $lock = false;
        }

        // Add up the seats active purchases hold per pool in the database rather than loading every purchase row.
        // Purchases without stored seats (added directly to the database) use their ticket type's current value.
        $active = "[[$pt.reservationStatus]] = :activeReservation AND [[$el.enabled]] = TRUE AND [[$el.dateDeleted]] IS NULL";
        $rows = self::_rows($reservations
            ->select([
                "$pt.eventId",
                "$pt.sessionId",
                "$pt.ticketId",
                "$pt.ticketTypeId",
                'seats' => new Expression("SUM(CASE WHEN $active THEN COALESCE([[$pt.seats]], 0) ELSE 0 END)"),
                'unweighted' => new Expression("SUM(CASE WHEN $active AND [[$pt.seats]] IS NULL THEN 1 ELSE 0 END)"),
            ])
            ->addParams([':activeReservation' => PurchasedTicket::RESERVATION_STATUS_ACTIVE])
            ->groupBy(["$pt.eventId", "$pt.sessionId", "$pt.ticketId", "$pt.ticketTypeId"]), $lock);
        $weights = [];
        $unweightedTypeIds = array_column(array_filter($rows, static fn($row) => (int)$row['unweighted'] > 0), 'ticketTypeId');

        if ($unweightedTypeIds) {
            foreach (self::_rows((new Query())->select(['id', 'seatsPerTicket'])->from('{{%events_ticket_types}}')->where(['id' => array_values(array_unique($unweightedTypeIds))])->orderBy(['id' => SORT_ASC]), $lock) as $row) {
                $weights[(int)$row['id']] = max(1, (int)$row['seatsPerTicket']);
            }
        }

        $used = ['eventId' => [], 'sessionId' => [], 'ticketId' => []];

        foreach ($rows as $row) {
            $seats = (int)$row['seats'] + (int)$row['unweighted'] * ($weights[(int)$row['ticketTypeId']] ?? 1);

            if (!$seats) {
                continue;
            }

            foreach ($used as $key => $counts) {
                $id = (int)$row[$key];
                $used[$key][$id] = ($counts[$id] ?? 0) + $seats;
            }
        }

        return $used;
    }

    private static function _errors(array $lines, array $state): array
    {
        $quantities = [];

        foreach ($lines as $line) {
            $id = $line->purchasableId;
            $quantities[$id] = ($quantities[$id] ?? 0) + $line->qty;
        }

        return self::_fits($quantities, $state) ? [] : [Craft::t('events', 'There are not enough remaining seats for all tickets in this order. Please update your cart.')];
    }

    private static function _fits(array $quantities, array $state, ?int $seatsPerTicket = null): bool
    {
        $demand = ['eventId' => [], 'sessionId' => [], 'ticketId' => []];
        $limits = $demand;

        foreach ($quantities as $id => $quantity) {
            $row = $state['metadata'][$id] ?? null;

            if (!$row || $quantity < 0) {
                return false;
            }

            $seats = $quantity * max(1, $seatsPerTicket ?? (int)$row['seatsPerTicket']);

            foreach (['eventId' => 'eventCapacity', 'sessionId' => 'sessionCapacity', 'ticketId' => 'ticketCapacity'] as $key => $limit) {
                $poolId = (int)($key === 'ticketId' ? $id : $row[$key]);
                $demand[$key][$poolId] = ($demand[$key][$poolId] ?? 0) + $seats;
                $limits[$key][$poolId] = $row[$limit];
            }
        }

        foreach ($demand as $key => $pools) {
            foreach ($pools as $id => $seats) {
                $limit = $limits[$key][$id];

                if ($limit !== null && $limit !== '' && $seats > max(0, (int)$limit - ($state['used'][$key][$id] ?? 0))) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function _allocationNotice(Order $order): void
    {
        $type = 'eventsTicketAllocation';
        $message = Craft::t('events', 'Event tickets could not be allocated for this order. Review ticket availability and arrange fulfillment or a refund before confirming attendance.');
        $record = $order->id ? OrderNoticeRecord::findOne(['orderId' => $order->id, 'type' => $type]) : null;
        $record ??= new OrderNoticeRecord();
        $record->setAttributes(['orderId' => $order->id, 'type' => $type, 'attribute' => 'lineItems', 'message' => $message], false);

        // Admin-only notices were added in Commerce 5.7; older versions use a normal notice.
        if ($record->hasAttribute('noticeType')) {
            $record->setAttribute('noticeType', 'admin');
        }

        if ($order->id) {
            $record->save(false);
        }

        $notice = new OrderNotice(['id' => $record->id, 'type' => $type, 'attribute' => 'lineItems', 'message' => $message]);

        if (method_exists($notice, 'setNoticeType')) {
            $notice->setNoticeType('admin');
        }

        $order->addNotice($notice);
    }

    private static function _clearAllocationNotice(Order $order): void
    {
        OrderNoticeRecord::deleteAll(['orderId' => $order->id, 'type' => 'eventsTicketAllocation']);
        $notice = new OrderNotice();

        if (method_exists($notice, 'setNoticeType')) {
            $notice->setNoticeType('admin');
            $order->clearNotices('eventsTicketAllocation', null, $notice->getNoticeType());
        } else {
            $order->clearNotices('eventsTicketAllocation');
        }
    }


    // Properties
    // =========================================================================

    private static array $_used = [];
}
