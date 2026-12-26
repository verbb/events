<?php
namespace verbb\events\elements;

use verbb\events\Events;
use verbb\events\elements\actions\CancelPurchasedTickets;
use verbb\events\elements\actions\RestorePurchasedTickets;
use verbb\events\elements\conditions\purchasedtickets\PurchasedTicketCondition;
use verbb\events\elements\db\PurchasedTicketQuery;
use verbb\events\helpers\ParentElements;
use verbb\events\helpers\TicketCapacity;
use verbb\events\records\PurchasedTicket as PurchasedTicketRecord;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\elements\actions\Delete;
use craft\elements\actions\Duplicate;
use craft\elements\conditions\ElementConditionInterface;
use craft\enums\Color as UiColor;
use craft\helpers\Cp;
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
        return Craft::t('events', 'Purchased Ticket');
    }

    public static function lowerDisplayName(): string
    {
        return Craft::t('events', 'purchased ticket');
    }

    public static function pluralDisplayName(): string
    {
        return Craft::t('events', 'Purchased Tickets');
    }

    public static function pluralLowerDisplayName(): string
    {
        return Craft::t('events', 'purchased tickets');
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

    protected static function defineSources(string $context = null): array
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

        foreach (Events::$plugin->getEventTypes()->getAllEventTypes() as $eventType) {
            $sources[] = [
                'heading' => Craft::t('events', '{name} Events', [
                    'name' => $eventType->name,
                ]),
            ];

            foreach (Event::find()->typeId($eventType->id)->all() as $event) {
                $key = "eventType:$eventType->uid:event:$event->id";

                $sources[$key] = [
                    'key' => $key,
                    'label' => $event->title,
                    'criteria' => [
                        'eventId' => $event->id,
                    ],
                ];

                foreach (Session::find()->ownerId($event->id)->all() as $session) {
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

    protected static function defineActions(string $source = null): array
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
            'type' => Delete::class,
            'confirmationMessage' => Craft::t('events', 'Are you sure you want to permanently delete the selected purchased tickets? This should only be used to remove mistaken records.'),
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
    private ?User $_customer = null;
    private ?LineItem $_lineItem = null;
    private ?Order $_order = null;
    private TicketType|false|null $_fieldLayoutTicketType = null;


    // Public Methods
    // =========================================================================

    public function init(): void
    {
        // One that's being loaded doesn't have its custom field values yet, so its title is updated by the query instead
        if (!$this->id) {
            $this->updateTitle();
        }

        parent::init();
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
        // Fall back to a ticket type that's in the trash or only on another site. Craft saves an element's content from
        // its field layout, so without one a resave would wipe the values captured at checkout.
        if ($ticketType = $this->getTicketType() ?? $this->_getFieldLayoutTicketType()) {
            if ($ticketTypeFieldLayout = $ticketType->getFieldLayout()) {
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
        }

        return null;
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
            if (preg_match('/\border\b/', $eventType->purchasedTicketTitleFormat)) {
                $variables['order'] = ['reference' => $this->_getOrderReference()];
            }

            try {
                $title = Events::$plugin->getTemplates()->renderSandboxedObjectTemplate($eventType->purchasedTicketTitleFormat, $this, $variables);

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
            $parent = ParentElements::get(Event::class, $this->eventId);

            return $this->_event = $parent !== false ? $parent : Events::$plugin->getEvents()->getEventById($this->eventId);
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
            $parent = ParentElements::get(Session::class, $this->sessionId);

            return $this->_session = $parent !== false ? $parent : Events::$plugin->getSessions()->getSessionById($this->sessionId);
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
            $parent = ParentElements::get(Ticket::class, $this->ticketId);

            return $this->_ticket = $parent !== false ? $parent : Events::$plugin->getTickets()->getTicketById($this->ticketId);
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
            $parent = ParentElements::get(TicketType::class, $this->ticketTypeId);

            return $this->_ticketType = $parent !== false ? $parent : Events::$plugin->getTicketTypes()->getTicketTypeById($this->ticketTypeId);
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
            return $this->_order = Commerce::getInstance()->getOrders()->getOrderById($this->orderId);
        }

        return null;
    }

    public function setOrder(?Order $order): void
    {
        $this->_order = $order;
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
        $eventType = null;

        try {
            $eventType = $this->getEvent()?->getType();
        } catch (Exception) {
        }

        // A trashed event, or one that isn't on this site, doesn't load, but its purchased tickets still belong to its
        // event type, which is what GraphQL types are registered for
        if (!$eventType && $this->eventId) {
            $typeId = (new Query())
                ->select(['typeId'])
                ->from('{{%events_events}}')
                ->where(['id' => $this->eventId])
                ->scalar();

            $eventType = $typeId ? Events::$plugin->getEventTypes()->getEventTypeById((int)$typeId) : null;
        }

        return $eventType ? static::gqlTypeNameByContext($eventType) : 'PurchasedTicket';
    }

    public function beforeSave(bool $isNew): bool
    {
        $this->_updateSeats($isNew);

        // Disabled purchased tickets don't hold a seat, so a save that adds an enabled, active one (a duplicate, or
        // enabling a disabled one) needs a seat, as restoring a cancelled purchased ticket does. So does moving one to
        // another ticket.
        if (!$this->propagating && $this->enabled && $this->reservationStatus === self::RESERVATION_STATUS_ACTIVE && $this->eventId) {
            $duplicating = $isNew && $this->duplicateOf;
            $enabling = !$isNew && $this->id && !(new Query())->select(['enabled'])->from(Table::ELEMENTS)->where(['id' => $this->id])->scalar();
            $stored = !$isNew && $this->id && !$enabling ? (new Query())
                ->select(['ticketId', 'eventId'])
                ->from('{{%events_purchased_tickets}}')
                ->where(['id' => $this->id])
                ->one() : null;
            $moving = $stored && (int)$stored['ticketId'] !== (int)$this->ticketId;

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
            $purchasedTicketRecord = PurchasedTicketRecord::findOne($this->id);

            if (!$purchasedTicketRecord) {
                throw new Exception('Invalid purchased ticket id: ' . $this->id);
            }
        } else {
            $purchasedTicketRecord = new PurchasedTicketRecord();
            $purchasedTicketRecord->id = $this->id;
        }

        $purchasedTicketRecord->eventId = $this->eventId;
        $purchasedTicketRecord->sessionId = $this->sessionId;
        $purchasedTicketRecord->ticketId = $this->ticketId;
        $purchasedTicketRecord->ticketTypeId = $this->ticketTypeId;
        $purchasedTicketRecord->orderId = $this->orderId;
        $purchasedTicketRecord->lineItemId = $this->lineItemId;
        $purchasedTicketRecord->seats = $this->seats;
        $purchasedTicketRecord->checkedIn = (bool)$this->checkedIn;
        $purchasedTicketRecord->checkedInDate = $this->checkedInDate;
        $purchasedTicketRecord->reservationStatus = $this->reservationStatus;
        $purchasedTicketRecord->cancelledAt = $this->cancelledAt;
        $purchasedTicketRecord->cancelledReason = $this->cancelledReason;
        $purchasedTicketRecord->cancelledById = $this->cancelledById;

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

        $purchasedTicketRecord->save(false);

        // Its custom field values are set by now. Leave a title that something else has changed since it was rendered.
        if ($this->title === $this->_renderedTitle) {
            $this->updateTitle();
        }

        parent::afterSave($isNew);
    }

    public function beforeRestore(): bool
    {
        // An active purchased ticket can't come back onto a session in the trash (or gone), where it would hold a seat
        // until garbage collection strips its session. Cancelled ones can, so upgrades can still rescue trashed records,
        // and `PurchasedTickets::canRestorePurchasedTicket()` keeps them cancelled. Sessions may not be on this site.
        if (
            $this->reservationStatus === self::RESERVATION_STATUS_ACTIVE &&
            $this->sessionId &&
            !Session::find()->id($this->sessionId)->site('*')->status(null)->exists()
        ) {
            return false;
        }

        return parent::beforeRestore();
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

    protected function cpEditUrl(): ?string
    {
        $user = Craft::$app->getUser()->getIdentity();

        if ($user && !$user->can('events-editPurchasedTickets')) {
            return null;
        }

        return UrlHelper::cpUrl("events/purchased-tickets/{$this->id}");
    }


    // Private Methods
    // =========================================================================

    /**
     * Sets the seats this purchased ticket takes from its ticket type, if it's new or has moved to another ticket type.
     * Otherwise it keeps the seats it was sold with, even when the ticket type's Seats Per Ticket has changed since.
     */
    private function _updateSeats(bool $isNew): void
    {
        $stored = !$isNew && $this->id ? (new Query())
            ->select(['ticketTypeId', 'seats'])
            ->from('{{%events_purchased_tickets}}')
            ->where(['id' => $this->id])
            ->one() : null;

        $hasMoved = $stored && $this->ticketTypeId && (int)$stored['ticketTypeId'] !== $this->ticketTypeId && (int)$stored['seats'] === $this->seats;

        if ($this->seats === null || $hasMoved) {
            $this->seats = max(1, (int)(new Query())
                ->select(['seatsPerTicket'])
                ->from('{{%events_ticket_types}}')
                ->where(['id' => $this->ticketTypeId])
                ->scalar());
        }
    }

    private function _getFieldLayoutTicketType(): ?TicketType
    {
        if (!$this->ticketTypeId) {
            return null;
        }

        if ($this->_fieldLayoutTicketType === null) {
            $this->_fieldLayoutTicketType = TicketType::find()
                ->id($this->ticketTypeId)
                ->site('*')
                ->unique()
                ->status(null)
                ->trashed(null)
                ->one() ?? false;
        }

        return $this->_fieldLayoutTicketType ?: null;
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

        // Titles are rendered for every purchased ticket that's loaded, and an order's tickets usually load together,
        // so read only the reference and keep it for the request. A queue worker keeps it until the worker restarts,
        // so a reference edited in the control panel can show there for a while. Only a found reference is kept.
        // Trashed orders are left out, as `getOrder()` leaves them out.
        if (!isset(self::$_orderReferences[$this->orderId])) {
            $reference = (new Query())
                ->select(['orders.reference'])
                ->from(['orders' => CommerceTable::ORDERS])
                ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[orders.id]]')
                ->where(['orders.id' => $this->orderId, 'elements.dateDeleted' => null])
                ->scalar();

            if (!is_string($reference) || $reference === '') {
                return null;
            }

            self::$_orderReferences[$this->orderId] = $reference;
        }

        return self::$_orderReferences[$this->orderId];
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
