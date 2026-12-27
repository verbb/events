<?php
namespace verbb\events\services;

use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\events\PurchasedTicketEvent;
use verbb\events\helpers\ParentElements;
use verbb\events\helpers\TicketCapacity;
use verbb\events\helpers\TicketLineItems;
use verbb\events\Events;
use verbb\events\records\PurchasedTicket as PurchasedTicketRecord;

use Craft;
use craft\base\ElementInterface;
use craft\commerce\elements\Order;
use craft\commerce\events\OrderStatusEvent;
use craft\commerce\events\RefundTransactionEvent;
use craft\commerce\models\LineItem;
use craft\commerce\models\Transaction;
use craft\commerce\records\Transaction as TransactionRecord;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\events\ModelEvent;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Queue;
use craft\queue\jobs\UpdateSearchIndex;

use yii\base\Component;
use yii\base\Event;
use yii\db\Expression;

use DateTime;
use Throwable;

class PurchasedTickets extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_BEFORE_CHECK_IN = 'beforeCheckIn';
    public const EVENT_AFTER_CHECK_IN = 'afterCheckIn';
    public const EVENT_BEFORE_CHECK_OUT = 'beforeCheckOut';
    public const EVENT_AFTER_CHECK_OUT = 'afterCheckOut';
    public const EVENT_BEFORE_CANCEL = 'beforeCancel';
    public const EVENT_AFTER_CANCEL = 'afterCancel';
    public const EVENT_BEFORE_RESTORE = 'beforeRestore';
    public const EVENT_AFTER_RESTORE = 'afterRestore';


    // Properties
    // =========================================================================

    private array $_counts = [];
    private array $_deletingOrderPurchasedTicketIds = [];
    private array $_changedOrderReferences = [];


    // Public Methods
    // =========================================================================

    public function getPurchasedTicketById(int $id, $siteId = null): ?PurchasedTicket
    {
        return Craft::$app->getElements()->getElementById($id, PurchasedTicket::class, $siteId);
    }

    public function getPurchasedSeatsCountForEvent(int $eventId): int
    {
        if (!$eventId) {
            return 0;
        }

        $total = $this->_purchasedSeatsCountQuery(['eventId' => $eventId])->scalar();

        return (int)($total ?? 0);
    }

    public function getCancelledSeatsCountForEvent(int $eventId): int
    {
        if (!$eventId) {
            return 0;
        }

        $total = $this->_cancelledSeatsCountQuery(['eventId' => $eventId])->scalar();

        return (int)($total ?? 0);
    }

    public function getPurchasedSeatsCountForSession(int $sessionId): int
    {
        if (!$sessionId) {
            return 0;
        }

        $total = $this->_purchasedSeatsCountQuery(['sessionId' => $sessionId])->scalar();

        return (int)($total ?? 0);
    }

    public function getPurchasedTicketElementCountForTicket(?int $ticketId, bool $includeInactive = false): int
    {
        if (!$ticketId) {
            return 0;
        }

        if ($includeInactive) {
            return PurchasedTicket::find()
                ->ticketId($ticketId)
                ->trashed(null)
                ->status(null)
                ->count();
        }

        return (int)$this->_activePurchasedTicketElementsQuery()
            ->andWhere(['pt.ticketId' => $ticketId])
            ->count('*');
    }

    /**
     * Returns how many purchased tickets a session has, including disabled and cancelled ones. Purchased tickets in the
     * trash don't count.
     */
    public function getPurchasedTicketElementCountForSession(int $sessionId): int
    {
        return (int)(new Query())
            ->from(['pt' => PurchasedTicketRecord::tableName()])
            ->innerJoin(['el' => CraftTable::ELEMENTS], '[[el.id]] = [[pt.id]]')
            ->where(['pt.sessionId' => $sessionId, 'el.dateDeleted' => null])
            ->count('*');
    }

    /**
     * Returns the purchased tickets for each session in a recurring session's series, keyed by session ID and counted as
     * `getPurchasedTicketElementCountForSession()` does. Sessions without any are left out.
     *
     * @internal
     */
    public function getPurchasedTicketElementCountsForSeries(Session $session): array
    {
        $sessionIds = Session::find()
            ->groupUid($session->groupUid)
            ->ownerId($session->getOwnerId())
            ->siteId($session->siteId)
            ->status(null)
            ->drafts(null)
            ->provisionalDrafts(null)
            ->ids();

        return array_map('intval', (new Query())
            ->select(['pt.sessionId', 'total' => new Expression('COUNT(*)')])
            ->from(['pt' => PurchasedTicketRecord::tableName()])
            ->innerJoin(['el' => CraftTable::ELEMENTS], '[[el.id]] = [[pt.id]]')
            ->where(['pt.sessionId' => $sessionIds, 'el.dateDeleted' => null])
            ->groupBy(['pt.sessionId'])
            ->pairs());
    }

    /**
     * Returns the active purchase counts for several tickets, keyed by ticket ID. Tickets without any are left out.
     *
     * @internal
     */
    public function getPurchasedTicketElementCountsForTickets(array $ticketIds): array
    {
        if (!$ticketIds) {
            return [];
        }

        return array_map('intval', $this->_activePurchasedTicketElementsQuery()
            ->select(['pt.ticketId', 'total' => new Expression('COUNT(*)')])
            ->andWhere(['pt.ticketId' => $ticketIds])
            ->groupBy(['pt.ticketId'])
            ->pairs());
    }

    /**
     * Returns the purchased seats for a ticket (`ticketId`), session (`sessionId`) or event (`eventId`). Unknown counts
     * are loaded together with the rest of the element's query result, as lazy eager loading would, and kept outside
     * database transactions until `clearCountCaches()`. The single-ID methods above always query.
     *
     * @internal
     */
    public function getMemoisedCount(string $column, ElementInterface $element): int
    {
        if (!$element->id) {
            return 0;
        }

        if (isset($this->_counts[$column][$element->id])) {
            return $this->_counts[$column][$element->id];
        }

        $ids = [$element->id];

        foreach ($element->elementQueryResult ?? [] as $sibling) {
            if ($sibling instanceof $element) {
                $ids[] = $sibling->id;
            }
        }

        return $this->_memoisedCounts($column, $ids)[$element->id] ?? 0;
    }

    /**
     * Returns the same counts as `getMemoisedCount()` for several IDs, for callers that don't have the elements.
     *
     * @internal
     */
    public function getMemoisedCounts(string $column, array $ids): array
    {
        return $this->_memoisedCounts($column, $ids);
    }

    /**
     * Forgets memoised purchase counts and missing parents. Events calls this whenever its elements are saved, deleted or
     * restored, and before each queue job. Call it after changing purchased tickets directly in the database.
     */
    public function clearCountCaches(): void
    {
        $this->_counts = [];
        TicketCapacity::clearCache();
        ParentElements::clearMissing();
    }

    public function cancelPurchasedTicket(PurchasedTicket $purchasedTicket, ?string $reason = null): bool
    {
        if (!$purchasedTicket->getIsActive()) {
            return false;
        }

        $event = new PurchasedTicketEvent([
            'purchasedTicket' => $purchasedTicket,
            'reason' => $reason,
        ]);
        $this->trigger(self::EVENT_BEFORE_CANCEL, $event);

        if (!$event->isValid) {
            return false;
        }

        $purchasedTicket = $event->purchasedTicket;

        $saved = Craft::$app->getDb()->transaction(function() use ($purchasedTicket, $reason) {
            if ($row = $this->_lockPurchasedTicket($purchasedTicket)) {
                // Check out a ticket that was checked in after it was loaded.
                $purchasedTicket->checkedIn = (bool)$row['checkedIn'];
                $purchasedTicket->checkedInDate = DateTimeHelper::toDateTime($row['checkedInDate']) ?: null;

                if (!$purchasedTicket->getIsActive()) {
                    return false;
                }
            }

            if ($purchasedTicket->checkedIn) {
                $this->checkOutPurchasedTicket($purchasedTicket);

                // Saving the check-out may have read an older status, in a transaction that started before this one. Go back
                // to the latest, so the cancellation is seen as a change.
                $this->_lockPurchasedTicket($purchasedTicket);
            }

            $purchasedTicket->reservationStatus = PurchasedTicket::RESERVATION_STATUS_CANCELLED;
            $purchasedTicket->cancelledAt = new DateTime();
            $purchasedTicket->cancelledReason = $reason ?: null;
            $purchasedTicket->cancelledById = Craft::$app->getUser()->getId();

            // Only the reservation changes. The ticket's fields can hold values that never passed validation, such as the
            // attendee details typed at checkout, and those mustn't keep its seat reserved. The same goes for the saves below.
            return Craft::$app->getElements()->saveElement($purchasedTicket, false);
        });

        if (!$saved) {
            return false;
        }

        $this->trigger(self::EVENT_AFTER_CANCEL, new PurchasedTicketEvent([
            'purchasedTicket' => $purchasedTicket,
            'reason' => $reason,
        ]));

        return true;
    }

    public function restorePurchasedTicket(PurchasedTicket $purchasedTicket): bool
    {
        if (!$purchasedTicket->getIsCancelled() || !$this->canRestorePurchasedTicket($purchasedTicket)) {
            return false;
        }

        $event = new PurchasedTicketEvent([
            'purchasedTicket' => $purchasedTicket,
        ]);
        $this->trigger(self::EVENT_BEFORE_RESTORE, $event);

        if (!$event->isValid) {
            return false;
        }

        $purchasedTicket = $event->purchasedTicket;
        $transaction = Craft::$app->getDb()->beginTransaction();
        $row = null;

        try {
            TicketCapacity::lockEvents([$purchasedTicket->eventId]);
            $row = $this->_lockPurchasedTicket($purchasedTicket);

            if (!$row || $row['reservationStatus'] !== PurchasedTicket::RESERVATION_STATUS_CANCELLED || !TicketCapacity::canRestore($purchasedTicket, true)) {
                $transaction->rollBack();

                if ($row) {
                    $purchasedTicket->resetReservation($row);
                }

                return false;
            }

            $purchasedTicket->reservationStatus = PurchasedTicket::RESERVATION_STATUS_ACTIVE;
            $purchasedTicket->cancelledAt = null;
            $purchasedTicket->cancelledReason = null;
            $purchasedTicket->cancelledById = null;

            if (!Craft::$app->getElements()->saveElement($purchasedTicket, false)) {
                $transaction->rollBack();
                $purchasedTicket->resetReservation($row);

                return false;
            }

            $transaction->commit();
        } catch (Throwable $e) {
            if ($transaction->getIsActive()) {
                $transaction->rollBack();
            }

            if ($row) {
                $purchasedTicket->resetReservation($row);
            }

            throw $e;
        }

        $this->trigger(self::EVENT_AFTER_RESTORE, new PurchasedTicketEvent([
            'purchasedTicket' => $purchasedTicket,
        ]));

        return true;
    }

    public function canRestorePurchasedTicket(PurchasedTicket $purchasedTicket): bool
    {
        return $purchasedTicket->getIsCancelled() && $this->canTakeSeat($purchasedTicket);
    }

    /**
     * Returns whether a purchased ticket that's cancelled or in the trash can take its seat again.
     *
     * @internal
     */
    public function canTakeSeat(PurchasedTicket $purchasedTicket): bool
    {
        // It can't take a seat again while its session is in the trash. Sessions may not be on this site.
        if ($purchasedTicket->sessionId && !Session::find()->id($purchasedTicket->sessionId)->site('*')->status(null)->exists()) {
            return false;
        }

        // A deleted order's purchased tickets come back only once the order does. A permanently deleted order leaves no
        // `orderId`, so there's nothing to wait for.
        if ($purchasedTicket->orderId && !Order::find()->id($purchasedTicket->orderId)->status(null)->exists()) {
            return false;
        }

        if (Events::$plugin->getSettings()->allowRestoreWhenOrderCancelled) {
            return TicketCapacity::canRestore($purchasedTicket);
        }

        $order = $purchasedTicket->getOrder();
        $orderStatus = $order?->getOrderStatus();
        $handles = Events::$plugin->getSettings()->releaseCapacityOrderStatusHandles;

        if ($orderStatus && in_array($orderStatus->handle, $handles, true)) {
            return false;
        }

        return TicketCapacity::canRestore($purchasedTicket);
    }

    public function cancelForOrder(Order $order, ?string $reason = null): int
    {
        $purchasedTickets = PurchasedTicket::find()
            ->orderId($order->id)
            ->reservationStatus(PurchasedTicket::RESERVATION_STATUS_ACTIVE)
            ->status(null)
            ->all();

        $cancelled = 0;

        foreach ($purchasedTickets as $purchasedTicket) {
            if ($this->cancelPurchasedTicket($purchasedTicket, $reason)) {
                $cancelled++;
            }
        }

        return $cancelled;
    }

    public function cancelForLineItem(LineItem $lineItem, ?int $qty = null, ?string $reason = null): int
    {
        // Tickets moved to another order before Events 3.5 still have the old order's line item
        $query = PurchasedTicket::find()
            ->orderId($lineItem->orderId)
            ->lineItemId($lineItem->id)
            ->reservationStatus(PurchasedTicket::RESERVATION_STATUS_ACTIVE)
            ->status(null)
            ->orderBy(['id' => SORT_ASC]);

        if ($qty !== null) {
            $query->limit($qty);
        }

        $cancelled = 0;

        foreach ($query->all() as $purchasedTicket) {
            if ($this->cancelPurchasedTicket($purchasedTicket, $reason)) {
                $cancelled++;
            }
        }

        return $cancelled;
    }

    /**
     * @return array{purchasedTicketIds: int[], purged: int, skipped: int}
     */
    public function purgeTrashedPurchasedTickets(array $options = []): array
    {
        $dryRun = $options['dryRun'] ?? false;
        $eventId = $options['eventId'] ?? null;
        $olderThanDays = $options['olderThanDays'] ?? null;

        $query = PurchasedTicket::find()
            ->trashed(true)
            ->status(null)
            ->orderBy(['elements.dateDeleted' => SORT_ASC]);

        if ($eventId) {
            $query->eventId($eventId);
        }

        $elementsService = Craft::$app->getElements();
        $purchasedTicketIds = [];
        $purged = 0;
        $skipped = 0;

        if ($olderThanDays !== null && $olderThanDays > 0) {
            $threshold = Db::prepareDateForDb(DateTimeHelper::toDateTime("-{$olderThanDays} days"));

            // Garbage collection runs this on every pass, so only load what is old enough to purge. Newer trash is
            // counted as skipped without loading it.
            $skipped = (int)(clone $query)->andWhere(['>', 'elements.dateDeleted', $threshold])->count();
            $query->andWhere(['<=', 'elements.dateDeleted', $threshold]);
        }

        foreach ($query->all() as $purchasedTicket) {
            $purchasedTicketIds[] = $purchasedTicket->id;

            if ($dryRun) {
                continue;
            }

            if ($elementsService->deleteElement($purchasedTicket, true)) {
                $purged++;
            } else {
                $skipped++;
            }
        }

        return compact('purchasedTicketIds', 'purged', 'skipped');
    }

    public function onOrderStatusChange(OrderStatusEvent $event): void
    {
        $handles = Events::$plugin->getSettings()->releaseCapacityOrderStatusHandles;

        if ($handles === []) {
            return;
        }

        $orderStatus = $event->order->getOrderStatus();

        if (!$orderStatus || !in_array($orderStatus->handle, $handles, true)) {
            return;
        }

        $this->cancelForOrder($event->order, Craft::t('events', 'Order status changed to {status}.', [
            'status' => $orderStatus->name,
        ]));
    }

    /**
     * Notes the active purchased tickets of a completed order that's about to be deleted. A permanent delete clears
     * their `orderId`, so they can't be found by order afterwards.
     */
    public function onBeforeDeleteOrder(ModelEvent $event): void
    {
        /** @var Order $order */
        $order = $event->sender;

        if (!$order->isCompleted || !$order->id) {
            return;
        }

        $this->_deletingOrderPurchasedTicketIds[$order->id] = PurchasedTicket::find()
            ->orderId($order->id)
            ->reservationStatus(PurchasedTicket::RESERVATION_STATUS_ACTIVE)
            ->status(null)
            ->ids();
    }

    /**
     * Cancels the purchased tickets of a deleted order, so they release their seats. They stay cancelled if the order is
     * restored, and staff can restore them as any other cancelled purchased ticket.
     */
    public function onAfterDeleteOrder(Event $event): void
    {
        /** @var Order $order */
        $order = $event->sender;
        $ids = $this->_deletingOrderPurchasedTicketIds[$order->id] ?? [];
        unset($this->_deletingOrderPurchasedTicketIds[$order->id]);

        if (!$ids) {
            return;
        }

        $purchasedTickets = PurchasedTicket::find()
            ->id($ids)
            ->reservationStatus(PurchasedTicket::RESERVATION_STATUS_ACTIVE)
            ->status(null)
            ->all();

        foreach ($purchasedTickets as $purchasedTicket) {
            $this->cancelPurchasedTicket($purchasedTicket, Craft::t('events', 'Order deleted.'));
        }
    }

    /**
     * Notes whether a completed order is about to get another reference, such as one edited in the control panel.
     */
    public function onBeforeSaveOrder(ModelEvent $event): void
    {
        /** @var Order $order */
        $order = $event->sender;

        if (!$order->isCompleted || !$order->id) {
            return;
        }

        $reference = (new Query())
            ->select(['reference'])
            ->from('{{%commerce_orders}}')
            ->where(['id' => $order->id])
            ->scalar();

        // The order can be saved again during its own save, once the new reference is stored. Only ever note a change here,
        // so that second save doesn't clear it.
        if ((string)$reference !== (string)$order->reference) {
            $this->_changedOrderReferences[$order->id] = true;
        }
    }

    /**
     * Purchased tickets are indexed by their order's reference, so update their indexes when it changes. Craft's job only
     * updates the index, so the purchased tickets aren't saved again. It loads all of its elements at once, so each job
     * gets a limited number of them.
     */
    public function onAfterSaveOrder(ModelEvent $event): void
    {
        /** @var Order $order */
        $order = $event->sender;
        $changed = $this->_changedOrderReferences[$order->id] ?? false;
        unset($this->_changedOrderReferences[$order->id]);

        if (!$changed) {
            return;
        }

        $ids = PurchasedTicket::find()
            ->orderId($order->id)
            ->siteId('*')
            ->status(null)
            ->ids();

        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            Queue::push(new UpdateSearchIndex([
                'elementType' => PurchasedTicket::class,
                'elementId' => $chunk,
                'fieldHandles' => [],
            ]));
        }
    }

    public function onAfterRefundTransaction(RefundTransactionEvent $event): void
    {
        if (!Events::$plugin->getSettings()->cancelPurchasedTicketsOnRefund) {
            return;
        }

        // Commerce raises this event for refunds the gateway rejected too. Only act on the statuses Commerce
        // itself treats as a refund (see `OrdersController::actionTransactionRefund()`).
        if (!in_array($event->refundTransaction->status, [TransactionRecord::STATUS_SUCCESS, TransactionRecord::STATUS_PROCESSING], true)) {
            return;
        }

        $order = $event->transaction->getOrder();

        if (!$order) {
            return;
        }

        $reason = Craft::t('events', 'Order refunded.');

        // Once the order's payments have been refunded in full (in one refund or several), everything was returned,
        // whatever discounts applied, so cancel every ticket. This is checked for the whole order, as fully refunding
        // one of several payments still leaves the others paid.
        if ($order->getTotalPaid() <= 0) {
            $this->cancelForOrder($order, $reason);

            return;
        }

        $ticketLineItems = TicketLineItems::getLineItems($order);

        if ($ticketLineItems === []) {
            return;
        }

        if (count($ticketLineItems) === 1) {
            $lineItem = $ticketLineItems[0];

            // Measure a partial refund against what the customer paid per ticket, after line discounts, not
            // the list price. A refund worth less than half a ticket cancels nothing.
            $unitPrice = $lineItem->qty > 0 ? $lineItem->getTotal() / $lineItem->qty : 0;

            if ($unitPrice > 0) {
                // Use the refund in the order's currency, like the line item. `$event->amount` is in the payment
                // currency, which differs when the customer paid in another currency.
                $qty = (int)round($event->refundTransaction->amount / $unitPrice);

                // Keep the tickets that are still paid for. Staff may have already cancelled the refunded ones, or the
                // refund may only return an overpayment, after they removed a line item or lowered its quantity.
                $unpaidQty = (int)round($this->_getUnpaidAmount($order) / $unitPrice);

                // Count tickets that were moved to another order before Events 3.5 and still have this line item, as this
                // order still paid for them. `cancelForLineItem()` never cancels those.
                $activeQty = (int)PurchasedTicket::find()
                    ->lineItemId($lineItem->id)
                    ->reservationStatus(PurchasedTicket::RESERVATION_STATUS_ACTIVE)
                    ->status(null)
                    ->count();
                $qty = min($qty, $activeQty - max(0, $lineItem->qty - $unpaidQty));

                if ($qty > 0) {
                    $this->cancelForLineItem($lineItem, $qty, $reason);
                }

                return;
            }
        }

        if ($event->amount >= $event->transaction->paymentAmount) {
            $this->cancelForOrder($order, $reason);
        }
    }

    public function checkInPurchasedTicket(PurchasedTicket $purchasedTicket): bool
    {
        if (!$purchasedTicket->id) {
            return false;
        }

        $lockName = 'events:purchased-ticket:check-in:' . $purchasedTicket->id;
        $mutex = Craft::$app->getMutex();

        if (!$mutex->acquire($lockName, 5)) {
            return false;
        }

        try {
            $purchasedTicketRecord = PurchasedTicketRecord::findOne($purchasedTicket->id);

            if (
                !$purchasedTicketRecord ||
                $purchasedTicketRecord->reservationStatus !== PurchasedTicket::RESERVATION_STATUS_ACTIVE ||
                $purchasedTicketRecord->checkedIn
            ) {
                return false;
            }

            $purchasedTicket->reservationStatus = $purchasedTicketRecord->reservationStatus;
            $purchasedTicket->checkedIn = true;
            $purchasedTicket->checkedInDate = new DateTime();

            $event = new PurchasedTicketEvent([
                'purchasedTicket' => $purchasedTicket,
            ]);
            $this->trigger(self::EVENT_BEFORE_CHECK_IN, $event);

            if (
                !$event->isValid ||
                $event->purchasedTicket->id !== $purchasedTicket->id ||
                !$event->purchasedTicket->checkedIn
            ) {
                // The edit page is shown from this same purchased ticket afterwards. Read its check-in again, as a handler
                // may have saved it.
                $this->_setCheckIn($purchasedTicket, PurchasedTicketRecord::findOne($purchasedTicket->id)?->getAttributes());

                return false;
            }

            $row = null;
            $saved = Craft::$app->getDb()->transaction(function() use ($event, &$row) {
                $row = $this->_lockPurchasedTicket($event->purchasedTicket);

                // The ticket may have been cancelled since the status check above. Its check-in isn't checked again, because
                // the mutex rules out another check-in and a `beforeCheckIn` handler may have saved this one.
                if (!$row || !$event->purchasedTicket->getIsActive()) {
                    return false;
                }

                return Craft::$app->getElements()->saveElement($event->purchasedTicket, false);
            });

            if (!$saved) {
                // A handler may have replaced the purchased ticket with another copy of it
                $this->_setCheckIn($purchasedTicket, $row);
                $this->_setCheckIn($event->purchasedTicket, $row);

                return false;
            }

            $purchasedTicket->checkedIn = $event->purchasedTicket->checkedIn;
            $purchasedTicket->checkedInDate = $event->purchasedTicket->checkedInDate;

            $this->trigger(self::EVENT_AFTER_CHECK_IN, new PurchasedTicketEvent([
                'purchasedTicket' => $event->purchasedTicket,
            ]));

            return true;
        } finally {
            $mutex->release($lockName);
        }
    }

    public function checkOutPurchasedTicket(PurchasedTicket $purchasedTicket): bool
    {
        $checkedIn = $purchasedTicket->checkedIn;
        $checkedInDate = $purchasedTicket->checkedInDate;
        $purchasedTicket->checkedIn = false;
        $purchasedTicket->checkedInDate = null;

        $event = new PurchasedTicketEvent([
            'purchasedTicket' => $purchasedTicket,
        ]);
        $this->trigger(self::EVENT_BEFORE_CHECK_OUT, $event);

        if (!$event->isValid) {
            // Keep the check-in, as a cancellation saves this same purchased ticket afterwards
            $purchasedTicket->checkedIn = $checkedIn;
            $purchasedTicket->checkedInDate = $checkedInDate;

            return false;
        }

        $row = null;
        $saved = Craft::$app->getDb()->transaction(function() use ($event, &$row) {
            // Keeps a cancellation made since the ticket was loaded.
            $row = $this->_lockPurchasedTicket($event->purchasedTicket);

            return Craft::$app->getElements()->saveElement($event->purchasedTicket, false);
        });

        if (!$saved) {
            $purchasedTicket->checkedIn = $checkedIn;
            $purchasedTicket->checkedInDate = $checkedInDate;

            // Use the stored check-in if there is one, as it may have changed since the ticket was loaded
            if ($row) {
                $this->_setCheckIn($event->purchasedTicket, $row);
            }

            return false;
        }

        $this->trigger(self::EVENT_AFTER_CHECK_OUT, new PurchasedTicketEvent([
            'purchasedTicket' => $event->purchasedTicket,
        ]));

        return true;
    }


    // Private Methods
    // =========================================================================

    /**
     * Returns how much of the order's current total isn't paid, once its refunds are taken off. Commerce leaves refunds
     * that are still processing out of its own balance, but they cancel tickets as successful ones do.
     */
    private function _getUnpaidAmount(Order $order): float
    {
        $processing = array_sum(array_map(
            fn(Transaction $transaction) => $transaction->type === TransactionRecord::TYPE_REFUND && $transaction->status === TransactionRecord::STATUS_PROCESSING ? $transaction->amount : 0,
            $order->getTransactions(),
        ));

        return max(0, $order->getOutstandingBalance() + $processing);
    }

    private function _activePurchasedTicketElementsQuery(): Query
    {
        $query = (new Query())
            ->from(['pt' => PurchasedTicketRecord::tableName()])
            ->innerJoin(['el' => CraftTable::ELEMENTS], [
                'and',
                '[[el.id]] = [[pt.id]]',
                ['el.dateDeleted' => null],
                ['el.enabled' => true],
            ]);

        if (Craft::$app->getDb()->columnExists(PurchasedTicketRecord::tableName(), 'reservationStatus')) {
            $query->andWhere(['pt.reservationStatus' => PurchasedTicket::RESERVATION_STATUS_ACTIVE]);
        }

        return $query;
    }

    /**
     * Sets a purchased ticket's check-in from its stored row, or clears it if there isn't one. Its reservation goes back to
     * the stored one too, so none of these values count as changes if it's saved again.
     */
    private function _setCheckIn(PurchasedTicket $purchasedTicket, ?array $row): void
    {
        if ($row) {
            $purchasedTicket->resetReservation($row);
        } else {
            $purchasedTicket->checkedIn = false;
            $purchasedTicket->checkedInDate = null;
        }
    }

    private function _purchasedSeatsCountQuery(array $conditions): Query
    {
        return $this->_seatsCountQuery($this->_activePurchasedTicketElementsQuery(), $conditions);
    }

    private function _cancelledSeatsCountQuery(array $conditions): Query
    {
        $query = (new Query())
            ->from(['pt' => PurchasedTicketRecord::tableName()])
            ->innerJoin(['el' => CraftTable::ELEMENTS], [
                'and',
                '[[el.id]] = [[pt.id]]',
                ['el.dateDeleted' => null],
            ]);

        if (Craft::$app->getDb()->columnExists(PurchasedTicketRecord::tableName(), 'reservationStatus')) {
            $query->andWhere(['pt.reservationStatus' => PurchasedTicket::RESERVATION_STATUS_CANCELLED]);
        } else {
            return (new Query())->select([new Expression('0 AS total')]);
        }

        return $this->_seatsCountQuery($query, $conditions);
    }

    private function _memoisedCounts(string $column, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $counts = array_intersect_key($this->_counts[$column] ?? [], array_flip($ids));
        $missing = array_values(array_diff($ids, array_keys($counts)));

        // Counts read inside a transaction aren't kept, because it may still roll back (savepoint rollbacks trigger no
        // event). Writes made through elements inside it clear the memo, so earlier counts are never served stale.
        $keep = Craft::$app->getDb()->getTransaction() === null;

        // Chunk large sibling sets (such as a CP export) to keep each `IN` list reasonable.
        foreach (array_chunk($missing, 500) as $chunk) {
            $totals = $this->_fetchCounts($column, $chunk);

            foreach ($chunk as $id) {
                $counts[$id] = (int)($totals[$id] ?? 0);

                if ($keep) {
                    $this->_counts[$column][$id] = $counts[$id];
                }
            }
        }

        return $counts;
    }

    private function _fetchCounts(string $column, array $ids): array
    {
        $query = $this->_purchasedSeatsCountQuery([$column => $ids]);

        // `pairs()` keys by the first selected column.
        return $query
            ->select(array_merge(["pt.$column"], $query->select))
            ->groupBy(["pt.$column"])
            ->pairs();
    }

    private function _seatsCountQuery(Query $query, array $conditions): Query
    {
        foreach ($conditions as $column => $value) {
            $query->andWhere(["pt.$column" => $value]);
        }

        $db = Craft::$app->getDb();

        if ($db->columnExists('{{%events_ticket_types}}', 'seatsPerTicket')) {
            $seats = 'CASE WHEN COALESCE([[tt.seatsPerTicket]], 0) < 1 THEN 1 ELSE [[tt.seatsPerTicket]] END';

            // Purchased tickets keep the seats they were sold with. Ones added directly to the database may not have any.
            if ($db->columnExists(PurchasedTicketRecord::tableName(), 'seats')) {
                $seats = "COALESCE([[pt.seats]], $seats)";
            }

            $query
                ->leftJoin(['tt' => '{{%events_ticket_types}}'], '[[pt.ticketTypeId]] = [[tt.id]]')
                ->select([new Expression("SUM($seats) AS total")]);
        } else {
            $query->select([new Expression('COUNT([[pt.id]]) AS total')]);
        }

        return $query;
    }

    /**
     * Locks a purchased ticket until the current transaction ends, and updates the element with its stored reservation
     * status and cancellation details, so callers act on the latest ones. Values that callers set afterwards are compared
     * with this row when the element is saved. Returns the stored row, or null if there isn't one.
     */
    private function _lockPurchasedTicket(PurchasedTicket $purchasedTicket): ?array
    {
        $db = Craft::$app->getDb();
        $params = [':id' => $purchasedTicket->id];

        // Every element save updates the element's row before the purchased ticket's. Lock them in the same order, so an
        // overlapping save waits instead of deadlocking.
        $db->createCommand('SELECT [[id]] FROM ' . CraftTable::ELEMENTS . ' WHERE [[id]] = :id FOR UPDATE', $params)->queryScalar();
        $row = $db->createCommand('SELECT [[reservationStatus]], [[cancelledAt]], [[cancelledReason]], [[cancelledById]], [[checkedIn]], [[checkedInDate]] FROM {{%events_purchased_tickets}} WHERE [[id]] = :id FOR UPDATE', $params)->queryOne();

        if (!$row) {
            return null;
        }

        $purchasedTicket->reservationStatus = $row['reservationStatus'];
        $purchasedTicket->cancelledAt = DateTimeHelper::toDateTime($row['cancelledAt']) ?: null;
        $purchasedTicket->cancelledReason = $row['cancelledReason'];
        $purchasedTicket->cancelledById = $row['cancelledById'] !== null ? (int)$row['cancelledById'] : null;
        $purchasedTicket->setStoredReservation($row);

        return $row;
    }
}
