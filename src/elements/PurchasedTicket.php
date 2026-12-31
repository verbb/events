<?php
namespace verbb\events\elements;

use verbb\events\Events;
use verbb\events\elements\actions\CancelPurchasedTickets;
use verbb\events\elements\actions\DeletePurchasedTickets;
use verbb\events\elements\actions\RestorePurchasedTickets;
use verbb\events\elements\conditions\purchasedtickets\PurchasedTicketCondition;
use verbb\events\elements\db\PurchasedTicketQuery;
use verbb\events\helpers\ParentElements;
use verbb\events\helpers\PurchasedTicketOrders;
use verbb\events\helpers\TicketCapacity;
use verbb\events\helpers\TicketFormats;
use verbb\events\models\EventType;
use verbb\events\records\PurchasedTicket as PurchasedTicketRecord;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\elements\actions\Duplicate;
use craft\elements\conditions\ElementConditionInterface;
use craft\enums\Color as UiColor;
use craft\errors\InvalidPluginException;
use craft\helpers\Cp;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;

use craft\commerce\Plugin as Commerce;
use craft\commerce\db\Table as CommerceTable;
use craft\commerce\models\LineItem;
use craft\commerce\elements\Order;

use yii\base\Exception;

use Endroid\QrCode\Color\Color;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;

use DateTime;

use Throwable;

class PurchasedTicket extends Element
{
    // Constants
    // =========================================================================

    public const RESERVATION_STATUS_ACTIVE = 'active';
    public const RESERVATION_STATUS_CANCELLED = 'cancelled';


    // Static Methods
    // =========================================================================

    public static function displayName(): string
    {
        // Craft’s own jobs, such as a queued resave, use this in their names, where an error would stop the rest of the queue.
        // Events’ translations aren’t available while it’s disabled.
        return Events::$plugin ? Craft::t('events', 'Purchased Ticket') : 'Purchased Ticket';
    }

    public static function lowerDisplayName(): string
    {
        return Events::$plugin ? Craft::t('events', 'purchased ticket') : 'purchased ticket';
    }

    public static function pluralDisplayName(): string
    {
        return Events::$plugin ? Craft::t('events', 'Purchased Tickets') : 'Purchased Tickets';
    }

    public static function pluralLowerDisplayName(): string
    {
        return Events::$plugin ? Craft::t('events', 'purchased tickets') : 'purchased tickets';
    }

    public static function refHandle(): ?string
    {
        return 'purchasedTicket';
    }

    public static function trackChanges(): bool
    {
        return true;
    }

    public static function hasStatuses(): bool
    {
        return true;
    }

    public static function reservationStatuses(): array
    {
        return [
            self::RESERVATION_STATUS_ACTIVE => Craft::t('events', 'Active'),
            self::RESERVATION_STATUS_CANCELLED => Craft::t('events', 'Cancelled'),
        ];
    }

    public static function statuses(): array
    {
        return [
            self::RESERVATION_STATUS_ACTIVE => [
                'label' => Craft::t('events', 'Active'),
                'color' => UiColor::Green,
            ],
            self::RESERVATION_STATUS_CANCELLED => [
                'label' => Craft::t('events', 'Cancelled'),
                'color' => UiColor::Gray,
            ],
            self::STATUS_DISABLED => [
                'label' => Craft::t('app', 'Disabled'),
                'color' => UiColor::Gray,
            ],
        ];
    }

    public static function find(): PurchasedTicketQuery
    {
        return new PurchasedTicketQuery(static::class);
    }

    public static function createCondition(): ElementConditionInterface
    {
        return Craft::createObject(PurchasedTicketCondition::class, [static::class]);
    }

    /**
     * Returns whether a Purchased Ticket Title Format names `order`.
     *
     * @internal
     */
    public static function titleUsesOrder(string $format): bool
    {
        return (bool)preg_match('/\border\b/', $format);
    }

    /**
     * Looks up the references of the given orders in one query, for titles to use.
     *
     * Titles are rendered for every purchased ticket that's loaded, so read only the reference and keep it for the request.
     * A queue worker keeps it until the worker restarts, so a reference edited in the control panel can show there for a
     * while. Only a found reference is kept. Trashed orders are left out, as `getOrder()` leaves them out.
     *
     * @internal
     */
    public static function loadOrderReferences(array $orderIds): void
    {
        $orderIds = array_diff(array_unique(array_filter($orderIds)), array_keys(self::$_orderReferences));

        if (!$orderIds) {
            return;
        }

        self::$_orderReferences += array_filter((new Query())
            ->select(['orders.id', 'orders.reference'])
            ->from(['orders' => CommerceTable::ORDERS])
            ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[orders.id]]')
            ->where(['orders.id' => $orderIds, 'elements.dateDeleted' => null])
            ->pairs(), static fn(?string $reference) => $reference !== null && $reference !== '');
    }

    public static function gqlTypeNameByContext(mixed $context): string
    {
        return $context->handle . '_PurchasedTicket';
    }

    public static function gqlScopesByContext(mixed $context): array
    {
        return [
            'eventsEventTypes.' . $context->uid,
            'eventsPurchasedTickets.' . $context->uid,
        ];
    }

    protected static function defineSources(?string $context = null): array
    {
        $sources = [
            [
                'key' => '*',
                'label' => Craft::t('events', 'All purchased tickets'),
            ],
            [
                'key' => 'active',
                'label' => Craft::t('events', 'Active'),
                'criteria' => [
                    'reservationStatus' => self::RESERVATION_STATUS_ACTIVE,
                ],
            ],
            [
                'key' => 'cancelled',
                'label' => Craft::t('events', 'Cancelled'),
                'criteria' => [
                    'reservationStatus' => self::RESERVATION_STATUS_CANCELLED,
                ],
            ],
        ];

        $sites = Craft::$app->getSites();
        $siteIds = [$sites->getCurrentSite()->id, ...$sites->getAllSiteIds()];

        foreach (Events::$plugin->getEventTypes()->getAllEventTypes() as $eventType) {
            $sources[] = [
                'heading' => Craft::t('events', '{name} Events', [
                    'name' => $eventType->name,
                ]),
            ];

            // Purchased tickets are listed on the primary site, but their events might not be on it
            foreach (Event::find()->typeId($eventType->id)->siteId('*')->unique()->preferSites($siteIds)->all() as $event) {
                $key = "eventType:$eventType->uid:event:$event->id";

                $sources[$key] = [
                    'key' => $key,
                    'label' => $event->title,
                    'criteria' => [
                        'eventId' => $event->id,
                    ],
                ];

                foreach (Session::find()->ownerId($event->id)->siteId($event->siteId)->all() as $session) {
                    $sources[$key]['nested'][] = [
                        'key' => "$key:session:$session->id",
                        'label' => $session->title,
                        'criteria' => [
                            'sessionId' => $session->id,
                        ],
                    ];
                }
            }
        }

        return $sources;
    }

    protected static function includeSetStatusAction(): bool
    {
        return true;
    }

    protected static function defineSearchableAttributes(): array
    {
        return ['event', 'ticket', 'order'];
    }

    protected static function defineSortOptions(): array
    {
        return [
            'reservationStatus' => Craft::t('events', 'Reservation Status'),
            'checkedIn' => Craft::t('events', 'Checked In?'),
            'checkedInDate' => Craft::t('events', 'Checked In Date'),
            'dateCreated' => Craft::t('events', 'Date Created'),
            'dateUpdated' => Craft::t('events', 'Date Updated'),
        ];
    }

    protected static function defineTableAttributes(): array
    {
        return [
            'eventId' => Craft::t('events', 'Event'),
            'sessionId' => Craft::t('events', 'Session'),
            'ticketId' => Craft::t('events', 'Ticket'),
            'ticketTypeId' => Craft::t('events', 'Ticket Type'),
            'orderId' => Craft::t('events', 'Order'),
            'customer' => Craft::t('events', 'Customer'),
            'customerFirstName' => Craft::t('events', 'Customer First Name'),
            'customerLastName' => Craft::t('events', 'Customer Last Name'),
            'customerFullName' => Craft::t('events', 'Customer Full Name'),
            'reservationStatus' => Craft::t('events', 'Reservation Status'),
            'checkedIn' => Craft::t('events', 'Checked In?'),
            'checkedInDate' => Craft::t('events', 'Checked In Date'),
            'dateCreated' => Craft::t('events', 'Date Created'),
            'dateUpdated' => Craft::t('events', 'Date Updated'),
        ];
    }

    protected static function defineDefaultTableAttributes(string $source): array
    {
        return [
            'checkedIn',
            'dateCreated',
        ];
    }

    protected static function defineActions(?string $source = null): array
    {
        $actions = [];
        $user = Craft::$app->getUser()->getIdentity();

        if ($user?->can('events-editPurchasedTickets')) {
            $actions[] = [
                'type' => CancelPurchasedTickets::class,
            ];

            $actions[] = [
                'type' => RestorePurchasedTickets::class,
            ];
        }

        $actions[] = Craft::$app->getElements()->createAction([
            'type' => DeletePurchasedTickets::class,
            'confirmationMessage' => Craft::t('events', 'Are you sure you want to delete the selected purchased tickets? You can’t restore them from the control panel. This should only be used to remove mistaken records.'),
            'successMessage' => Craft::t('events', 'Purchased tickets deleted.'),
        ]);

        $actions[] = [
            'type' => Duplicate::class,
        ];

        return $actions;
    }


    // Properties
    // =========================================================================

    public ?bool $checkedIn = false;
    public ?DateTime $checkedInDate = null;
    public string $reservationStatus = self::RESERVATION_STATUS_ACTIVE;
    public ?DateTime $cancelledAt = null;
    public ?string $cancelledReason = null;
    public ?int $cancelledById = null;
    public ?int $eventId = null;
    public ?int $eventTypeId = null;
    public ?int $sessionId = null;
    public ?int $ticketId = null;
    public ?int $ticketTypeId = null;
    public ?int $lineItemId = null;
    public ?int $orderId = null;
    public ?int $seats = null;
    // public ?string $ticketSku = null;

    private static array $_failedTitleFormats = [];
    private static array $_orderReferences = [];
    private ?string $_renderedTitle = null;
    private ?Event $_event = null;
    private ?Session $_session = null;
    private ?Ticket $_ticket = null;
    private ?TicketType $_ticketType = null;
    private array $_availabilityCacheTags = [];
    private ?User $_customer = null;
    private ?LineItem $_lineItem = null;
    private ?Order $_order = null;
    private ?PurchasedTicketOrders $_sharedOrders = null;
    private TicketType|false|null $_fieldLayoutTicketType = null;
    private array $_eventTypeIds = [];
    private array $_storedReservation = [];


    // Public Methods
    // =========================================================================

    public function init(): void
    {
        // One that's being loaded doesn't have its custom field values yet, so its title is updated by the query instead
        if (!$this->id) {
            $this->updateTitle();
        }

        parent::init();

        if ($this->id) {
            $this->setStoredReservation($this->_getReservation());
        }
    }

    public function setScenario($value): void
    {
        // Craft’s resave and propagate jobs set this just before they save each of these. While Events is disabled they’d otherwise
        // finish without doing their work, so this makes them fail instead, and they can be retried.
        if (!Events::$plugin) {
            throw new InvalidPluginException('events', 'Purchased tickets can’t be saved while Events is disabled.');
        }

        parent::setScenario($value);
    }

    public function canView(User $user): bool
    {
        return $user->can('events-viewPurchasedTickets');
    }

    public function canSave(User $user): bool
    {
        return $user->can('events-editPurchasedTickets');
    }

    public function canDuplicate(User $user): bool
    {
        return $user->can('events-editPurchasedTickets');
    }

    public function canDelete(User $user): bool
    {
        return $user->can('events-deletePurchasedTickets');
    }

    public function canDeleteForSite(User $user): bool
    {
        return $this->canDelete($user);
    }

    public function createAnother(): ?ElementInterface
    {
        return null;
    }

    public function getFieldLayout(): ?FieldLayout
    {
        // Fall back to a ticket type that's in the trash or only on another site, then to the event type, which has the
        // field layout for all of its ticket types. A permanently deleted ticket type or event leaves no ID behind. Craft
        // saves an element's content from its field layout, so without one a resave would wipe the values captured at checkout.
        $ticketType = $this->getTicketType() ?? $this->_getFieldLayoutTicketType();
        $ticketTypeFieldLayout = $ticketType ? $ticketType->getFieldLayout() : $this->_findEventType()?->getTicketTypeFieldLayout();

        if (!$ticketTypeFieldLayout) {
            return null;
        }

        // Return a new field layout for just the custom fields
        $fields = $ticketTypeFieldLayout->getCustomFieldElements();

        $fieldLayout = new FieldLayout([
            'type' => self::class,
        ]);

        // Populate the field layout
        $tab1 = new FieldLayoutTab(['name' => 'Content']);
        $tab1->setLayout($fieldLayout);
        $tab1->setElements($fields);
        $fieldLayout->setTabs([$tab1]);

        return $fieldLayout;
    }

    public function setFieldValuesFromRequest(string $paramNamespace = ''): void
    {
        parent::setFieldValuesFromRequest($paramNamespace);

        // The fields come with the ticket type's conditions, which say which ticket types have a field. Craft checks them
        // against the purchased ticket's own title and values, and drops what was posted for a field that doesn't match. The
        // edit page shows every field, so set the rest here. Conditions about the user still count.
        $request = Craft::$app->getRequest();
        $values = $paramNamespace !== '' ? $request->getBodyParam($paramNamespace, []) : $request->getBodyParams();
        $fieldLayout = $this->getFieldLayout();
        $setHandles = array_column($fieldLayout?->getEditableCustomFields($this) ?? [], 'handle');

        foreach ($fieldLayout?->getCustomFieldElements() ?? [] as $fieldElement) {
            $handle = $fieldElement->attribute();

            if (isset($values[$handle]) && !in_array($handle, $setHandles, true) && $fieldElement->showInForm() && $fieldElement->editable(null)) {
                $this->setFieldValueFromRequest($handle, $values[$handle]);
            }
        }
    }

    public function getDynamicTitle(): ?string
    {
        if ($eventType = $this->getEvent()?->getType()) {
            $variables = [];

            // Titles can show on a check-in page open to anyone, so `order` stays out of the sandbox's allowed
            // properties. The format gets a plain array holding only the order's reference instead, which keeps the
            // rest of the order and its line items out of reach. It's only looked up when the format names `order`.
            if (self::titleUsesOrder($eventType->purchasedTicketTitleFormat)) {
                $variables['order'] = ['reference' => $this->_getOrderReference()];
            }

            try {
                $title = TicketFormats::render($eventType->purchasedTicketTitleFormat, $this, $variables);

                if (trim($title) !== '') {
                    return $title;
                }

                $this->_logTitleFormatError($eventType->purchasedTicketTitleFormat, 'It rendered an empty title.');
            } catch (Throwable $e) {
                $this->_logTitleFormatError($eventType->purchasedTicketTitleFormat, $e->getMessage());
            }

            // Name the ticket as the default format does, so it can still be told apart in lists and at check-in
            return implode(' - ', array_filter([$this->getEvent()->title, $this->getTicket()?->title])) ?: null;
        }

        return null;
    }

    /**
     * Renders the title from the event type's Purchased Ticket Title Format.
     *
     * @internal
     */
    public function updateTitle(): void
    {
        if ($title = $this->getDynamicTitle()) {
            // The title format isn't validated, so keep it within the title column's length. Craft trims titles too.
            $this->title = $this->_renderedTitle = trim(mb_substr($title, 0, 255));
        }
    }

    public function getIsActive(): bool
    {
        return $this->reservationStatus === self::RESERVATION_STATUS_ACTIVE;
    }

    public function getIsCancelled(): bool
    {
        return $this->reservationStatus === self::RESERVATION_STATUS_CANCELLED;
    }

    public function getStatus(): ?string
    {
        if ($this->getIsCancelled()) {
            return self::RESERVATION_STATUS_CANCELLED;
        }

        $status = parent::getStatus();

        return $status === self::STATUS_ENABLED
            ? self::RESERVATION_STATUS_ACTIVE
            : $status;
    }

    public function getReservationStatusLabel(): string
    {
        return self::reservationStatuses()[$this->reservationStatus] ?? $this->reservationStatus;
    }

    public function getEvent(): ?Event
    {
        if ($this->_event) {
            return $this->_event;
        }

        if ($this->eventId) {
            return $this->_event = ParentElements::find(Event::class, $this->eventId);
        }

        return null;
    }

    public function setEvent(?Event $event): void
    {
        $this->_event = $event;
    }

    public function getSession(): ?Session
    {
        if ($this->_session) {
            return $this->_session;
        }

        if ($this->sessionId) {
            return $this->_session = ParentElements::find(Session::class, $this->sessionId);
        }

        return null;
    }

    public function setSession(?Session $session): void
    {
        $this->_session = $session;
    }

    public function getTicket(): ?Ticket
    {
        if ($this->_ticket) {
            return $this->_ticket;
        }

        if ($this->ticketId) {
            return $this->_ticket = ParentElements::find(Ticket::class, $this->ticketId);
        }

        return null;
    }

    public function setTicket(?Ticket $ticket): void
    {
        $this->_ticket = $ticket;
    }

    public function getTicketType(): ?TicketType
    {
        if ($this->_ticketType) {
            return $this->_ticketType;
        }

        if ($this->ticketTypeId) {
            return $this->_ticketType = ParentElements::find(TicketType::class, $this->ticketTypeId);
        }

        return null;
    }

    public function setTicketType(?TicketType $ticketType): void
    {
        $this->_ticketType = $ticketType;
        $this->_fieldLayoutTicketType = null;
    }

    public function getOrder(): ?Order
    {
        if ($this->_order) {
            return $this->_order;
        }

        if ($this->orderId) {
            $order = $this->_sharedOrders ? $this->_sharedOrders->get($this) : false;

            return $this->_order = $order !== false ? $order : Commerce::getInstance()->getOrders()->getOrderById($this->orderId);
        }

        return null;
    }

    public function setOrder(?Order $order): void
    {
        $this->_order = $order;
        $this->_sharedOrders = null;
    }

    /**
     * Sets where to get the order from when it's first needed, for a purchased ticket that was loaded with others.
     *
     * @internal
     */
    public function shareOrders(PurchasedTicketOrders $orders): void
    {
        $this->_sharedOrders = $orders;
    }

    public function getLineItem(): ?LineItem
    {
        if ($this->_lineItem) {
            return $this->_lineItem;
        }

        if ($this->lineItemId) {
            return $this->_lineItem = Commerce::getInstance()->getLineItems()->getLineItemById($this->lineItemId);
        }

        return null;
    }

    public function setLineItem(?LineItem $lineItem): void
    {
        $this->_lineItem = $lineItem;
    }

    public function getCustomer(): ?User
    {
        if ($this->_customer) {
            return $this->_customer;
        }

        if ($order = $this->getOrder()) {
            return $this->_customer = $order->getCustomer();
        }

        return null;
    }

    public function setCustomer(?User $customer): void
    {
        $this->_customer = $customer;
    }

    /**
     * The ticket holder's first name, from the customer's account or else the order's billing or shipping address.
     */
    public function getFirstName(): ?string
    {
        return $this->_getCustomerFirstName();
    }

    /**
     * The ticket holder's last name, from the customer's account or else the order's billing or shipping address.
     */
    public function getLastName(): ?string
    {
        return $this->_getCustomerLastName();
    }

    /**
     * The ticket holder's email, from the customer's account or else the order.
     */
    public function getEmail(): ?string
    {
        if ($customer = $this->getCustomer()) {
            return $customer->email;
        }

        return $this->getOrder()?->email;
    }

    public function getEventType()
    {
        $event = $this->getEvent();

        return $event?->getType();
    }

    public function getCheckInUrl(): string
    {
        return UrlHelper::actionUrl('events/tickets/check-in', ['uid' => $this->uid]);
    }

    public function getQrCode(): string
    {
        $url = $this->getCheckInUrl();

        $qrCode = QrCode::create($url)
            ->setEncoding(new Encoding('UTF-8'))
            ->setSize(300)
            ->setMargin(0)
            ->setErrorCorrectionLevel(ErrorCorrectionLevel::Medium)
            ->setForegroundColor(new Color(0, 0, 0))
            ->setBackgroundColor(new Color(255, 255, 255));

        $writer = new PngWriter();
        $result = $writer->write($qrCode);

        return $result->getDataUri();
    }

    public function getGqlTypeName(): string
    {
        $eventType = $this->_findEventType();

        return $eventType ? static::gqlTypeNameByContext($eventType) : 'PurchasedTicket';
    }

    public function beforeSave(bool $isNew): bool
    {
        $stored = !$isNew && $this->id ? (new Query())
            ->from('{{%events_purchased_tickets}}')
            ->where(['id' => $this->id])
            ->one() : null;

        // Check the capacity below with the latest status, not the one it was loaded with
        if ($stored) {
            $this->_keepStoredReservation($stored);
        }

        $this->_updateSeats($stored);

        // Disabled purchased tickets don't hold a seat, so a save that adds an enabled, active one (a duplicate, or
        // enabling a disabled one) needs a seat, as restoring a cancelled purchased ticket does. So does moving one to
        // another ticket.
        if (!$this->propagating && $this->enabled && $this->reservationStatus === self::RESERVATION_STATUS_ACTIVE && $this->eventId) {
            $duplicating = $isNew && $this->duplicateOf;
            $enabling = !$isNew && $this->id && !(new Query())->select(['enabled'])->from(Table::ELEMENTS)->where(['id' => $this->id])->scalar();
            $moving = $stored && !$enabling && (int)$stored['ticketId'] !== (int)$this->ticketId;

            if ($duplicating || $enabling || $moving) {
                // A move can be to another event, so lock both
                TicketCapacity::lockEvents(array_filter([$this->eventId, $moving ? (int)$stored['eventId'] : null]));

                if (!($moving ? TicketCapacity::canMove($this, true) : TicketCapacity::canRestore($this, true))) {
                    if ($enabling) {
                        $this->addError('enabled', Craft::t('events', 'There aren’t enough remaining seats to enable this purchased ticket.'));
                    } elseif ($moving) {
                        $this->addError('ticketId', Craft::t('events', 'There aren’t enough remaining seats on the selected ticket.'));
                    } else {
                        $this->addError('ticketId', Craft::t('events', 'There aren’t enough remaining seats for another purchased ticket.'));
                    }

                    return false;
                }
            }
        }

        return parent::beforeSave($isNew);
    }

    public function afterSave(bool $isNew): void
    {
        if (!$isNew) {
            // Don't lock the row here. Craft has already locked the element's own row, and checkout locks the two the other
            // way round.
            $purchasedTicketRecord = PurchasedTicketRecord::findOne($this->id);

            if (!$purchasedTicketRecord) {
                throw new Exception('Invalid purchased ticket id: ' . $this->id);
            }

            $reservation = $this->_keepStoredReservation($purchasedTicketRecord->getAttributes());
        } else {
            $purchasedTicketRecord = new PurchasedTicketRecord();
            $purchasedTicketRecord->id = $this->id;
            $reservation = array_keys($this->_getReservation());
        }

        $purchasedTicketRecord->eventId = $this->eventId;
        $purchasedTicketRecord->sessionId = $this->sessionId;
        $purchasedTicketRecord->ticketId = $this->ticketId;
        $purchasedTicketRecord->ticketTypeId = $this->ticketTypeId;
        $purchasedTicketRecord->orderId = $this->orderId;
        $purchasedTicketRecord->lineItemId = $this->lineItemId;
        $purchasedTicketRecord->seats = $this->seats;

        // Only write the ones that have been changed on this object, as the others may have changed in the database since.
        // Always write those, as the row read above can be out of date in a transaction that started earlier.
        foreach ($reservation as $name) {
            $purchasedTicketRecord->$name = $name === 'checkedIn' ? (bool)$this->checkedIn : $this->$name;
            $purchasedTicketRecord->markAttributeDirty($name);
        }

        // Search keywords come from these relations. Craft only re-indexes the attributes it's told have changed, so a
        // ticket moved to another event, ticket or order would otherwise keep being found under the old one.
        foreach (['eventId' => 'event', 'ticketId' => 'ticket', 'orderId' => 'order'] as $column => $attribute) {
            if ($purchasedTicketRecord->isAttributeChanged($column)) {
                $this->setDirtyAttributes([$attribute]);

                // The old relation may already be loaded, and the index can be updated from this object
                if ($this->{"_$attribute"}?->id !== $this->$column) {
                    $this->{"_$attribute"} = null;
                }
            }
        }

        // Keep this for when the event is permanently deleted. The database clears `eventId` then, without saving the
        // purchased ticket. An old event was unloaded above, so this is the event type of the one being saved.
        $purchasedTicketRecord->eventTypeId = $this->eventTypeId = $this->_findEventType()?->id;

        // Check-ins and other edits don't change how many seats are left, and there can be a lot of them on the day.
        $seatColumns = ['eventId', 'sessionId', 'ticketId', 'seats', 'reservationStatus'];

        if ($isNew || $this->isAttributeDirty('enabled') || array_filter($seatColumns, static fn(string $column) => $purchasedTicketRecord->isAttributeChanged($column, false))) {
            $this->_clearAvailabilityCaches($purchasedTicketRecord->getOldAttributes());
        }

        $purchasedTicketRecord->save(false);

        // Its custom field values are set by now. Leave a title that something else has changed since it was rendered.
        if ($this->title === $this->_renderedTitle) {
            $this->updateTitle();
        }

        parent::afterSave($isNew);
    }

    /**
     * Notes the reservation and check-in values last read from the database. Saving only writes the ones that have been
     * changed on this object since.
     *
     * @internal
     */
    public function setStoredReservation(array $values): void
    {
        $this->_storedReservation = $this->_normalizeReservation($values);
    }

    /**
     * Sets the reservation and check-in values from a stored row, such as when a change to them couldn't be saved. None of
     * them count as changed afterwards.
     *
     * @internal
     */
    public function resetReservation(array $row): void
    {
        $this->setStoredReservation($row);

        foreach ($this->_storedReservation as $name => $value) {
            $this->_setReservationValue($name, $value);
        }
    }

    public function beforeRestore(): bool
    {
        // An active purchased ticket takes its seat again, so make the same checks as **Restore tickets**. Cancelled ones don't,
        // so upgrades can still rescue trashed records. A disabled one doesn't either until it's enabled, which checks for a
        // seat, but it can't come back onto a session in the trash (or gone), where garbage collection strips its session.
        if ($this->reservationStatus === self::RESERVATION_STATUS_ACTIVE) {
            $canRestore = $this->enabled
                ? Events::$plugin->getPurchasedTickets()->canTakeSeat($this)
                : !$this->sessionId || Session::find()->id($this->sessionId)->site('*')->status(null)->exists();

            if (!$canRestore) {
                Craft::warning("Unable to restore purchased ticket $this->id: its session or order is in the trash, its ticket no longer exists, its order’s status releases its seats, or there aren’t enough remaining seats.", __METHOD__);

                return false;
            }
        }

        return parent::beforeRestore();
    }

    public function afterDelete(): void
    {
        // Its seat was already released if it was in the trash
        if (!$this->trashed) {
            $this->_clearAvailabilityCaches();
        }

        parent::afterDelete();
    }

    public function afterRestore(): void
    {
        $this->_clearAvailabilityCaches();

        parent::afterRestore();
    }


    // Protected Methods
    // =========================================================================

    protected function attributeHtml(string $attribute): string
    {
        if ($attribute === 'eventId') {
            $event = $this->getEvent();

            return $event ? Cp::elementChipHtml($event) : '';
        }

        if ($attribute === 'sessionId') {
            $session = $this->getSession();

            return $session ? Cp::elementChipHtml($session) : '';
        }

        if ($attribute === 'ticketId') {
            $ticket = $this->getTicket();

            return $ticket ? Cp::elementChipHtml($ticket) : '';
        }

        if ($attribute === 'ticketTypeId') {
            $ticketType = $this->getTicketType();

            return $ticketType ? Cp::elementChipHtml($ticketType) : '';
        }

        if ($attribute === 'orderId') {
            $order = $this->getOrder();

            return $order ? Cp::elementChipHtml($order) : '';
        }

        if ($attribute === 'customer') {
            if (($customer = $this->getCustomer())) {
                return Html::encode((string)$customer->email);
            }

            if ($order = $this->getOrder()) {
                return Html::encode($order->email);
            }

            return '';
        }

        if ($attribute === 'customerFirstName') {
            return Html::encode($this->_getCustomerFirstName() ?: Craft::t('events', '[Guest]'));
        }

        if ($attribute === 'customerLastName') {
            return Html::encode($this->_getCustomerLastName() ?: Craft::t('events', '[Guest]'));
        }

        if ($attribute === 'customerFullName') {
            return Html::encode($this->_getCustomerFullName() ?: Craft::t('events', '[Guest]'));
        }

        if ($attribute === 'reservationStatus') {
            $statusClass = $this->getIsActive() ? 'enabled' : 'disabled';

            return '<span class="status ' . $statusClass . '"></span> ' . Html::encode($this->getReservationStatusLabel());
        }

        if ($attribute === 'checkedIn') {
            return '<span class="status ' . ($this->checkedIn ? 'live' : 'disabled') . '"></span>';
        }

        return parent::attributeHtml($attribute);
    }

    protected function searchKeywords(string $attribute): string
    {
        // The ticket's title was rendered when it was loaded, which can be in a queue worker's language. Without its event,
        // session or ticket type, its title is a placeholder.
        if ($attribute === 'ticket' && ($ticket = $this->getTicket()) && $ticket->getEvent() && $ticket->getSession() && $ticket->getType()) {
            return TicketFormats::forStorage(fn(): string => $ticket->getDescription());
        }

        return parent::searchKeywords($attribute);
    }

    protected function cpEditUrl(): ?string
    {
        $user = Craft::$app->getUser()->getIdentity();

        if ($user && !$user->can('events-editPurchasedTickets')) {
            return null;
        }

        return UrlHelper::cpUrl("events/purchased-tickets/{$this->id}");
    }

    protected function cacheTags(): array
    {
        return $this->_availabilityCacheTags;
    }


    // Private Methods
    // =========================================================================

    /**
     * Takes the stored reservation and check-in values for any that haven't been changed on this object. It may have been
     * loaded before the ticket was cancelled, restored, checked in or checked out, such as in a long resave, and saving
     * its old values would undo that. Returns the names of the ones that have been changed.
     */
    private function _keepStoredReservation(array $row): array
    {
        $values = $this->_normalizeReservation($this->_getReservation());
        $stored = $this->_normalizeReservation($row);

        foreach ($this->_storedReservation as $name => $value) {
            if ($values[$name] !== $value) {
                // It's been set on this object, so keep saving it, even if it's later set back
                unset($this->_storedReservation[$name]);
            } elseif ($stored[$name] !== $value) {
                $this->_setReservationValue($name, $stored[$name]);
                $this->_storedReservation[$name] = $stored[$name];
            }
        }

        return array_keys(array_diff_key($values, $this->_storedReservation));
    }

    private function _setReservationValue(string $name, mixed $value): void
    {
        $this->$name = in_array($name, ['checkedInDate', 'cancelledAt'], true) ? (DateTimeHelper::toDateTime($value) ?: null) : $value;
    }

    private function _getReservation(): array
    {
        return $this->getAttributes(['reservationStatus', 'cancelledAt', 'cancelledReason', 'cancelledById', 'checkedIn', 'checkedInDate']);
    }

    /**
     * Returns reservation and check-in values in a form that can be compared, whether they're from an element or a row.
     */
    private function _normalizeReservation(array $values): array
    {
        return [
            'reservationStatus' => $values['reservationStatus'],
            'cancelledAt' => Db::prepareDateForDb($values['cancelledAt']),
            'cancelledReason' => $values['cancelledReason'],
            'cancelledById' => $values['cancelledById'] !== null ? (int)$values['cancelledById'] : null,
            'checkedIn' => (bool)$values['checkedIn'],
            'checkedInDate' => Db::prepareDateForDb($values['checkedInDate']),
        ];
    }

    /**
     * Sets the seats this purchased ticket takes from its ticket type, if it's new or has moved to another ticket type.
     * Otherwise it keeps the seats it was sold with, even when the ticket type's Seats Per Ticket has changed since.
     */
    private function _updateSeats(?array $stored): void
    {
        $hasMoved = $stored && $this->ticketTypeId && (int)$stored['ticketTypeId'] !== $this->ticketTypeId && (int)$stored['seats'] === $this->seats;

        if ($this->seats === null || $hasMoved) {
            $this->seats = max(1, (int)(new Query())
                ->select(['seatsPerTicket'])
                ->from('{{%events_ticket_types}}')
                ->where(['id' => $this->ticketTypeId])
                ->scalar());
        }
    }

    /**
     * Clears cached templates that show the event, session or ticket this purchased ticket holds a seat on, and the ones
     * it held a seat on before (`$previous`). Capacity can be shared, so that includes the event's other tickets. Lists that
     * don't show any of them are left alone, as this happens for every sale.
     */
    private function _clearAvailabilityCaches(array $previous = []): void
    {
        $columns = ['eventId', 'sessionId', 'ticketId'];
        $tags = [];

        foreach ([$this->getAttributes($columns), $previous] as $values) {
            foreach ($columns as $column) {
                if ($id = $values[$column] ?? null) {
                    $tags["element::$id"] = true;
                }
            }

            if ($eventId = $values['eventId'] ?? null) {
                $tags['element::' . Ticket::class . "::event:$eventId"] = true;
            }
        }

        // Orders and cancellations save purchased tickets in a transaction. Until it's committed, other visitors would only
        // cache the old availability again. Craft clears this element's own tags before then, so only add these ones now.
        Craft::$app->getDb()->onAfterTransaction(function() use ($tags) {
            $this->_availabilityCacheTags = array_keys($tags);
            Craft::$app->getElements()->invalidateCachesForElement($this);
            $this->_availabilityCacheTags = [];
        });
    }

    private function _getFieldLayoutTicketType(): ?TicketType
    {
        if (!$this->ticketTypeId) {
            return null;
        }

        if ($this->_fieldLayoutTicketType === null) {
            // A list loads these together
            $ticketType = ParentElements::getUnavailable(TicketType::class, $this->ticketTypeId);

            $this->_fieldLayoutTicketType = ($ticketType !== false ? $ticketType : TicketType::find()
                ->id($this->ticketTypeId)
                ->site('*')
                ->unique()
                ->status(null)
                ->trashed(null)
                ->one()) ?? false;
        }

        return $this->_fieldLayoutTicketType ?: null;
    }

    /**
     * Returns the event type, even when the event doesn't load because it's in the trash or has been permanently deleted. Its
     * purchased tickets still use the event type's GraphQL type and field layout.
     */
    private function _findEventType(): ?EventType
    {
        if (!$this->eventId || !isset($this->_eventTypeIds[$this->eventId])) {
            try {
                if ($eventType = $this->getEvent()?->getType()) {
                    return $eventType;
                }
            } catch (Exception) {
            }

            if ($this->eventId) {
                // A list loads these together
                $event = ParentElements::getUnavailable(Event::class, $this->eventId);

                $this->_eventTypeIds[$this->eventId] = (int)($event !== false ? $event?->typeId : (new Query())
                    ->select(['typeId'])
                    ->from('{{%events_events}}')
                    ->where(['id' => $this->eventId])
                    ->scalar());
            }
        }

        // Only a permanently deleted event has to go by the stored one
        $typeId = ($this->eventId ? $this->_eventTypeIds[$this->eventId] : null) ?: $this->eventTypeId;

        return $typeId ? Events::$plugin->getEventTypes()->getEventTypeById($typeId) : null;
    }

    private function _getCustomerFirstName(): ?string
    {
        if (($customer = $this->getCustomer()) && $customer->firstName) {
            return $customer->firstName;
        }

        return $this->_getOrderAddressAttribute('firstName');
    }

    private function _getCustomerLastName(): ?string
    {
        if (($customer = $this->getCustomer()) && $customer->lastName) {
            return $customer->lastName;
        }

        return $this->_getOrderAddressAttribute('lastName');
    }

    private function _getCustomerFullName(): ?string
    {
        if (($customer = $this->getCustomer()) && $customer->fullName) {
            return $customer->fullName;
        }

        $fullName = $this->_getOrderAddressAttribute('fullName');

        if ($fullName) {
            return $fullName;
        }

        $name = trim(implode(' ', array_filter([
            $this->_getCustomerFirstName(),
            $this->_getCustomerLastName(),
        ])));

        return $name ?: null;
    }

    private function _getOrderAddressAttribute(string $attribute): ?string
    {
        foreach (['getBillingAddress', 'getShippingAddress'] as $method) {
            $order = $this->getOrder();

            if (!$order || !method_exists($order, $method)) {
                continue;
            }

            try {
                $address = $order->{$method}();
            } catch (Throwable) {
                continue;
            }

            if (!$address) {
                continue;
            }

            try {
                $value = $address->{$attribute} ?? null;
            } catch (Throwable) {
                continue;
            }

            if ($value !== null && $value !== '') {
                return (string)$value;
            }
        }

        return null;
    }

    private function _getOrderReference(): ?string
    {
        if (!$this->orderId) {
            return null;
        }

        if ($this->_order) {
            return $this->_order->reference;
        }

        // A query loads these for all its results, so this is for a purchased ticket that wasn't in one. It also looks again
        // for an order that's in the trash or had no reference, as only a found reference is kept.
        if (!isset(self::$_orderReferences[$this->orderId])) {
            self::loadOrderReferences([$this->orderId]);
        }

        return self::$_orderReferences[$this->orderId] ?? null;
    }

    private function _logTitleFormatError(string $format, string $reason): void
    {
        // A new purchased ticket may not have its field values yet. If the format's at fault, it's logged on loading.
        if (!$this->id) {
            return;
        }

        // Titles are rendered for every purchased ticket that's loaded, so log each format once per request
        if (isset(self::$_failedTitleFormats[$format])) {
            return;
        }

        self::$_failedTitleFormats[$format] = true;

        Events::warning("Couldn’t render the purchased ticket title format “{$format}”: {$reason}");
    }
}
