<?php
namespace verbb\events\integrations\mcp;

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

use Craft;
use craft\elements\Address;
use craft\helpers\DateTimeHelper;
use craft\mcp\Authorization;
use craft\mcp\McpActor;
use craft\mcp\serializers\ElementSerializer;

use DateTime;

use craft\commerce\elements\Order;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;

/**
 * Ticketing tools for Craft’s MCP server (Craft 5.12+). Registered only while Craft Commerce is enabled.
 * Purchases, refunds, order changes and ticket emails stay in the control panel.
 */
class TicketMcpTools
{
    // Constants
    // =========================================================================

    private const DEFAULT_LIMIT = 50;
    private const MAX_LIMIT = 200;


    // Public Methods
    // =========================================================================

    public function __construct(
        private McpActor $_actor,
        private ElementSerializer $_elementSerializer,
    ) {
    }

    #[McpTool(
        name: 'events_sales_summary',
        description: 'Reports ticket sales against capacity for an event: seats purchased and remaining for the event, each session, and each ticket (a session and ticket type pair).',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function salesSummary(
        #[Schema(description: 'Event ID.')]
        int $eventId,
        #[Schema(description: 'Limit the report to one of the event’s sessions.')]
        ?int $sessionId = null,
    ): array {
        $user = $this->_actor->user();
        $event = Event::find()->id($eventId)->site('*')->preferSites([Craft::$app->getSites()->getPrimarySite()->id])->unique()->status(null)->one();

        if (!$event || !Authorization::allows($user, 'view', $event)) {
            throw new ToolCallException("Event $eventId not found.");
        }

        $purchasedTickets = Events::$plugin->getPurchasedTickets();
        $allSessions = $event->getSessions(true);
        $tickets = $event->getTickets(true);
        $sessions = array_filter($allSessions->all(), fn(Session $session) => Authorization::allows($user, 'view', $session));

        if ($sessionId !== null) {
            $sessions = array_filter($sessions, fn(Session $session) => $session->id === $sessionId);

            if (!$sessions) {
                throw new ToolCallException("Session $sessionId not found for event $eventId.");
            }
        }

        // Ticket rows name their ticket type, so they follow the user's ticket type permissions.
        $ticketTypes = [];

        foreach ($event->getTicketTypes(true) as $ticketType) {
            if (Authorization::allows($user, 'view', $ticketType)) {
                $ticketTypes[$ticketType->id] = $ticketType;
            }
        }

        $soldTickets = $purchasedTickets->getPurchasedTicketElementCountsForTickets($tickets->ids()->all());
        $capacity = $this->_limit($event->capacity);
        $purchasedSeats = $event->getPurchasedSeatsCount();
        $eventRemaining = $capacity !== null ? max(0, $capacity - $purchasedSeats) : null;

        return [
            'event' => [
                'id' => $event->id,
                'title' => $event->title,
                'status' => $event->getStatus(),
                'capacity' => $capacity,
                'purchasedSeats' => $purchasedSeats,
                'cancelledSeats' => $purchasedTickets->getCancelledSeatsCountForEvent($event->id),
                'remainingSeats' => $this->_remainingAcrossSessions($allSessions->all(), $tickets->all(), $eventRemaining),
                'pendingTicketUpdates' => $event->hasPendingTicketChanges(),
            ],
            'sessions' => array_values(array_map(function(Session $session) use ($tickets, $ticketTypes, $soldTickets, $eventRemaining) {
                $sessionTickets = $tickets->filter(fn(Ticket $ticket) => $ticket->sessionId === $session->id)->all();

                return [
                    'id' => $session->id,
                    'title' => $session->title,
                    'status' => $session->getStatus(),
                    'startDate' => $this->_date($session->startDate),
                    'endDate' => $this->_date($session->endDate),
                    'capacity' => $session->getCapacityLimit(),
                    'purchasedSeats' => $session->getPurchasedSeatsCount(),
                    'remainingSeats' => $this->_sessionRemaining($session, $sessionTickets, $eventRemaining),
                    'tickets' => array_values(array_map(
                        fn(Ticket $ticket) => $this->_ticketSales($ticket, $ticketTypes[$ticket->typeId], $soldTickets[$ticket->id] ?? 0),
                        array_filter($sessionTickets, fn(Ticket $ticket) => isset($ticketTypes[$ticket->typeId])),
                    )),
                ];
            }, $sessions)),
        ];
    }

    #[McpTool(
        name: 'events_purchased_tickets_list',
        description: 'Finds purchased tickets and their attendees by event, session, ticket type, order, customer email, ticket UID (from its QR code) or check-in state. Returns customer details, check-in state and the ticket’s custom field values.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function listPurchasedTickets(
        ?int $eventId = null,
        ?int $sessionId = null,
        ?int $ticketTypeId = null,
        ?int $orderId = null,
        #[Schema(description: 'Commerce order reference.')]
        ?string $orderReference = null,
        #[Schema(description: 'Customer email address on the order.')]
        ?string $email = null,
        #[Schema(format: 'uuid', description: 'Purchased ticket UID, as encoded in its QR code and check-in URL.')]
        ?string $uid = null,
        ?bool $checkedIn = null,
        #[Schema(enum: [PurchasedTicket::RESERVATION_STATUS_ACTIVE, PurchasedTicket::RESERVATION_STATUS_CANCELLED, null])]
        ?string $reservationStatus = null,
        #[Schema(minimum: 1, maximum: self::MAX_LIMIT)]
        int $limit = self::DEFAULT_LIMIT,
        #[Schema(minimum: 0)]
        int $offset = 0,
    ): array {
        // Purchased tickets share one permission, so the query needs no per-row filtering and paging stays exact.
        if (!$this->_actor->user()->can('events-viewPurchasedTickets')) {
            throw new ToolCallException('You are not authorized to view purchased tickets.');
        }

        $limit = max(1, min($limit, self::MAX_LIMIT));
        $offset = max(0, $offset);

        $query = PurchasedTicket::find()
            ->status(null)
            ->eventId($eventId)
            ->sessionId($sessionId)
            ->ticketTypeId($ticketTypeId)
            ->checkedIn($checkedIn)
            ->reservationStatus($reservationStatus)
            ->orderBy(['elements.dateCreated' => SORT_DESC, 'elements.id' => SORT_DESC]);

        if ($uid !== null) {
            $query->uid($uid);
        }

        $orderIds = $orderId !== null ? [$orderId] : null;

        // Narrow by order through Commerce, which owns the reference and customer email.
        if ($orderReference !== null || $email !== null) {
            $orderQuery = Order::find()->status(null);

            if ($orderReference !== null) {
                $orderQuery->reference($orderReference);
            }

            if ($email !== null) {
                $orderQuery->email($email);
            }

            $matchingIds = array_map('intval', $orderQuery->ids());
            $orderIds = $orderIds !== null ? array_values(array_intersect($orderIds, $matchingIds)) : $matchingIds;
        }

        if ($orderIds !== null) {
            if (!$orderIds) {
                return ['count' => 0, 'limit' => $limit, 'offset' => $offset, 'nextOffset' => null, 'purchasedTickets' => []];
            }

            $query->orderId($orderIds);
        }

        $results = $query->limit($limit + 1)->offset($offset)->all();
        $page = array_slice($results, 0, $limit);
        $this->_loadOrders($page);

        return [
            'count' => count($page),
            'limit' => $limit,
            'offset' => $offset,
            'nextOffset' => count($results) > $limit ? $offset + $limit : null,
            'purchasedTickets' => array_map(fn(PurchasedTicket $purchasedTicket) => $this->_purchasedTicket($purchasedTicket), $page),
        ];
    }

    #[McpTool(
        name: 'events_purchased_tickets_check_in',
        description: 'Checks in a purchased ticket, as the control panel’s Check In button does. Cancelled and already checked-in tickets are refused.',
        annotations: new ToolAnnotations(destructiveHint: false, idempotentHint: false),
    )]
    public function checkIn(
        ?int $id = null,
        #[Schema(format: 'uuid', description: 'Purchased ticket UID, as encoded in its QR code and check-in URL.')]
        ?string $uid = null,
    ): array {
        $purchasedTicket = $this->_editablePurchasedTicket($id, $uid);

        if (!$purchasedTicket->getIsActive()) {
            throw new ToolCallException('Cancelled tickets can’t be checked in.');
        }

        if ($purchasedTicket->checkedIn) {
            throw new ToolCallException('This ticket is already checked in.');
        }

        if (!Events::$plugin->getPurchasedTickets()->checkInPurchasedTicket($purchasedTicket)) {
            // Another check-in, a cancellation or a plugin may have intervened since the ticket was loaded.
            $current = PurchasedTicket::find()->id($purchasedTicket->id)->status(null)->one();

            throw new ToolCallException(match (true) {
                (bool)$current?->checkedIn => 'This ticket is already checked in.',
                $current && !$current->getIsActive() => 'Cancelled tickets can’t be checked in.',
                default => 'Couldn’t check in the purchased ticket.',
            });
        }

        return [
            'checkedIn' => true,
            'purchasedTicket' => $this->_purchasedTicket($purchasedTicket),
        ];
    }

    #[McpTool(
        name: 'events_purchased_tickets_check_out',
        description: 'Checks out a purchased ticket, clearing its check-in date, as the control panel’s Check Out button does.',
        annotations: new ToolAnnotations(destructiveHint: true, idempotentHint: true),
    )]
    public function checkOut(
        ?int $id = null,
        #[Schema(format: 'uuid', description: 'Purchased ticket UID, as encoded in its QR code and check-in URL.')]
        ?string $uid = null,
    ): array {
        $purchasedTicket = $this->_editablePurchasedTicket($id, $uid);

        if (!Events::$plugin->getPurchasedTickets()->checkOutPurchasedTicket($purchasedTicket)) {
            throw new ToolCallException('Couldn’t check out the purchased ticket.');
        }

        return [
            'checkedIn' => false,
            'purchasedTicket' => $this->_purchasedTicket($purchasedTicket),
        ];
    }


    // Private Methods
    // =========================================================================

    private function _editablePurchasedTicket(?int $id, ?string $uid): PurchasedTicket
    {
        if (($id === null) === ($uid === null)) {
            throw new ToolCallException('Provide exactly one of: id, uid.');
        }

        $user = $this->_actor->user();
        $query = PurchasedTicket::find()->status(null);
        $purchasedTicket = $id !== null ? $query->id($id)->one() : $query->uid($uid)->one();

        if (!$purchasedTicket || !Authorization::allows($user, 'view', $purchasedTicket)) {
            throw new ToolCallException('Purchased ticket not found.');
        }

        // The control panel's check-in and check-out actions need permission to edit purchased tickets.
        if (!Authorization::allows($user, 'save', $purchasedTicket)) {
            throw new ToolCallException('You are not authorized to check in or out this purchased ticket.');
        }

        return $purchasedTicket;
    }

    /**
     * Loads the orders, customers and addresses of a page of purchased tickets together. Anything not found here is
     * left for the purchased ticket or order to look up itself.
     */
    private function _loadOrders(array $purchasedTickets): void
    {
        $orderIds = array_unique(array_filter(array_column($purchasedTickets, 'orderId')));

        if (!$orderIds) {
            return;
        }

        $orders = Order::find()
            ->id($orderIds)
            ->status(null)
            ->withCustomer()
            ->indexBy('id')
            ->all();

        $addressIds = array_filter(array_merge(array_column($orders, 'billingAddressId'), array_column($orders, 'shippingAddressId')));
        $query = Address::find()->id($addressIds)->indexBy('id')->asArray();
        $addresses = $addressIds ? $query->all() : [];

        foreach ($orders as $order) {
            $billingAddress = $addresses[$order->billingAddressId ?? 0] ?? null;
            $shippingAddress = $addresses[$order->shippingAddressId ?? 0] ?? null;

            // Commerce's `withAddresses()` fails for the whole page if an order points to another order's address.
            if ($billingAddress && (int)$billingAddress['primaryOwnerId'] === $order->id) {
                $order->setBillingAddress($query->createElement(['owner' => $order] + $billingAddress));
            }

            if ($shippingAddress && (int)$shippingAddress['primaryOwnerId'] === $order->id) {
                $order->setShippingAddress($query->createElement(['owner' => $order] + $shippingAddress));
            }
        }

        foreach ($purchasedTickets as $purchasedTicket) {
            if ($order = $orders[$purchasedTicket->orderId ?? 0] ?? null) {
                $purchasedTicket->setOrder($order);
            }
        }
    }

    private function _purchasedTicket(PurchasedTicket $purchasedTicket): array
    {
        $order = $purchasedTicket->getOrder();
        $customer = $purchasedTicket->getCustomer();
        $address = $order?->getBillingAddress() ?? $order?->getShippingAddress();
        $event = $purchasedTicket->getEvent();
        $session = $purchasedTicket->getSession();
        $ticketType = $purchasedTicket->getTicketType();

        return $this->_elementSerializer->serialize($purchasedTicket, data: [
            'type' => PurchasedTicket::class,
            'id' => $purchasedTicket->id,
            'uid' => $purchasedTicket->uid,
            'title' => $purchasedTicket->title,
            'reservationStatus' => $purchasedTicket->reservationStatus,
            'checkedIn' => (bool)$purchasedTicket->checkedIn,
            'checkedInDate' => $this->_date($purchasedTicket->checkedInDate),
            'cancelledAt' => $this->_date($purchasedTicket->cancelledAt),
            'cancelledReason' => $purchasedTicket->cancelledReason,
            'event' => $event ? ['id' => $event->id, 'title' => $event->title] : null,
            'session' => $session ? [
                'id' => $session->id,
                'title' => $session->title,
                'startDate' => $this->_date($session->startDate),
                'endDate' => $this->_date($session->endDate),
            ] : null,
            'ticketType' => $ticketType ? ['id' => $ticketType->id, 'title' => $ticketType->title] : null,
            'order' => $order ? ['id' => $order->id, 'reference' => $order->reference, 'email' => $order->getEmail()] : null,
            'customer' => [
                'name' => ($customer?->fullName ?: null) ?? ($address?->fullName ?: null),
                'email' => $order?->getEmail() ?: $customer?->email,
            ],
            'dateCreated' => $this->_date($purchasedTicket->dateCreated),
        ], filterNulls: false);
    }

    private function _ticketSales(Ticket $ticket, TicketType $ticketType, int $soldTickets): array
    {
        $unlimited = $this->_isUnlimited($ticket);

        return [
            'ticketId' => $ticket->id,
            'sku' => $ticket->sku,
            'ticketTypeId' => $ticketType->id,
            'ticketType' => $ticketType->title,
            'status' => $ticket->getStatus(),
            'price' => $ticketType->getPrice(),
            'seatsPerTicket' => max(1, $ticketType->seatsPerTicket),
            'capacity' => $unlimited ? null : $ticket->getCapacity(),
            'soldTickets' => $soldTickets,
            'soldSeats' => $ticket->getPurchasedTicketsCount(),
            'remainingTickets' => $unlimited ? null : $ticket->getStock(),
            'remainingSeats' => $unlimited ? null : $ticket->getRemainingSeats(),
            'available' => $ticket->getIsAvailable(),
        ];
    }

    /**
     * Seats remaining across sessions, capped by the event’s remaining capacity. Returns null when nothing limits them.
     */
    private function _remainingAcrossSessions(array $sessions, array $tickets, ?int $eventRemaining): ?int
    {
        $remaining = 0;

        foreach ($sessions as $session) {
            $sessionRemaining = $this->_sessionRemaining($session, $tickets, $eventRemaining);

            if ($sessionRemaining === null) {
                return $eventRemaining;
            }

            $remaining += $sessionRemaining;
        }

        return $eventRemaining !== null ? min($eventRemaining, $remaining) : $remaining;
    }

    /**
     * Seats a session can still sell, with the limits checkout applies: the event’s capacity, the session’s capacity
     * and its ticket types' capacities, whichever runs out first. Returns null when none of them is limited.
     */
    private function _sessionRemaining(Session $session, array $tickets, ?int $eventRemaining): ?int
    {
        $limits = [];

        if (($sessionRemaining = $session->getRemainingSeatsCount()) !== null) {
            $limits[] = $sessionRemaining;
        }

        if ($eventRemaining !== null) {
            $limits[] = $eventRemaining;
        }

        // Each ticket’s remaining seats already respect the shared session and event pools, so their sum is only
        // binding when the ticket types run out first.
        $ticketsRemaining = 0;

        foreach ($tickets as $ticket) {
            if ($ticket->sessionId !== $session->id) {
                continue;
            }

            if ($this->_isUnlimited($ticket)) {
                $ticketsRemaining = null;

                break;
            }

            $ticketsRemaining += $ticket->getRemainingSeats();
        }

        if ($ticketsRemaining !== null) {
            $limits[] = $ticketsRemaining;
        }

        return $limits ? max(0, min($limits)) : null;
    }

    private function _isUnlimited(Ticket $ticket): bool
    {
        // Tickets report an unlimited capacity as PHP_INT_MAX.
        return $ticket->getCapacity() >= PHP_INT_MAX / 2;
    }

    private function _limit(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int)$value;
    }

    private function _date(?DateTime $date): ?string
    {
        return $date ? DateTimeHelper::toIso8601($date) : null;
    }
}
