<?php
namespace verbb\events\elements;

use verbb\events\Events;
use verbb\events\elements\db\TicketQuery;
use verbb\events\events\CustomizeEventSnapshotDataEvent;
use verbb\events\events\CustomizeEventSnapshotFieldsEvent;
use verbb\events\events\CustomizeTicketSnapshotDataEvent;
use verbb\events\events\CustomizeTicketSnapshotFieldsEvent;
use verbb\events\helpers\TicketHelper;
use verbb\events\helpers\ParentElements;
use verbb\events\helpers\TicketCapacity;
use verbb\events\helpers\TicketFormats;
use verbb\events\helpers\TicketPurchasableStoreSync;
use verbb\events\records\Ticket as TicketRecord;

use Craft;
use craft\base\Element;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\App;
use craft\helpers\ArrayHelper;
use craft\helpers\DateTimeHelper;
use craft\helpers\Html;
use craft\helpers\StringHelper;

use craft\commerce\Plugin as Commerce;
use craft\commerce\base\Purchasable;
use craft\commerce\behaviors\CurrencyAttributeBehavior;
use craft\commerce\db\Table as CommerceTable;
use craft\commerce\elements\Order;
use craft\commerce\models\LineItem;
use craft\commerce\models\OrderNotice;
use craft\commerce\models\ShippingCategory;
use craft\commerce\models\Store;
use craft\commerce\models\TaxCategory;

use yii\base\Component;
use yii\base\Exception;

use DateTimeZone;
use ReflectionMethod;
use Throwable;

class Ticket extends Purchasable
{
    // Constants
    // =========================================================================

    public const EVENT_AFTER_CAPTURE_EVENT_SNAPSHOT = 'afterCaptureEventSnapshot';
    public const EVENT_AFTER_CAPTURE_TICKET_SNAPSHOT = 'afterCaptureTicketSnapshot';
    public const EVENT_BEFORE_CAPTURE_EVENT_SNAPSHOT = 'beforeCaptureEventSnapshot';
    public const EVENT_BEFORE_CAPTURE_TICKET_SNAPSHOT = 'beforeCaptureTicketSnapshot';


    // Static Methods
    // =========================================================================

    public static function displayName(): string
    {
        // Craft’s own jobs, such as a queued resave, use this in their names, where an error would stop the rest of the queue.
        // Events’ translations aren’t available while it’s disabled.
        return Events::$plugin ? Craft::t('events', 'Ticket') : 'Ticket';
    }

    public static function lowerDisplayName(): string
    {
        return Events::$plugin ? Craft::t('events', 'ticket') : 'ticket';
    }

    public static function pluralDisplayName(): string
    {
        return Events::$plugin ? Craft::t('events', 'Tickets') : 'Tickets';
    }

    public static function pluralLowerDisplayName(): string
    {
        return Events::$plugin ? Craft::t('events', 'tickets') : 'tickets';
    }

    public static function refHandle(): ?string
    {
        return 'ticket';
    }

    public static function hasStatuses(): bool
    {
        return true;
    }

    public static function hasInventory(): bool
    {
        // Events allocates capacity through purchased tickets, not Commerce inventory locations.
        return false;
    }

    public static function find(): TicketQuery
    {
        return new TicketQuery(static::class);
    }

    public static function gqlTypeNameByContext(mixed $context): string
    {
        return $context->handle . '_Ticket';
    }

    public static function gqlScopesByContext(mixed $context): array
    {
        return ['eventsEventTypes.' . $context->uid];
    }

    protected static function defineFieldLayouts(?string $source): array
    {
        // Being attached to an event element means we always have context, so improve performance
        // by not loading in all field layouts for this element type.
        return [];
    }

    protected static function defineSources(?string $context = null): array
    {
        return [
            [
                'key' => '*',
                'label' => Craft::t('events', 'All tickets'),
                'defaultSort' => ['sessionOrder', 'asc'],
            ],
            [
                'key' => 'current',
                'label' => Craft::t('events', 'Current and upcoming'),
                'criteria' => [
                    'sessionEnded' => false,
                ],
                'defaultSort' => ['sessionOrder', 'asc'],
            ],
        ];
    }

    protected static function defineSearchableAttributes(): array
    {
        // The description is the name shown for a ticket, which doesn't include the event by default
        return ['description', 'event', 'sku', 'price', 'capacity'];
    }

    protected static function defineSortOptions(): array
    {
        return [
            // The default sort for ticket indexes, selection modals and the event page's Tickets panel, as ticket queries
            // default to this order. The owner joins it needs are added in `TicketQuery::beforePrepare()`.
            [
                'label' => Craft::t('events', 'Session Order'),
                'attribute' => 'sessionOrder',
                // Craft applies the chosen direction to the first column only, so give the rest the same one
                'orderBy' => fn(int $dir) => [
                    'sessionOwners.sortOrder',
                    'typeOwners.sortOrder ' . ($dir === SORT_DESC ? 'desc' : 'asc'),
                    'elements.id ' . ($dir === SORT_DESC ? 'desc' : 'asc'),
                ],
                'defaultDir' => 'asc',
            ],
            'title' => Craft::t('events', 'Title'),
            'sku' => Craft::t('events', 'SKU'),
            // 'price' => Craft::t('events', 'Price'),
            // 'capacity' => Craft::t('events', 'Capacity'),
        ];
    }

    protected static function defineTableAttributes(): array
    {
        return [
            'event' => ['label' => Craft::t('events', 'Event')],
            'session' => ['label' => Craft::t('events', 'Session')],
            'type' => ['label' => Craft::t('events', 'Type')],
            'sku' => ['label' => Craft::t('events', 'SKU')],
            'price' => ['label' => Craft::t('events', 'Price')],
            'capacity' => ['label' => Craft::t('events', 'Capacity')],
            'purchased' => ['label' => Craft::t('events', 'Purchased')],
            'available' => ['label' => Craft::t('events', 'Available')],
        ];
    }

    protected static function defineDefaultTableAttributes(string $source): array
    {
        return ['price', 'capacity', 'purchased', 'available'];
    }


    // Properties
    // =========================================================================

    public ?int $eventId = null;
    public ?int $sessionId = null;
    public ?int $typeId = null;

    private float|false|null $_catalogBasePrice = null;
    private ?Event $_event = null;
    private ?Session $_session = null;
    private ?TicketType $_type = null;
    private ?int $_storeSiteId = null;
    private ?bool $_enabledBeforeFallback = null;


    // Public Methods
    // =========================================================================

    public function __get($name)
    {
        // Tickets use the session's field layout, but hold no values for its fields. Craft reads a field before an element's
        // own getter, so a session field with a handle like `type` would hide the ticket type, and break ticket titles.
        $isField = $this->fieldByHandle($name) !== null || array_key_exists($name, $this->getGeneratedFieldValues());

        if ($isField && $this->_hasGetter($name)) {
            return Component::__get($name);
        }

        return parent::__get($name);
    }

    public function init(): void
    {
        // Retain Commerce's line-item stock validation against our calculated capacity.
        $this->inventoryTracked = true;

        if ($eventType = $this->getEvent()?->getType()) {
            try {
                // Title and SKU are dynamic. The title format isn't validated, so keep it within the title column's length.
                $this->title = mb_substr($this->getDescription(), 0, 255);

                if (!$this->sku && $eventType->ticketSkuFormat) {
                    $this->sku = $this->_renderSku($eventType->ticketSkuFormat);
                }
            } catch (Throwable $e) {
            }
        }

        // Set purchasable properties from the ticket type
        $this->promotable = $this->getType()?->promotable ?? true;
        $this->minQty = $this->getType()?->minQty ?? null;
        $this->maxQty = $this->getType()?->maxQty ?? null;

        // Protect against an invalid event/session/type - these must be set to be purchasable
        if (!$this->getEvent() || !$this->getSession() || !$this->getType()) {
            $this->_enabledBeforeFallback = $this->enabled;
            $this->enabled = false;
            $this->title = sprintf('%s %s', static::displayName(), $this->id);
        }

        parent::init();
    }

    public function behaviors(): array
    {
        $behaviors = parent::behaviors();

        $behaviors['currencyAttributes'] = [
            'class' => CurrencyAttributeBehavior::class,
            'defaultCurrency' => Commerce::getInstance()->getPaymentCurrencies()->getPrimaryPaymentCurrencyIso(),
            'currencyAttributes' => $this->currencyAttributes(),
        ];

        return $behaviors;
    }

    public function getDescription(): string
    {
        if ($eventType = $this->getEvent()?->getType()) {
            try {
                return TicketFormats::render($eventType->ticketTitleFormat, $this);
            } catch (Throwable $e) {
            }
        }

        return parent::getDescription();
    }

    public function getStatus(): ?string
    {
        // Check for parent type/session/event disabled state, which should be inherited
        if ($event = $this->getEvent()) {
            if (!$event->enabled || !$event->getEnabledForSite()) {
                return Element::STATUS_DISABLED;
            }
        }

        if ($session = $this->getSession()) {
            if (!$session->enabled || !$session->getEnabledForSite()) {
                return Element::STATUS_DISABLED;
            }
        }

        if ($ticketType = $this->getType()) {
            if (!$ticketType->enabled || !$ticketType->getEnabledForSite()) {
                return Element::STATUS_DISABLED;
            }
        }

        return parent::getStatus();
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

    public function setEvent(Event $event): void
    {
        $this->_event = $event;
        $this->eventId = $event->id;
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

    public function setSession(Session $session): void
    {
        $this->_session = $session;
        $this->sessionId = $session->id;
    }

    public function getType(): ?TicketType
    {
        if ($this->_type) {
            return $this->_type;
        }

        if ($this->typeId) {
            return $this->_type = ParentElements::find(TicketType::class, $this->typeId);
        }

        return null;
    }

    public function setType(TicketType $type): void
    {
        $this->_type = $type;
        $this->typeId = $type->id;
    }

    public function getPromotionRelationSource(): array
    {
        return [$this->id, $this->getEvent()?->id];
    }

    public function getSupportedSites(): array
    {
        $owner = $this->getEvent();

        $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;

        if (!$owner) {
            return [$primarySiteId];
        }

        $sites = $owner->getSupportedSites();

        // Tickets aren't localized, so Craft saves and queries them on the primary site. Keep it supported when the
        // event's type isn't enabled for it, or the ticket can't be saved or found.
        if (!in_array($primarySiteId, array_column($sites, 'siteId'))) {
            array_unshift($sites, ['siteId' => $primarySiteId, 'enabledByDefault' => true]);
        }

        return $sites;
    }

    public function setStoreSiteId(?int $siteId): void
    {
        $this->_storeSiteId = $siteId;
    }

    public function getStore(): Store
    {
        // Tickets aren't localized, so they always sit on the primary site. `TicketQuery` records the site a ticket was
        // fetched for (such as an order's site), so Commerce uses that site's store.
        if ($this->_storeSiteId !== null && ($store = Commerce::getInstance()->getStores()->getStoreBySiteId($this->_storeSiteId))) {
            return $store;
        }

        return parent::getStore();
    }

    public function getTaxCategoryId(): int
    {
        $taxCategoryId = $this->getEvent()?->getType()?->taxCategoryId ?? null;

        if ($taxCategoryId && !Commerce::getInstance()->getTaxCategories()->getTaxCategoryById($taxCategoryId)) {
            $taxCategoryId = null;
        }

        if (!$taxCategoryId) {
            $defaultTaxCategory = Commerce::getInstance()->getTaxCategories()->getDefaultTaxCategory();
            $taxCategoryId = $defaultTaxCategory?->id;
        }

        if (!$taxCategoryId) {
            $taxCategories = Commerce::getInstance()->getTaxCategories()->getAllTaxCategories();
            $taxCategoryId = reset($taxCategories)->id ?? null;
        }

        if (!$taxCategoryId) {
            throw new Exception('Unable to resolve a Commerce tax category for ticket purchasables.');
        }

        return $taxCategoryId;
    }

    public function getTaxCategory(): TaxCategory
    {
        $taxCategory = Commerce::getInstance()->getTaxCategories()->getTaxCategoryById($this->getTaxCategoryId());

        if ($taxCategory) {
            return $taxCategory;
        }

        throw new Exception('Unable to load the resolved Commerce tax category for ticket purchasables.');
    }

    public function getShippingCategoryId(): int
    {
        $shippingCategoryId = $this->getEvent()?->getType()?->shippingCategoryId ?? null;

        // Shipping categories belong to a store, so resolve them in the ticket's store rather than the request's.
        $storeId = $this->getStoreId();

        if ($shippingCategoryId && !Commerce::getInstance()->getShippingCategories()->getShippingCategoryById($shippingCategoryId, $storeId)) {
            $shippingCategoryId = null;
        }

        if (!$shippingCategoryId) {
            if ($storeId) {
                $defaultShippingCategory = Commerce::getInstance()->getShippingCategories()->getDefaultShippingCategory($storeId);
                $shippingCategoryId = $defaultShippingCategory?->id;
            }
        }

        if (!$shippingCategoryId) {
            $shippingCategories = Commerce::getInstance()->getShippingCategories()->getAllShippingCategories($storeId);
            $shippingCategoryId = reset($shippingCategories)->id ?? null;
        }

        if (!$shippingCategoryId) {
            throw new Exception('Unable to resolve a Commerce shipping category for ticket purchasables.');
        }

        return $shippingCategoryId;
    }

    public function getShippingCategory(): ShippingCategory
    {
        $shippingCategory = Commerce::getInstance()->getShippingCategories()->getShippingCategoryById($this->getShippingCategoryId(), $this->getStoreId());

        if ($shippingCategory) {
            return $shippingCategory;
        }

        throw new Exception('Unable to load the resolved Commerce shipping category for ticket purchasables.');
    }

    public function getBasePrice(): float
    {
        return (float)($this->getType()?->price ?? 0);
    }

    public function getPrice(): float
    {
        $price = $this->getBasePrice();
        $catalogPrice = parent::getPrice();

        // Commerce works out catalog prices, including regular-price catalog pricing rules, from its stored copy of the
        // ticket type's price, then regenerates them in a queue job after that copy changes. Only use a catalog price
        // that differs from the ticket type price once Commerce has regenerated them from the current ticket type price,
        // so an outdated copy, or catalog prices still waiting for that job, can't bring back an old price.
        if ($catalogPrice === null || round($catalogPrice, 4) === round($price, 4) || !$this->_hasCurrentCatalogPrices($price)) {
            return $price;
        }

        return $catalogPrice;
    }

    public function getStock(): int
    {
        return intdiv($this->getRemainingSeats(), max(1, $this->getType()?->seatsPerTicket ?? 1));
    }

    public function getRemainingSeats(): int
    {
        $limits = [$this->getTicketTypeRemainingStock()];

        if (($sessionRemaining = $this->getSessionRemainingStock()) !== null) {
            $limits[] = $sessionRemaining;
        }

        if (($eventRemaining = $this->getEventRemainingStock()) !== null) {
            $limits[] = $eventRemaining;
        }

        return max(0, min($limits));
    }

    public function getCapacity(): int
    {
        $limits = [$this->getTicketTypeCapacityLimit()];

        if (($sessionCapacity = $this->getSession()?->getCapacityLimit()) !== null) {
            $limits[] = $sessionCapacity;
        }

        $eventCapacity = $this->getEvent()?->capacity;

        if ($eventCapacity !== null && $eventCapacity !== '') {
            $limits[] = (int)$eventCapacity;
        }

        return min($limits);
    }

    public function getPurchasedTicketsCount(): int
    {
        // Counts are memoised and loaded for the whole query result, as availability is often checked per ticket.
        return Events::$plugin->getPurchasedTickets()->getMemoisedCount('ticketId', $this);
    }

    /**
     * Returns whether the ticket's event, session and ticket type are all enabled for a site.
     */
    private function _isEnabledForSite(int $siteId): bool
    {
        $event = $this->getEvent();

        // Its status has already been checked, and its session and ticket type were loaded from the same site
        if ($event->siteId === $siteId) {
            return true;
        }

        $ids = [$event->id, $this->getSession()->id, $this->getType()->id];

        return (int)(new Query())
            ->from([Table::ELEMENTS_SITES])
            ->where(['elementId' => $ids, 'siteId' => $siteId, 'enabled' => true])
            ->count() === count($ids);
    }

    /**
     * Returns whether the ticket's session has ended. All-day sessions end at the end of their last day, whatever time
     * their end date has (they're stored from midnight, and the control panel can also save a time).
     */
    private function _hasSessionEnded(): bool
    {
        $session = $this->getSession();
        $endDate = $session?->endDate;

        if (!$endDate) {
            return false;
        }

        if ($session->allDay) {
            // The system time zone, as session titles use, not the control panel user's, so every request agrees
            $timeZone = App::parseEnv(Craft::$app->getConfig()->getGeneral()->timezone ?? Craft::$app->getProjectConfig()->get('system.timeZone')) ?: Craft::$app->getTimeZone();
            $endDate = (clone $endDate)->setTimezone(new DateTimeZone($timeZone))->setTime(0, 0)->modify('+1 day');
        }

        return $endDate->getTimestamp() < DateTimeHelper::currentTimeStamp();
    }

    private function getTicketTypeCapacityLimit(): int
    {
        $ticketCapacity = $this->getType()?->capacity;

        if ($ticketCapacity === null || $ticketCapacity === '') {
            return PHP_INT_MAX;
        }

        return (int)$ticketCapacity;
    }

    private function getTicketTypeRemainingStock(): int
    {
        return max(0, $this->getTicketTypeCapacityLimit() - $this->getPurchasedTicketsCount());
    }

    private function getSessionRemainingStock(): ?int
    {
        return $this->getSession()?->getRemainingSeatsCount();
    }

    private function getEventRemainingStock(): ?int
    {
        $event = $this->getEvent();

        if (!$event || $event->capacity === null || $event->capacity === '') {
            return null;
        }

        return max(0, (int)$event->capacity - $event->getPurchasedSeatsCount());
    }

    /**
     * Loads the base price for this ticket and the rest of its query result, as listings read every ticket's price. They're
     * kept on the tickets, like the catalog prices they were loaded with, so tickets loaded later get current ones.
     */
    private function _loadCatalogBasePrices(): void
    {
        $storeId = $this->getStoreId();
        $tickets = [];

        foreach ($this->elementQueryResult ?? [] as $ticket) {
            if ($ticket instanceof self && $ticket->id && $ticket->_catalogBasePrice === null && $ticket->getStoreId() === $storeId) {
                $tickets[$ticket->id] = $ticket;
            }
        }

        $tickets[$this->id] = $this;

        foreach (array_chunk($tickets, 1000, true) as $chunk) {
            $basePrices = (new Query())
                ->select(['purchasableId', 'price' => 'MIN([[price]])'])
                ->from([CommerceTable::CATALOG_PRICING])
                ->where([
                    'purchasableId' => array_keys($chunk),
                    'storeId' => $storeId,
                    'catalogPricingRuleId' => null,
                    'isPromotionalPrice' => false,
                ])
                ->groupBy(['purchasableId'])
                ->pairs();

            foreach ($chunk as $id => $ticket) {
                $ticket->_catalogBasePrice = isset($basePrices[$id]) ? (float)$basePrices[$id] : false;
            }
        }
    }

    private function _hasCurrentCatalogPrices(float $price): bool
    {
        if (!$this->id) {
            return false;
        }

        // Commerce regenerates a purchasable's catalog prices together, starting from a base price row copied from its
        // stored price. When that row matches the ticket type price, the rule prices were worked out from it too.
        if ($this->_catalogBasePrice === null) {
            $this->_loadCatalogBasePrices();
        }

        return $this->_catalogBasePrice !== false && round($this->_catalogBasePrice, 4) === round($price, 4);
    }

    private function _hasGetter(string $name): bool
    {
        return method_exists($this, "get$name") && (new ReflectionMethod($this, "get$name"))->isPublic();
    }

    public function getIsShippable(): bool
    {
        return Events::$plugin->getSettings()->ticketsShippable;
    }

    public function getIsAvailable(): bool
    {
        // A ticket is sold on the current site, but its event can have been loaded from another one
        return $this->_getIsAvailable(Craft::$app->getSites()->getCurrentSite()->id);
    }

    /**
     * Returns whether the ticket is available on a site, such as the site of an order that's being edited from another one.
     *
     * @internal
     */
    public function getIsAvailableForSite(int $siteId): bool
    {
        if ($this->getEvent()?->siteId === $siteId) {
            return $this->_getIsAvailable($siteId);
        }

        // The event can have another status there, so load it from that site
        $ticket = self::find()->id($this->id)->eventSiteId($siteId)->status(null)->one();

        return $ticket !== null && $ticket->_getIsAvailable($siteId);
    }

    private function _getIsAvailable(int $siteId): bool
    {
        $event = $this->getEvent();

        if (!$event || !$this->getSession() || !$this->getType()) {
            return false;
        }

        // Publication controls purchasing; future session dates still allow advance sales.
        if ($event->getIsDraft() || $event->getIsRevision() || $event->getStatus() !== Event::STATUS_LIVE) {
            return false;
        }

        if (!$this->_isEnabledForSite($siteId)) {
            return false;
        }

        if ($this->getStatus() !== Element::STATUS_ENABLED) {
            return false;
        }

        // Ticket type sale windows are shared by every session, so stop selling each session's tickets once it has ended
        if (Events::$plugin->getSettings()->stopSalesWhenSessionsEnd && $this->_hasSessionEnded()) {
            return false;
        }

        $type = $this->getType();

        if (!$this->getStock()) {
            return false;
        }

        $currentTime = DateTimeHelper::currentTimeStamp();

        if ($type->availableFrom) {
            $availableFrom = $type->availableFrom->getTimestamp();

            if ($availableFrom > $currentTime) {
                return false;
            }
        }

        if ($type->availableTo) {
            $availableTo = $type->availableTo->getTimestamp();

            if ($availableTo < $currentTime) {
                return false;
            }
        }

        return true;
    }

    public function afterOrderComplete(Order $order, LineItem $lineItem): void
    {
        TicketCapacity::allocateOrder($order);
    }

    public function populateLineItem(LineItem $lineItem): void
    {
        parent::populateLineItem($lineItem);

        // Commerce skips quantity normalization for purchasables without warehouse inventory.
        if (($order = $lineItem->getOrder()) && !$order->isCompleted) {
            $stock = $this->getStock();

            // Commerce 5.3 added out-of-stock purchasing. Earlier releases never allow it.
            $outOfStockAllowed = method_exists($this, 'getIsOutOfStockPurchasingAllowed') && $this->getIsOutOfStockPurchasingAllowed();

            if (!$outOfStockAllowed && $this->inventoryTracked && $stock > 0 && $lineItem->qty > $stock) {
                $order->addNotice(new OrderNotice([
                    'type' => 'lineItemMaxStockReached',
                    'attribute' => "lineItems.$lineItem->id.qty",
                    'message' => Craft::t('commerce', '{description} only has {stock} in stock.', [
                        'description' => $lineItem->getDescription(),
                        'stock' => $stock,
                    ]),
                ]));
                $lineItem->qty = $stock;
            }
        }
    }

    public function getLineItemRules(LineItem $lineItem): array
    {
        $rules = parent::getLineItemRules($lineItem);

        if (!$lineItem->getOrder()->isCompleted) {
            $rules[] = ['qty', function() use ($lineItem): void {
                foreach (TicketCapacity::getOrderErrors($lineItem->getOrder()) as $error) {
                    $lineItem->addError('qty', $error);
                }
            }];
        }

        return $rules;
    }

    public function getSnapshot(): array
    {
        $data = parent::getSnapshot();
        $data['cpEditUrl'] = $this->getCpEditUrl();

        // Default Event custom field handles
        $eventFields = [];
        $eventFieldsEvent = new CustomizeEventSnapshotFieldsEvent([
            'event' => $this->getEvent(),
            'fields' => $eventFields,
        ]);

        // Allow plugins to modify Event fields to be fetched
        if ($this->hasEventHandlers(self::EVENT_BEFORE_CAPTURE_EVENT_SNAPSHOT)) {
            $this->trigger(self::EVENT_BEFORE_CAPTURE_EVENT_SNAPSHOT, $eventFieldsEvent);
        }

        // Event Attributes
        if ($event = $this->getEvent()) {
            $eventAttributes = $event->attributes();

            // Remove custom fields
            if (($fieldLayout = $event->getFieldLayout()) !== null) {
                foreach ($fieldLayout->getCustomFields() as $field) {
                    ArrayHelper::removeValue($eventAttributes, $field->handle);
                }
            }

            // Add back the custom fields they want
            foreach ($eventFieldsEvent->fields as $field) {
                $eventAttributes[] = $field;
            }

            $data['event'] = $this->getEvent()->toArray($eventAttributes, [], false);

            $eventDataEvent = new CustomizeEventSnapshotDataEvent([
                'event' => $this->getEvent(),
                'fieldData' => $data['event'],
            ]);
        } else {
            $eventDataEvent = new CustomizeEventSnapshotDataEvent([
                'event' => $this->getEvent(),
                'fieldData' => [],
            ]);
        }

        // Allow plugins to modify captured Event data
        if ($this->hasEventHandlers(self::EVENT_AFTER_CAPTURE_EVENT_SNAPSHOT)) {
            $this->trigger(self::EVENT_AFTER_CAPTURE_EVENT_SNAPSHOT, $eventDataEvent);
        }

        $data['event'] = $eventDataEvent->fieldData;

        // Default Ticket custom field handles
        $ticketFields = [];
        $ticketFieldsEvent = new CustomizeTicketSnapshotFieldsEvent([
            'ticket' => $this,
            'fields' => $ticketFields,
        ]);

        // Allow plugins to modify fields to be fetched
        if ($this->hasEventHandlers(self::EVENT_BEFORE_CAPTURE_TICKET_SNAPSHOT)) {
            $this->trigger(self::EVENT_BEFORE_CAPTURE_TICKET_SNAPSHOT, $ticketFieldsEvent);
        }

        $ticketAttributes = $this->attributes();

        // Remove custom fields, but keep the ticket's own property when a field has the same handle
        if (($fieldLayout = $this->getFieldLayout()) !== null) {
            foreach ($fieldLayout->getCustomFields() as $field) {
                if (!property_exists($this, $field->handle) && !$this->_hasGetter($field->handle)) {
                    ArrayHelper::removeValue($ticketAttributes, $field->handle);
                }
            }
        }

        // Add back the custom fields they want
        foreach ($ticketFieldsEvent->fields as $field) {
            $ticketAttributes[] = $field;
        }

        $ticketData = $this->toArray($ticketAttributes, [], false);

        $ticketDataEvent = new CustomizeTicketSnapshotDataEvent([
            'ticket' => $this,
            'fieldData' => $ticketData,
        ]);

        // Allow plugins to modify captured Ticket data
        if ($this->hasEventHandlers(self::EVENT_AFTER_CAPTURE_TICKET_SNAPSHOT)) {
            $this->trigger(self::EVENT_AFTER_CAPTURE_TICKET_SNAPSHOT, $ticketDataEvent);
        }

        return array_merge($ticketDataEvent->fieldData, $data);
    }

    public function getGqlTypeName(): string
    {
        $event = $this->getEvent();

        if (!$event) {
            return 'Ticket';
        }

        try {
            $eventType = $event->getType();
        } catch (Exception) {
            return 'Ticket';
        }

        return static::gqlTypeNameByContext($eventType);
    }

    public function beforeSave(bool $isNew): bool
    {
        $event = $this->getEvent();
        $eventType = $event->getType();

        // Re-saving (such as `resave/events-tickets`) applies the current SKU format to existing tickets. Other saves
        // keep the SKU, which is only generated for new tickets.
        if ($this->resaving && $eventType->ticketSkuFormat) {
            try {
                $sku = $this->_renderSku($eventType->ticketSkuFormat);

                if ($sku !== '') {
                    $this->sku = $sku;
                }
            } catch (Throwable $e) {
                // As in `init()`, a format that can't be rendered for this ticket keeps its SKU, rather than failing
                // the save
                Events::error('Unable to render the SKU format for ticket {id}: {message}', [
                    'id' => $this->id,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        if (!$this->sku) {
            $this->sku = StringHelper::randomString(10);
        }

        // `init()` disables tickets whose session or ticket type can't be loaded, for example while it's in the trash.
        // Keep that out of the database, so the ticket is back on sale when the session or ticket type is restored.
        if ($this->_enabledBeforeFallback !== null && $this->enabled === false) {
            $this->enabled = $this->_enabledBeforeFallback;
        }

        // Set the field layout
        $this->fieldLayoutId = $eventType->sessionFieldLayoutId;

        return parent::beforeSave($isNew);
    }

    public function afterSave(bool $isNew): void
    {
        if (!$isNew) {
            $record = TicketRecord::findOne($this->id);

            if (!$record) {
                throw new Exception('Invalid ticket ID: ' . $this->id);
            }
        } else {
            $record = new TicketRecord();
            $record->id = $this->id;
        }

        $record->eventId = $this->eventId;
        $record->sessionId = $this->sessionId;
        $record->typeId = $this->typeId;

        $record->save(false);

        TicketFormats::forStorage(fn() => parent::afterSave($isNew));

        TicketPurchasableStoreSync::syncTicketToAllStores($this);
    }

    public function beforeDelete(): bool
    {
        // If there are any purchased tickets for this ticket, then it cannot be deleted
        if (Events::$plugin->getPurchasedTickets()->getPurchasedTicketElementCountForTicket($this->id, true)) {
            return false;
        }

        return parent::beforeDelete();
    }


    // Protected Methods
    // =========================================================================

    protected function cacheTags(): array
    {
        // Match the `event:<id>` tag `TicketQuery` adds for `eventId` and `ownerId`, so saving a ticket refreshes cached
        // ticket queries for its event.
        return $this->eventId ? ["event:$this->eventId"] : [];
    }

    protected function searchKeywords(string $attribute): string
    {
        return TicketFormats::forStorage(fn(): string => parent::searchKeywords($attribute));
    }

    protected function attributeHtml(string $attribute): string
    {
        if ($attribute === 'sku') {
            return Html::encode($this->getSkuAsText());
        }

        if ($attribute === 'price') {
            return $this->basePriceAsCurrency;
        }

        if ($attribute === 'capacity') {
            // An unlimited capacity is stored as `PHP_INT_MAX`. Show it as the Events index does.
            $capacity = $this->getCapacity();

            return $capacity >= PHP_INT_MAX / 2 ? Craft::t('events', 'Unlimited') : (string)$capacity;
        }

        if ($attribute === 'purchased') {
            return $this->getPurchasedTicketsCount();
        }

        if ($attribute === 'available') {
            if (!$this->enabled) {
                return 0;
            }

            // Remaining seats stay close to `PHP_INT_MAX` while no capacity limits the ticket.
            $remainingSeats = $this->getRemainingSeats();

            return $remainingSeats >= PHP_INT_MAX / 2 ? "\u{2014}" : (string)$remainingSeats;
        }

        return Element::attributeHtml($attribute);
    }

    protected function cpEditUrl(): ?string
    {
        // Tickets have no edit page of their own, so link to the event that generates them.
        return $this->getEvent()?->getCpEditUrl();
    }


    // Private Methods
    // =========================================================================

    /**
     * Renders the SKU to store, with the title that's stored alongside it, as the format can use `{title}`. The current one
     * can be in a queue worker's language, or a placeholder when the session or ticket type can't be loaded.
     */
    private function _renderSku(string $format): string
    {
        return TicketFormats::forStorage(function() use ($format): string {
            $title = $this->title;

            if ($this->getSession() && $this->getType()) {
                $this->title = mb_substr($this->getDescription(), 0, 255);
            }

            try {
                return TicketFormats::render($format, $this);
            } finally {
                $this->title = $title;
            }
        });
    }
}
