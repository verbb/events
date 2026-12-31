<?php
namespace verbb\events\elements;

use verbb\events\Events;
use verbb\events\web\assets\cp\EventEditAsset;
use verbb\events\elements\conditions\events\EventCondition;
use verbb\events\elements\conditions\events\EventTypeConditionRule;
use verbb\events\elements\db\EventQuery;
use verbb\events\elements\db\SessionQuery;
use verbb\events\elements\db\TicketQuery;
use verbb\events\elements\db\TicketTypeQuery;
use verbb\events\elements\traits\IntegerInputTrait;
use verbb\events\elements\traits\PurchasedTicketTrait;
use verbb\events\helpers\NestedElementPermissions;
use verbb\events\helpers\ParentElements;
use verbb\events\helpers\TicketDescriptions;
use verbb\events\helpers\TicketPurchasableStoreSync;
use verbb\events\models\EventTicketUpdate;
use verbb\events\models\EventType;
use verbb\events\records\Event as EventRecord;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\actions\Restore;
use craft\elements\conditions\ElementConditionInterface;
use craft\elements\db\EagerLoadPlan;
use craft\elements\db\ElementQueryInterface;
use craft\elements\NestedElementManager;
use craft\elements\User;
use craft\enums\PropagationMethod;
use craft\errors\InvalidPluginException;
use craft\helpers\ArrayHelper;
use craft\helpers\Cp;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Html;
use craft\helpers\Json;
use craft\helpers\Queue;
use craft\helpers\UrlHelper;
use craft\i18n\Locale;
use craft\models\FieldLayout;
use craft\queue\jobs\UpdateSearchIndex;
use craft\validators\DateCompareValidator;
use craft\validators\DateTimeValidator;

use yii\base\Exception;
use yii\base\InvalidConfigException;
use yii\db\Expression;

use DateTime;

use Illuminate\Support\Collection;

use Jsvrcek\ICS\Model\CalendarEvent;

use Throwable;

class Event extends Element
{
    // Constants
    // =========================================================================

    public const STATUS_LIVE = 'live';
    public const STATUS_PENDING = 'pending';
    public const STATUS_EXPIRED = 'expired';


    // Static Methods
    // =========================================================================

    public static function displayName(): string
    {
        // Craft’s own jobs, such as a queued resave, use this in their names, where an error would stop the rest of the queue.
        // Events’ translations aren’t available while it’s disabled.
        return Events::$plugin ? Craft::t('events', 'Event') : 'Event';
    }

    public static function lowerDisplayName(): string
    {
        return Events::$plugin ? Craft::t('events', 'event') : 'event';
    }

    public static function pluralDisplayName(): string
    {
        return Events::$plugin ? Craft::t('events', 'Events') : 'Events';
    }

    public static function pluralLowerDisplayName(): string
    {
        return Events::$plugin ? Craft::t('events', 'events') : 'events';
    }

    public static function refHandle(): ?string
    {
        // Craft doesn’t load the Events field while Events is disabled, so its waiting “Replacing event relations” jobs would
        // finish without replacing anything. Craft asks for this in each one, so they fail here instead and can be retried.
        if (!Events::$plugin) {
            throw new InvalidPluginException('events', 'Event relations can’t be replaced while Events is disabled.');
        }

        return 'event';
    }

    public static function hasDrafts(): bool
    {
        return true;
    }

    public static function trackChanges(): bool
    {
        return true;
    }

    public static function hasTitles(): bool
    {
        return true;
    }

    public static function hasUris(): bool
    {
        return true;
    }

    public static function isLocalized(): bool
    {
        return true;
    }

    public static function hasStatuses(): bool
    {
        return true;
    }

    public static function statuses(): array
    {
        return [
            self::STATUS_LIVE => Craft::t('events', 'Live'),
            self::STATUS_PENDING => Craft::t('events', 'Pending'),
            self::STATUS_EXPIRED => Craft::t('events', 'Expired'),
            self::STATUS_DISABLED => Craft::t('events', 'Disabled'),
        ];
    }

    public static function find(): ElementQueryInterface
    {
        return new EventQuery(static::class);
    }

    public static function createCondition(): ElementConditionInterface
    {
        return Craft::createObject(EventCondition::class, [static::class]);
    }

    public static function eagerLoadingMap(array $sourceElements, string $handle): array|null|false
    {
        if ($handle == 'sessions') {
            $sourceElementIds = ArrayHelper::getColumn($sourceElements, 'id');

            $map = (new Query())
                ->select('ownerId as source, elementId as target')
                ->from(Table::ELEMENTS_OWNERS)
                ->where(['ownerId' => $sourceElementIds])
                ->orderBy('sortOrder asc')
                ->all();

            return [
                'elementType' => Session::class,
                'map' => $map,
            ];
        }

        if ($handle == 'ticketTypes') {
            $sourceElementIds = ArrayHelper::getColumn($sourceElements, 'id');

            $map = (new Query())
                ->select('ownerId as source, elementId as target')
                ->from(Table::ELEMENTS_OWNERS)
                ->where(['ownerId' => $sourceElementIds])
                ->orderBy('sortOrder asc')
                ->all();

            return [
                'elementType' => TicketType::class,
                'map' => $map,
            ];
        }

        if ($handle == 'tickets') {
            $sourceElementIds = ArrayHelper::getColumn($sourceElements, 'id');

            // Order as ticket queries do, by session then ticket type, since the map order is the eager-loaded order
            $map = (new Query())
                ->select(['events_tickets.eventId as source', 'events_tickets.id as target'])
                ->from('{{%events_tickets}} events_tickets')
                ->leftJoin('{{%elements_owners}} sessionOwners', '[[sessionOwners.elementId]] = [[events_tickets.sessionId]] AND [[sessionOwners.ownerId]] = [[events_tickets.eventId]]')
                ->leftJoin('{{%elements_owners}} typeOwners', '[[typeOwners.elementId]] = [[events_tickets.typeId]] AND [[typeOwners.ownerId]] = [[events_tickets.eventId]]')
                ->where(['events_tickets.eventId' => $sourceElementIds])
                ->orderBy([
                    'sessionOwners.sortOrder' => SORT_ASC,
                    'typeOwners.sortOrder' => SORT_ASC,
                    'events_tickets.id' => SORT_ASC,
                ])
                ->all();

            return [
                'elementType' => Ticket::class,
                'map' => $map,
                'criteria' => [
                    'status' => null,
                    // Craft eager-loads each site's events separately
                    'eventSiteId' => reset($sourceElements)->siteId,
                ],
            ];
        }

        return parent::eagerLoadingMap($sourceElements, $handle);
    }

    public static function gqlTypeNameByContext(mixed $context): string
    {
        return $context->handle . '_Event';
    }

    public static function gqlScopesByContext(mixed $context): array
    {
        return ['eventsEventTypes.' . $context->uid];
    }

    public static function prepElementQueryForTableAttribute(ElementQueryInterface $elementQuery, string $attribute): void
    {
        // `andWith()` appends one plan per call; a single array argument becomes one invalid nested plan.
        if ($attribute === 'sessions') {
            // The event keeps what's loaded here as its full list, and Capacity and Remaining count disabled sessions too
            $elementQuery->andWith(['sessions', ['status' => null]]);
        } elseif (in_array($attribute, ['ticketTypes', 'eventCapacitySummary', 'purchasedSeats', 'remainingSeats'], true)) {
            // Include disabled ticket types, as the tickets (and these columns outside the index) do, so Capacity and
            // Remaining count the same ticket types.
            $elementQuery->andWith(['ticketTypes', ['status' => null]]);
        } else {
            parent::prepElementQueryForTableAttribute($elementQuery, $attribute);
        }
    }

    public static function modifyCustomSource(array $config): array
    {
        try {
            $condition = Craft::$app->getConditions()->createCondition($config['condition']);
        } catch (InvalidConfigException) {
            return $config;
        }

        $rules = $condition->getConditionRules();

        $eventTypeRule = ArrayHelper::firstWhere($rules, fn($rule) => $rule instanceof EventTypeConditionRule);
        $eventTypeOptions = $eventTypeRule?->getValues();

        if ($eventTypeOptions && count($eventTypeOptions) === 1) {
            $eventType = Events::$plugin->getEventTypes()->getEventTypeByUid(reset($eventTypeOptions));

            if ($eventType) {
                $config['data']['handle'] = $eventType->handle;
            }
        }

        return $config;
    }

    protected static function defineSources(?string $context = null): array
    {
        $eventTypes = Events::$plugin->getEventTypes()->getViewableEventTypes();

        $eventTypeIds = [];

        foreach ($eventTypes as $eventType) {
            $eventTypeIds[] = $eventType->id;
        }

        $sources = [
            [
                'key' => '*',
                'label' => Craft::t('events', 'All events'),
                'criteria' => [
                    'typeId' => $eventTypeIds,
                ],
                'defaultSort' => ['postDate', 'desc'],
            ],
        ];

        $sources[] = ['heading' => Craft::t('events', 'Event Types')];

        foreach ($eventTypes as $eventType) {
            $key = 'eventType:' . $eventType->uid;

            $sources[] = [
                'key' => $key,
                'label' => Craft::t('site', $eventType->name),
                'data' => [
                    'handle' => $eventType->handle,
                ],
                'criteria' => [
                    'typeId' => $eventType->id,
                ],
                // Get site ids enabled for this event type
                'sites' => $eventType->getSiteIds(),
            ];
        }

        return $sources;
    }

    protected static function defineFieldLayouts(?string $source): array
    {
        if ($source === null || $source === '*') {
            $eventTypes = Events::$plugin->getEventTypes()->getAllEventTypes();
        } else {
            $eventTypes = [];

            if (preg_match('/^eventType:(.+)$/', $source, $matches)) {
                $eventType = Events::$plugin->getEventTypes()->getEventTypeByUid($matches[1]);

                if ($eventType) {
                    $eventTypes[] = $eventType;
                }
            }
        }

        return array_map(fn(EventType $eventType) => $eventType->getFieldLayout(), $eventTypes);
    }

    protected static function defineActions(string $source): array
    {
        return [
            Restore::class,
        ];
    }

    protected static function includeSetStatusAction(): bool
    {
        return true;
    }

    protected static function defineSortOptions(): array
    {
        return [
            'title' => Craft::t('events', 'Title'),
            [
                'label' => Craft::t('events', 'Post Date'),
                'orderBy' => 'postDate',
                'defaultDir' => 'desc',
            ],
            [
                'label' => Craft::t('events', 'Expiry Date'),
                'orderBy' => 'expiryDate',
                'defaultDir' => 'desc',
            ],
            [
                'label' => Craft::t('events', 'Start Date'),
                'orderBy' => 'startDate',
                'defaultDir' => 'desc',
            ],
            [
                'label' => Craft::t('events', 'End Date'),
                'orderBy' => 'endDate',
                'defaultDir' => 'desc',
            ],
            [
                'label' => Craft::t('app', 'Date Created'),
                'orderBy' => 'elements.dateCreated',
                'attribute' => 'dateCreated',
                'defaultDir' => 'desc',
            ],
            [
                'label' => Craft::t('app', 'Date Updated'),
                'orderBy' => 'elements.dateUpdated',
                'attribute' => 'dateUpdated',
                'defaultDir' => 'desc',
            ],
            [
                'label' => Craft::t('app', 'ID'),
                'orderBy' => 'elements.id',
                'attribute' => 'id',
            ],
        ];
    }

    protected static function defineTableAttributes(): array
    {
        return [
            'title' => ['label' => Craft::t('events', 'Event')],
            'status' => ['label' => Craft::t('events', 'Status')],
            'id' => ['label' => Craft::t('events', 'ID')],
            'type' => ['label' => Craft::t('events', 'Type')],
            'slug' => ['label' => Craft::t('events', 'Slug')],
            'uri' => ['label' => Craft::t('events', 'URI')],
            'postDate' => ['label' => Craft::t('events', 'Post Date')],
            'expiryDate' => ['label' => Craft::t('events', 'Expiry Date')],
            'startDate' => ['label' => Craft::t('events', 'Start Date')],
            'endDate' => ['label' => Craft::t('events', 'End Date')],
            'link' => ['label' => Craft::t('events', 'Link'), 'icon' => 'world'],
            'dateCreated' => ['label' => Craft::t('events', 'Date Created')],
            'dateUpdated' => ['label' => Craft::t('events', 'Date Updated')],
            'sessions' => ['label' => Craft::t('events', 'Sessions')],
            'ticketTypes' => ['label' => Craft::t('events', 'Ticket Types')],
            'eventCapacitySummary' => ['label' => Craft::t('events', 'Capacity')],
            'purchasedSeats' => ['label' => Craft::t('events', 'Purchased')],
            'remainingSeats' => ['label' => Craft::t('events', 'Remaining')],
        ];
    }

    protected static function defineDefaultTableAttributes(string $source): array
    {
        $attributes = [];

        if ($source == '*') {
            $attributes[] = 'type';
        }

        $attributes[] = 'status';
        $attributes[] = 'postDate';
        $attributes[] = 'expiryDate';
        $attributes[] = 'eventCapacitySummary';
        $attributes[] = 'purchasedSeats';
        $attributes[] = 'remainingSeats';
        $attributes[] = 'link';

        return $attributes;
    }



    // Traits
    // =========================================================================

    use IntegerInputTrait;
    use PurchasedTicketTrait;



    // Properties
    // =========================================================================

    public ?int $capacity = null;
    public ?DateTime $postDate = null;
    public ?DateTime $expiryDate = null;
    public ?int $typeId = null;
    public ?string $ticketsCache = null;

    public bool $updateTickets = false;
    public ?DateTime $startDate = null;
    public ?DateTime $endDate = null;

    private ?EventType $_eventType = null;
    private ?SessionCollection $_sessions = null;
    private bool $_sessionsMarkedDirty = false;
    private bool $_ticketTypesMarkedDirty = false;
    private ?NestedElementManager $_sessionManager = null;
    private ?TicketTypeCollection $_ticketTypes = null;
    private ?NestedElementManager $_ticketTypeManager = null;
    private ?TicketCollection $_tickets = null;
    private ?array $_ticketTypeRemainingSeats = null;
    private ?NestedElementManager $_ticketManager = null;
    private bool $_titleChanged = false;
    private array $_sessionCacheTags = [];


    // Public Methods
    // =========================================================================

    public function __construct(array $config = [])
    {
        unset($config['allDay']);

        parent::__construct($config);
    }

    public function __toString(): string
    {
        return (string)$this->title;
    }

    public function setAttributes($values, $safeOnly = true): void
    {
        // This is needed for Craft.NestedElementManager::markAsDirty()
        foreach (['sessions', 'allSessions'] as $attribute) {
            if (($values[$attribute] ?? null) === '*') {
                // Keep the native field name and the nested manager's complete collection in sync.
                $this->setDirtyAttributes(['sessions', 'allSessions']);
                $this->_sessionsMarkedDirty = true;
                unset($values[$attribute]);
            }
        }

        if (isset($values['tickets']) && $values['tickets'] === '*') {
            $this->setDirtyAttributes(['tickets']);
            unset($values['tickets']);
        }

        // The Ticket Types panel posts the nested manager's name, which Craft checks before replacing a draft's order. Only
        // record that name for it, as Craft copies `ticketTypes`, which leaves out disabled ones, onto listed events.
        foreach (['ticketTypes' => ['ticketTypes', 'allTicketTypes'], 'allTicketTypes' => ['allTicketTypes']] as $attribute => $changed) {
            if (($values[$attribute] ?? null) === '*') {
                $this->setDirtyAttributes($changed);
                $this->_ticketTypesMarkedDirty = true;
                unset($values[$attribute]);
            }
        }

        $values = $this->captureIntegerInputs($values, ['capacity']);

        parent::setAttributes($values, $safeOnly);
    }

    public function getOutdatedAttributes(): array
    {
        // Craft copies these from the live event when it merges recent changes into a draft. The nested managers merge sessions
        // and ticket types themselves, keeping the draft's own, and tickets only belong to the live event.
        return array_values(array_diff(parent::getOutdatedAttributes(), ['sessions', 'allSessions', 'tickets', 'ticketTypes', 'allTicketTypes']));
    }

    public function canView(User $user): bool
    {
        if (parent::canView($user)) {
            return true;
        }

        try {
            $eventType = $this->getType();
        } catch (Exception) {
            return false;
        }

        return $user->can("events-viewEvents:{$eventType->uid}");
    }

    public function canSave(User $user): bool
    {
        if (parent::canSave($user)) {
            return true;
        }

        try {
            $eventType = $this->getType();
        } catch (Exception) {
            return false;
        }

        if (!$this->id || $this->getIsUnpublishedDraft()) {
            return $user->can("events-createEvents:{$eventType->uid}");
        }

        return $user->can("events-editEvents:{$eventType->uid}");
    }

    public function canDuplicate(User $user): bool
    {
        if (parent::canDuplicate($user)) {
            return true;
        }

        try {
            $eventType = $this->getType();
        } catch (Exception) {
            return false;
        }

        return $user->can("events-createEvents:{$eventType->uid}") &&
            $user->can("events-editEvents:{$eventType->uid}");
    }

    public function canDuplicateAsDraft(User $user): bool
    {
        if (parent::canDuplicate($user)) {
            return true;
        }

        try {
            $eventType = $this->getType();
        } catch (Exception) {
            return false;
        }

        return $user->can("events-createEvents:{$eventType->uid}");
    }

    public function canDelete(User $user): bool
    {
        if (parent::canDelete($user)) {
            return true;
        }

        try {
            $eventType = $this->getType();
        } catch (Exception) {
            return false;
        }

        return $user->can("events-deleteEvents:{$eventType->uid}");
    }

    public function canDeleteForSite(User $user): bool
    {
        // An event exists on every site of its event type, so Craft's resave after deleting it for one site would
        // recreate it there straight away from another site's content. Events can only be deleted from all sites.
        return false;
    }

    public function createAnother(): ?ElementInterface
    {
        return null;
    }

    public function canCreateDrafts(User $user): bool
    {
        return $this->canSave($user);
    }

    public function canViewSessions(): bool
    {
        $user = Craft::$app->getUser()->getIdentity();

        try {
            $eventType = $this->getType();
        } catch (Exception) {
            return false;
        }

        return $user->can("events-viewSessions:{$eventType->uid}");
    }

    public function canCreateSessions(): bool
    {
        $user = Craft::$app->getUser()->getIdentity();

        try {
            $eventType = $this->getType();
        } catch (Exception) {
            return false;
        }

        return $user->can("events-createSessions:{$eventType->uid}") && NestedElementPermissions::canChangeEvent($this, $user);
    }

    public function canViewTicketTypes(): bool
    {
        $user = Craft::$app->getUser()->getIdentity();

        try {
            $eventType = $this->getType();
        } catch (Exception) {
            return false;
        }

        return $user->can("events-viewTicketTypes:{$eventType->uid}");
    }

    public function canCreateTicketTypes(): bool
    {
        $user = Craft::$app->getUser()->getIdentity();

        try {
            $eventType = $this->getType();
        } catch (Exception) {
            return false;
        }

        return $user->can("events-createTicketTypes:{$eventType->uid}") && NestedElementPermissions::canChangeEvent($this, $user);
    }

    public function setScenario($value): void
    {
        // Craft’s resave and propagate jobs set this just before they save each of these. While Events is disabled they’d otherwise
        // finish without doing their work, so this makes them fail instead, and they can be retried.
        if (!Events::$plugin) {
            throw new InvalidPluginException('events', 'Events can’t be saved while Events is disabled.');
        }

        foreach ($this->getSessions() as $session) {
            $session->setScenario($value);
        }

        foreach ($this->getTicketTypes() as $ticketType) {
            $ticketType->setScenario($value);
        }

        parent::setScenario($value);
    }

    public function hasRevisions(): bool
    {
        return $this->getType()->enableVersioning;
    }

    public function getPostEditUrl(): ?string
    {
        return UrlHelper::cpUrl('events/events');
    }

    public function getFieldLayout(): ?FieldLayout
    {
        $fieldLayout = parent::getFieldLayout();

        if ($fieldLayout) {
            // Event field layouts are stored on the event type so retrieving the field layout by ID does not set the provider
            $eventType = collect(Events::$plugin->getEventTypes()->getAllEventTypes())->firstWhere('fieldLayoutId', $fieldLayout->id);

            if ($eventType) {
                $fieldLayout->provider = $eventType;
            }

            return $fieldLayout;
        }

        try {
            $fieldLayout = $this->getType()->getFieldLayout();
        } catch (InvalidConfigException) {
            // The event type was probably deleted, or it's the empty event Craft uses as a placeholder on cards
            return null;
        }

        if ($fieldLayout->id) {
            $this->fieldLayoutId = $fieldLayout->id;

            return $fieldLayout;
        }

        return null;
    }

    public function getUriFormat(): ?string
    {
        $eventTypeSiteSettings = $this->getType()->getSiteSettings();

        if (!isset($eventTypeSiteSettings[$this->siteId])) {
            throw new InvalidConfigException('The "' . $this->getType()->name . '" event type is not enabled for the "' . $this->getSite()->name . '" site.');
        }

        return $eventTypeSiteSettings[$this->siteId]->uriFormat;
    }

    public function getType(): EventType
    {
        if ($this->_eventType !== null) {
            return $this->_eventType;
        }

        if ($this->typeId === null) {
            throw new InvalidConfigException('Event is missing its event type ID');
        }

        $eventType = Events::$plugin->getEventTypes()->getEventTypeById($this->typeId);

        if ($eventType === null) {
            throw new InvalidConfigException('Invalid event type ID: ' . $this->typeId);
        }

        return $this->_eventType = $eventType;
    }

    public function getRef(): ?string
    {
        // Lets reference tags use `typeHandle/slug`, or just the slug, which `EventQuery` finds events by
        $type = $this->typeId ? Events::$plugin->getEventTypes()->getEventTypeById($this->typeId) : null;

        return $type ? "$type->handle/$this->slug" : null;
    }

    public function getIcsUrl(): string
    {
        return UrlHelper::actionUrl('events/ics', ['eventId' => $this->id, 'eventSite' => $this->getSite()->handle]);
    }

    public function getIcsEvent(): ?CalendarEvent
    {
        return Events::$plugin->getIcs()->getIcsEvent($this);
    }

    public function getTotalCapacity(): ?int
    {
        // Check if we have overridden the capacity at the event level
        if ($this->capacity !== null && $this->capacity !== '') {
            return (int)$this->capacity;
        }

        // Thank you Laravel Collections!
        return $this->getTicketTypes()->sum('capacity');
    }

    /**
     * Total seats represented by purchased tickets for this event (respects each ticket type’s seats-per-ticket).
     */
    public function getPurchasedSeatsCount(): int
    {
        // Memoised and loaded for the whole query result, as availability checks ask for it per ticket.
        return Events::$plugin->getPurchasedTickets()->getMemoisedCount('eventId', $this);
    }

    public function getIsAvailable(): bool
    {
        return !$this->getAvailableTickets()->isEmpty();
    }

    public function getAvailableTickets(): TicketCollection
    {
        $tickets = $this->getTickets();

        foreach ($tickets as $key => $ticket) {
            if (!$ticket->getIsAvailable()) {
                unset($tickets[$key]);
            }
        }

        return $tickets;
    }

    public function getSupportedSites(): array
    {
        if (!isset($this->typeId)) {
            throw new InvalidConfigException('Require `typeId` must be set on the event.');
        }

        $eventType = $this->getType();
        $sites = [];

        foreach ($eventType->getSiteSettings() as $siteSettings) {
            $sites[] = [
                'siteId' => $siteSettings->siteId,
                'enabledByDefault' => $siteSettings->enabledByDefault,
            ];
        }

        return $sites;
    }

    public function getSessions(bool $includeDisabled = false): SessionCollection
    {
        if (!isset($this->_sessions)) {
            if (!$this->id) {
                return SessionCollection::make();
            }

            $this->_sessions = self::createSessionQuery($this)->status(null)->collect();

            $this->_sessions->map(function(Session $session) {
                if (!$this->id) {
                    return $session;
                }

                if ($session->primaryOwnerId === $this->id) {
                    $session->setPrimaryOwner($this);
                }

                if ($session->ownerId === $this->id) {
                    $session->setOwner($this);
                }

                return $session;
            });
        }

        $sessions = $this->_sessions->filter(fn(Session $session) => $includeDisabled || ($session->getStatus() === self::STATUS_ENABLED));
        $sessions->event = $this;

        return $sessions;
    }

    public function getAllSessions(): SessionCollection
    {
        // TODO: Remove this once we have a nested element manager provider interface in core.
        return $this->getSessions(true);
    }

    public function setSessions(SessionCollection|SessionQuery|array $sessions): void
    {
        $this->_sessionsMarkedDirty = false;

        if ($sessions instanceof SessionQuery) {
            $this->_sessions = null;

            return;
        }

        // Craft shows a user their unsaved changes on element indexes by setting this to the draft's `sessions`. Those leave
        // out disabled sessions, but this keeps the full list, so get that from the draft.
        if ($this->hasProvisionalChanges && $sessions instanceof SessionCollection && $sessions->event?->isProvisionalDraft && $sessions->event->getCanonicalId() === $this->id) {
            $sessions = $sessions->event->getSessions(true);
        }

        $this->_sessions = $sessions instanceof SessionCollection ? $sessions : SessionCollection::make($sessions);
    }

    public function getSessionManager(): NestedElementManager
    {
        if (!isset($this->_sessionManager)) {
            $this->_sessionManager = new NestedElementManager(Session::class, fn(Event $event) => self::createSessionQuery($event), [
                'attribute' => 'allSessions', // TODO: can change this back to 'sessions' once we have a nested element manager provider in core.
                'propagationMethod' => PropagationMethod::All,
                'valueGetter' => fn(Event $event) => $event->_getSessionsToSave(),
                'valueSetter' => fn($sessions) => $this->setSessions($sessions), // TODO: can change this back to 'sessions' once we have a nested element manager provider in core.
            ]);
        }

        return $this->_sessionManager;
    }

    public function getTicketTypes(bool $includeDisabled = false): TicketTypeCollection
    {
        if (!isset($this->_ticketTypes)) {
            if (!$this->id) {
                return TicketTypeCollection::make();
            }

            $this->_ticketTypes = self::createTicketTypeQuery($this)->status(null)->collect();

            $this->_ticketTypes->map(function(TicketType $ticketType) {
                if (!$this->id) {
                    return $ticketType;
                }

                if ($ticketType->primaryOwnerId === $this->id) {
                    $ticketType->setPrimaryOwner($this);
                }

                if ($ticketType->ownerId === $this->id) {
                    $ticketType->setOwner($this);
                }

                return $ticketType;
            });
        }

        return $this->_ticketTypes->filter(fn(TicketType $ticketType) => $includeDisabled || ($ticketType->getStatus() === self::STATUS_ENABLED));
    }

    public function getAllTicketTypes(): TicketTypeCollection
    {
        // TODO: Remove this once we have a nested element manager provider interface in core.
        return $this->getTicketTypes(true);
    }

    public function setTicketTypes(TicketTypeCollection|TicketTypeQuery|array $ticketTypes): void
    {
        $this->_ticketTypesMarkedDirty = false;

        if ($ticketTypes instanceof TicketTypeQuery) {
            $this->_ticketTypes = null;

            return;
        }

        $this->_ticketTypes = $ticketTypes instanceof TicketTypeCollection ? $ticketTypes : TicketTypeCollection::make($ticketTypes);
    }

    public function getTicketTypeManager(): NestedElementManager
    {
        if (!isset($this->_ticketTypeManager)) {
            $this->_ticketTypeManager = new NestedElementManager(TicketType::class, fn(Event $event) => self::createTicketTypeQuery($event), [
                'attribute' => 'allTicketTypes', // TODO: can change this back to 'ticketTypes' once we have a nested element manager provider in core.
                'propagationMethod' => PropagationMethod::All,
                'valueGetter' => fn(Event $event) => $event->_getTicketTypesToSave(),
                'valueSetter' => fn($ticketTypes) => $this->setTicketTypes($ticketTypes), // TODO: can change this back to 'ticketTypes' once we have a nested element manager provider in core.
            ]);
        }

        return $this->_ticketTypeManager;
    }

    public function getTickets(bool $includeDisabled = false): TicketCollection
    {
        if (!isset($this->_tickets)) {
            if (!$this->id) {
                return TicketCollection::make();
            }

            if ($this->getIsDraft()) {
                $this->_tickets = $this->_getDraftTickets();
            } else {
                $this->_tickets = self::createTicketQuery($this)->status(null)->collect();
            }
        }

        return $this->_tickets->filter(fn(Ticket $ticket) => $includeDisabled || ($ticket->getStatus() === self::STATUS_ENABLED));
    }

    public function setTickets(TicketCollection|TicketQuery|array $tickets): void
    {
        if ($tickets instanceof TicketQuery) {
            $this->_tickets = null;

            return;
        }

        $this->_tickets = $tickets instanceof TicketCollection ? $tickets : TicketCollection::make($tickets);
    }

    public function getTicketManager(): NestedElementManager
    {
        if (!isset($this->_ticketManager)) {
            $this->_ticketManager = new NestedElementManager(Ticket::class, fn(Event $event) => self::createTicketQuery($event), [
                'attribute' => 'tickets',
                'propagationMethod' => PropagationMethod::All,
                'valueGetter' => fn(Event $event) => $event->getTickets(true),
                'ownerIdParam' => 'eventId',
                'primaryOwnerIdParam' => 'eventId',
            ]);
        }

        return $this->_ticketManager;
    }

    public function getChipLabelHtml(): string
    {
        $html = parent::getChipLabelHtml();

        if ($html !== '') {
            return $html;
        }

        $formatter = Craft::$app->getFormatter();
        $eventTypeName = Html::encode(Craft::t('site', $this->getType()->name));

        $dates = implode('&mdash;', [
            $formatter->asDatetime($this->startDate, Locale::LENGTH_SHORT),
            $formatter->asDatetime($this->endDate, Locale::LENGTH_SHORT),
        ]);

        return implode('', [
            Html::tag('em', $eventTypeName, [
                'class' => 'light',
            ]),
            Html::tag('em', $dates, [
                'class' => 'light',
            ]),
        ]);
    }

    public function getCardBodyHtml(): ?string
    {
        $html = parent::getCardBodyHtml();

        if ($html === '') {
            $formatter = Craft::$app->getFormatter();
            $eventTypeName = Html::encode(Craft::t('site', $this->getType()->name));

            $dates = implode('&mdash;', [
                $formatter->asDatetime($this->startDate, Locale::LENGTH_SHORT),
                $formatter->asDatetime($this->endDate, Locale::LENGTH_SHORT),
            ]);

            return implode('', [
                Html::tag('div', Html::tag('em', $eventTypeName)),
                Html::tag('div', Html::tag('em', $dates)),
            ]);
        }

        return $html;
    }

    public function getStatus(): ?string
    {
        $status = parent::getStatus();

        if ($status == self::STATUS_ENABLED && $this->postDate) {
            $currentTime = DateTimeHelper::currentTimeStamp();
            $postDate = $this->postDate->getTimestamp();
            $expiryDate = $this->expiryDate?->getTimestamp();

            if ($postDate <= $currentTime && ($expiryDate === null || $expiryDate > $currentTime)) {
                return self::STATUS_LIVE;
            }

            if ($postDate > $currentTime) {
                return self::STATUS_PENDING;
            }

            return self::STATUS_EXPIRED;
        }

        return $status;
    }

    public function setEagerLoadedElements(string $handle, array $elements, EagerLoadPlan $plan): void
    {
        if ($handle == 'tickets') {
            // Tickets belong to the live event, so a draft never has any to eager-load. In a preview it's the same object as
            // the page's event, so leave `getTickets()` to load the ones it shares.
            if (!$this->getIsDraft()) {
                $this->setTickets($elements);
            }
        } elseif ($handle == 'ticketTypes') {
            $this->setTicketTypes($this->_setAsOwner($elements));
        } elseif ($handle == 'sessions') {
            $this->setSessions($this->_setAsOwner($elements));
        } else {
            parent::setEagerLoadedElements($handle, $elements, $plan);
        }
    }

    public function hasPendingTicketChanges(): bool
    {
        $ids = $this->_getTicketCacheIds();

        // Earlier releases stored the key with its IDs in the event's own order. Keep accepting that key, or every event
        // would report pending ticket updates after updating the plugin.
        if (!in_array($this->ticketsCache, [$this->_createTicketCacheKey($ids), $this->_createTicketCacheKey($ids, false)], true)) {
            return true;
        }

        // The IDs only cover one site, and a session or ticket type can be enabled or disabled on another
        return (bool)$this->_getTicketStatusChanges();
    }

    public function getTicketCacheKey(): string
    {
        return $this->_createTicketCacheKey($this->_getTicketCacheIds());
    }

    public function getSidebarHtml(bool $static): string
    {
        $view = Craft::$app->getView();
        $containerId = 'events-event-pane';
        $id = $view->namespaceInputId($containerId);

        $view->registerAssetBundle(EventEditAsset::class);

        $js = <<<JS
            (() => { new Craft.Events.EventEdit('$id'); })();
        JS;

        $view->registerJs($js, $view::POS_END);

        $html = Html::tag('div', null, ['id' => $containerId]);

        $html .= parent::getSidebarHtml($static);

        // Tickets only exist for the live event, so a draft of a published event shows the live event's ticket status,
        // read-only. Ticket updates are applied from the live event. A page that's read-only as a whole (`$static`) has
        // no form for the buttons to submit, so it leaves them out, but still follows an update that's running.
        $event = $this;
        $readOnly = false;

        if ($this->getIsDraft() && !$this->getIsUnpublishedDraft()) {
            $event = $this->getCanonical();
            $readOnly = true;
        }

        $siteId = $event->_getTicketSiteId();
        $sessions = Session::find()->eventId($event->id)->siteId($siteId)->exists();
        $ticketTypes = TicketType::find()->eventId($event->id)->siteId($siteId)->exists();
        $tickets = Ticket::find()->eventId($event->id)->exists();

        // An unpublished draft counts as canonical, but has no tickets to update, and the button would publish it
        if ((($sessions && $ticketTypes) || $tickets) && $event->getIsCanonical() && !$event->getIsDraft()) {
            $ticketUpdatesService = Events::$plugin->getEventTicketUpdates();
            $status = $ticketUpdatesService->getEventStatusPayload($event);
            $statusUrl = $ticketUpdatesService->getStatusUrl((int)$event->id);

            $html .= Html::beginTag('fieldset', ['class' => 'field']) .
                Html::tag('legend', Craft::t('events', 'Ticket Status'), ['class' => 'h6']) .
                Html::tag('div', $event->_getTicketStatusWidgetHtml($status, $statusUrl, $readOnly, !$readOnly && !$static)) .
                Html::endTag('fieldset');
        }

        return $html;
    }

    public function updateTickets(?callable $onProgress = null): void
    {
        try {
            $this->_syncTickets($onProgress);
        } finally {
            // Saving a ticket clears cached ticket queries for its event. Cached event lists that eager-load tickets are
            // only tagged with the tickets they already have, so they'd miss the new ones. An update that fails partway
            // can have added some too.
            Craft::$app->getElements()->invalidateCachesForElement($this);
        }
    }

    private function _syncTickets(?callable $onProgress): void
    {
        // Read these before the sessions and ticket types, so anything that changes from here on is still reported as
        // pending once this update finishes. Larger events can take a while, and can be edited in the meantime.
        $parentIds = $this->_getTicketParentIds();
        $siteId = $this->_getTicketSiteId();

        // Query both sessions and ticket types, including their disabled items to sync tickets against.
        // Ticket updates need fresh state because this runs immediately after nested elements are saved.
        $sessions = Session::find()->eventId($this->id)->siteId($siteId)->status(null)->cache(false)->collect();
        $ticketTypes = TicketType::find()->eventId($this->id)->siteId($siteId)->status(null)->cache(false)->collect();

        $elementsService = Craft::$app->getElements();

        // Fetch all tickets for this event here for performance. Remember to query disabled tickets too.
        $currentTickets = Ticket::find()->eventId($this->id)->status(null)->cache(false)->collect();
        $ticketsByPair = [];

        foreach ($currentTickets as $ticket) {
            $ticketsByPair["$ticket->sessionId:$ticket->typeId"] ??= $ticket;
        }

        // Keep track of any processed tickets to assist with deletion
        $validTicketIds = Collection::make();
        $createdTicketIds = [];
        $totalCombinations = max(1, $sessions->count() * $ticketTypes->count());
        $processedCombinations = 0;
        $newTickets = [];

        if ($onProgress) {
            $onProgress(0.1, Craft::t('events', 'Syncing tickets…'));
        }

        foreach ($sessions as $session) {
            foreach ($ticketTypes as $ticketType) {
                // Find an existing ticket, we don't need to update, as tickets just maintain a reference to things
                $ticket = $ticketsByPair["$session->id:$ticketType->id"] ?? null;

                if ($ticket) {
                    $validTicketIds[] = $ticket->id;
                } else {
                    $ticket = Ticket::find()
                        ->eventId($this->id)
                        ->sessionId($session->id)
                        ->typeId($ticketType->id)
                        ->status(null)
                        ->cache(false)
                        ->one();

                    if ($ticket) {
                        $currentTickets->push($ticket);
                        $validTicketIds[] = $ticket->id;
                    } else {
                        // Pass the parents themselves, as the ticket can't look them up when the event isn't on
                        // the current site.
                        $ticket = new Ticket([
                            'event' => $this,
                            'session' => $session,
                            'type' => $ticketType,
                            'enabled' => $session->enabled && $ticketType->enabled,
                        ]);
                        $newTickets[] = $ticket;

                        if ($elementsService->saveElement($ticket)) {
                            $currentTickets->push($ticket);
                            $validTicketIds[] = $ticket->id;
                            $createdTicketIds[] = $ticket->id;
                        }
                    }
                }

                $processedCombinations++;

                if ($onProgress) {
                    $progress = min(0.9, 0.1 + (0.8 * $processedCombinations / $totalCombinations));
                    $onProgress(
                        $progress,
                        Craft::t('events', 'Syncing tickets ({current} of {total})…', [
                            'current' => $processedCombinations,
                            'total' => $totalCombinations,
                        ]),
                    );
                }
            }
        }

        $this->_syncNewTickets($createdTicketIds);

        // Delete tickets that are no longer valid
        if ($onProgress) {
            $onProgress(0.92, Craft::t('events', 'Removing orphaned tickets…'));
        }

        $validTicketIds = $validTicketIds->flip();
        $invalidTickets = $currentTickets->filter(function(Ticket $ticket) use ($validTicketIds) {
            return !$validTicketIds->has($ticket->id);
        });

        foreach ($invalidTickets as $ticket) {
            $elementsService->deleteElement($ticket);
        }

        // Sync all tickets with their related session/ticket types disabled state. Both have to be enabled for a ticket to be enabled
        $currentTickets = $currentTickets->keyBy('id');

        foreach ($this->_getTicketStatusChanges() as $ticketId => $enabled) {
            Db::update(Table::ELEMENTS, ['enabled' => $enabled], ['id' => $ticketId]);

            if ($ticket = $currentTickets->get($ticketId)) {
                $elementsService->invalidateCachesForElement($ticket);
            }
        }

        // Fail the update when a ticket couldn't be created, so the event still has pending ticket updates and says why
        if ($invalidNewTickets = array_filter($newTickets, fn(Ticket $ticket) => !$ticket->id && $ticket->hasErrors())) {
            $firstTicket = reset($invalidNewTickets);
            $errors = array_merge(...array_map(fn(Ticket $ticket) => array_values($ticket->getFirstErrors()), array_values($invalidNewTickets)));

            throw new Exception(Craft::t('events', '{count, plural, =1{1 ticket couldn’t be created, for “{type}” in “{session}”} other{# tickets couldn’t be created, starting with “{type}” in “{session}”}}. {errors}', [
                'count' => count($invalidNewTickets),
                'type' => mb_strimwidth((string)$firstTicket->getType()?->title, 0, 50, '…'),
                'session' => mb_strimwidth((string)$firstTicket->getSession()?->title, 0, 50, '…'),
                'errors' => implode(' ', array_unique($errors)),
            ]));
        }

        $this->ticketsCache = $this->_createTicketCacheKey($this->_getTicketCacheIds($parentIds));
        Db::update('{{%events_events}}', ['ticketsCache' => $this->ticketsCache], ['id' => $this->id]);

        if ($onProgress) {
            $onProgress(1, Craft::t('events', 'Ticket updates complete.'));
        }
    }

    public function getGqlTypeName(): string
    {
        return static::gqlTypeNameByContext($this->getType());
    }

    public function beforeSave(bool $isNew): bool
    {
        // Make sure the event has at least one revision if the event type has versioning enabled
        if ($this->_shouldSaveRevision()) {
            $hasRevisions = self::find()
                ->revisionOf($this)
                ->site('*')
                ->status(null)
                ->exists();

            if (!$hasRevisions) {
                $currentEvent = self::find()
                    ->id($this->id)
                    ->site('*')
                    ->status(null)
                    ->one();

                // May be null if the event is currently stored as an unpublished draft
                if ($currentEvent) {
                    $revisionNotes = 'Revision from ' . Craft::$app->getFormatter()->asDatetime($currentEvent->dateUpdated);
                    Craft::$app->getRevisions()->createRevision($currentEvent, notes: $revisionNotes);
                }
            }
        }

        // Tickets and purchased tickets are indexed by the event's title, so note a rename for `afterPropagate()`. Read
        // the stored title, as applying a draft doesn't mark the title as changed.
        if (!$isNew && !$this->propagating && !$this->getIsDraft() && !$this->getIsRevision()) {
            $storedTitle = (new Query())
                ->select(['title'])
                ->from(Table::ELEMENTS_SITES)
                ->where(['elementId' => $this->id, 'siteId' => $this->siteId])
                ->scalar();

            $this->_titleChanged = $storedTitle !== $this->title;
        }

        // Make sure the field layout is set correctly
        $this->fieldLayoutId = $this->getType()->fieldLayoutId;

        // Treat posted empty string as auto (null); disabled inputs would omit the key entirely
        if ($this->capacity === '' || $this->capacity === false) {
            $this->capacity = null;
        }

        if ($this->enabled && !$this->postDate) {
            // Default the post date to the current date/time
            $this->postDate = new DateTime();
            // ...without the seconds
            $this->postDate->setTimestamp($this->postDate->getTimestamp() - ($this->postDate->getTimestamp() % 60));
        }

        return parent::beforeSave($isNew);
    }

    public function afterSave(bool $isNew): void
    {
        if (!$this->propagating) {
            if (!$isNew) {
                $record = EventRecord::findOne($this->id);

                if (!$record) {
                    throw new Exception('Invalid event id: ' . $this->id);
                }
            } else {
                $record = new EventRecord();
                $record->id = $this->id;
            }

            $record->capacity = $this->capacity;
            $record->postDate = $this->postDate;
            $record->expiryDate = $this->expiryDate;
            $record->typeId = $this->typeId;

            // Tell Craft which columns changed, as it only tracks its own attributes. Without this, it can't merge a live
            // event's changes into its drafts, and applying a draft puts the older values back.
            $this->setDirtyAttributes(array_keys($record->getDirtyAttributes(['capacity', 'postDate', 'expiryDate', 'typeId'])));

            // Ticket updates store the cache key directly, outside Craft's change tracking, so an event loaded before
            // an update (such as a draft being applied) must not write its older key back.
            if ($record->getIsNewRecord()) {
                $record->ticketsCache = $this->ticketsCache;
            } else {
                $this->ticketsCache = $record->ticketsCache;
            }

            // We want to always have the same date as the element table, based on the logic for updating these in the element service i.e resaving
            $record->dateUpdated = $this->dateUpdated;
            $record->dateCreated = $this->dateCreated;

            $record->save(false);

            $this->id = $record->id;
        }

        parent::afterSave($isNew);
    }

    public function afterPropagate(bool $isNew): void
    {
        // Draft autosaves leave existing sessions alone, so save them once when publishing a draft that changed them, even
        // if the page was reloaded since. Craft never reports an unpublished draft's attributes as modified.
        if ($this->_isPublishingDraft() && ($this->getIsUnpublishedDraft() || $this->isAttributeModified('allSessions'))) {
            $this->setDirtyAttributes(['sessions', 'allSessions']);
        }

        // Every session can be saved here, so check their tickets once, unless all of the event's tickets are checked below.
        // Propagating to another site has no transaction, so a failure before then would leave the sessions saved.
        $checksAllTickets = !$isNew && !$this->getIsDraft() && !$this->getIsRevision() && Craft::$app->getDb()->getTransaction();
        TicketDescriptions::syncTogether(fn() => $this->getSessionManager()->maintainNestedElements($this, $isNew), $checksAllTickets ? $this->id : null);
        $this->_sessionsMarkedDirty = false;

        $this->getTicketTypeManager()->maintainNestedElements($this, $isNew);
        $this->_ticketTypesMarkedDirty = false;

        parent::afterPropagate($isNew);

        // Save a new revision?
        if ($this->_shouldSaveRevision()) {
            Craft::$app->getRevisions()->createRevision($this, notes: $this->revisionNotes);
        }

        // Queue ticket updates based on the sessions and ticket types for this event
        if ($this->_shouldQueueTicketUpdates()) {
            Events::$plugin->getEventTicketUpdates()->queueUpdate($this);
        }

        // A Session Title Format can include event content too, and ticket titles include the session's title
        if (!$isNew && !$this->getIsDraft() && !$this->getIsRevision()) {
            $this->_updateSessionTitles();
        }

        // A Ticket Title Format can include event content, and Commerce stores ticket titles as their descriptions.
        // Tickets and purchased tickets are also indexed by the event's title.
        if (!$isNew && !$this->getIsDraft() && !$this->getIsRevision()) {
            TicketDescriptions::sync(['eventId' => $this->id, 'siteId' => $this->siteId], $this->_titleChanged ? [$this->id] : []);
            $this->_titleChanged = false;
        }
    }

    public function beforeDelete(): bool
    {
        if (!parent::beforeDelete()) {
            return false;
        }

        $this->getSessionManager()->deleteNestedElements($this, $this->hardDelete);
        $this->getTicketTypeManager()->deleteNestedElements($this, $this->hardDelete);

        // Craft flags the children it just trashed with `deletedWithOwner`. Mirror that, so children trashed on their
        // own beforehand aren't marked as deleted with the event.
        $deletedWithOwner = (new Query())
            ->select(['id'])
            ->from(Table::ELEMENTS)
            ->where(['deletedWithOwner' => true]);

        Db::update('{{%events_sessions}}', ['deletedWithEvent' => true], ['primaryOwnerId' => $this->id, 'id' => $deletedWithOwner]);
        Db::update('{{%events_ticket_types}}', ['deletedWithEvent' => true], ['primaryOwnerId' => $this->id, 'id' => $deletedWithOwner]);

        return true;
    }

    public function afterRestore(): void
    {
        // Bring back only the sessions and ticket types Craft trashed with the event (`deletedWithOwner`), leaving any
        // trashed on their own beforehand in the trash.
        $this->getSessionManager()->restoreNestedElements($this);
        $this->getTicketTypeManager()->restoreNestedElements($this);

        parent::afterRestore();
    }


    // Protected Methods
    // =========================================================================

    protected function defineRules(): array
    {
        $rules = parent::defineRules();

        $rules[] = [['capacity'], 'number', 'integerOnly' => true];
        $rules[] = [['capacity'], 'validateIntegerInput', 'skipOnEmpty' => false];
        $rules[] = [['updateTickets', 'capacity'], 'safe'];

        $rules[] = [['postDate', 'expiryDate'], DateTimeValidator::class];
        $rules[] = [['postDate', 'expiryDate'], DateTimeValidator::class];
        $rules[] = [
            ['postDate'],
            DateCompareValidator::class,
            'operator' => '<',
            'compareAttribute' => 'expiryDate',
            'when' => fn() => $this->postDate && $this->expiryDate,
            'on' => self::SCENARIO_LIVE,
        ];

        return $rules;
    }

    protected function route(): array|string|null
    {
        // Make sure that the entry is actually live
        if (!$this->previewing && $this->getStatus() != self::STATUS_LIVE) {
            return null;
        }

        // Make sure the event type is set to have URLs for this site
        $siteId = Craft::$app->getSites()->currentSite->id;
        $eventTypeSiteSettings = $this->getType()->getSiteSettings();

        if (!isset($eventTypeSiteSettings[$siteId]) || !$eventTypeSiteSettings[$siteId]->hasUrls) {
            return null;
        }

        return [
            'templates/render', [
                'template' => $eventTypeSiteSettings[$siteId]->template,
                'variables' => [
                    'event' => $this,
                    'product' => $this,
                ],
            ],
        ];
    }

    protected function crumbs(): array
    {
        $eventType = $this->getType();

        $eventTypes = Collection::make(Events::$plugin->getEventTypes()->getViewableEventTypes());

        /** @var Collection $eventTypeOptions */
        $eventTypeOptions = $eventTypes
            ->map(fn(EventType $t) => [
                'label' => Craft::t('site', $t->name),
                'url' => "events/events/$t->handle",
                'selected' => $t->id === $eventType->id,
            ]);

        return [
            [
                'label' => Craft::t('events', 'Events'),
                'url' => 'events/events',
            ],
            [
                'menu' => [
                    'label' => Craft::t('events', 'Select event type'),
                    'items' => $eventTypeOptions->all(),
                ],
            ],
        ];
    }

    protected function metaFieldsHtml(bool $static): string
    {
        $fields = [];
        $view = Craft::$app->getView();

        // Slug
        $fields[] = $this->slugFieldHtml($static);

        $capacity = $this->getIntegerForInput('capacity');
        $autoCapacity = $capacity === null || $capacity === '';

        $fields[] = Cp::textFieldHtml([
            'attribute' => 'event-capacity',
            'status' => $this->getAttributeStatus('capacity'),
            'label' => Craft::t('events', 'Capacity'),
            'instructions' => Craft::t('events', 'Optional shared capacity across the whole event. Leave as auto unless every session should draw from the same event-wide pool.'),
            'id' => 'event-capacity',
            'name' => 'capacity',
            'value' => $capacity,
            'placeholder' => $autoCapacity ? Craft::t('events', 'auto') : '',
            'class' => $autoCapacity ? 'disabled' : '',
            'disabled' => $static,
            'inputAttributes' => [
                'readonly' => !$static && $autoCapacity,
            ],
            'errors' => $this->getErrors('capacity'),
        ]);

        $isDeltaRegistrationActive = $view->getIsDeltaRegistrationActive();
        $view->setIsDeltaRegistrationActive(true);
        $view->registerDeltaName('capacity');
        $view->registerDeltaName('postDate');
        $view->registerDeltaName('expiryDate');
        $view->setIsDeltaRegistrationActive($isDeltaRegistrationActive);

        // Post Date
        $fields[] = Cp::dateTimeFieldHtml([
            'status' => $this->getAttributeStatus('postDate'),
            'label' => Craft::t('app', 'Post Date'),
            'id' => 'postDate',
            'name' => 'postDate',
            'value' => $this->postDate,
            'errors' => $this->getErrors('postDate'),
            'disabled' => $static,
        ]);

        // Expiry Date
        $fields[] = Cp::dateTimeFieldHtml([
            'status' => $this->getAttributeStatus('expiryDate'),
            'label' => Craft::t('app', 'Expiry Date'),
            'id' => 'expiryDate',
            'name' => 'expiryDate',
            'value' => $this->expiryDate,
            'errors' => $this->getErrors('expiryDate'),
            'disabled' => $static,
        ]);

        $fields[] = parent::metaFieldsHtml($static);

        return implode("\n", $fields);
    }

    protected function uiLabel(): ?string
    {
        if (!isset($this->title) || trim($this->title) === '') {
            return Craft::t('app', 'Untitled {type}', [
                'type' => self::lowerDisplayName(),
            ]);
        }

        return null;
    }

    protected function attributeHtml(string $attribute): string
    {
        if ($attribute === 'type') {
            $type = $this->getType();

            return Html::encode($type->name);
        }

        if ($attribute === 'sessions' || $attribute === 'ticketTypes') {
            // Includes disabled ones, as their chips show a status and the Capacity column counts them
            $elements = $attribute === 'sessions' ? $this->getSessions(true) : $this->getTicketTypes(true);
            $elementsService = Craft::$app->getElements();

            return Cp::elementPreviewHtml($elements->filter(fn(ElementInterface $element) => $elementsService->canView($element))->all());
        }

        if ($attribute === 'eventCapacitySummary') {
            return Html::encode($this->getCpCapacitySummaryLabel());
        }

        if ($attribute === 'purchasedSeats') {
            $active = $this->getPurchasedSeatsCount();
            $cancelled = Events::$plugin->getPurchasedTickets()->getCancelledSeatsCountForEvent($this->id);

            if ($cancelled > 0) {
                return Html::encode(Craft::t('events', '{active} ({cancelled} cancelled)', [
                    'active' => $active,
                    'cancelled' => $cancelled,
                ]));
            }

            return (string)$active;
        }

        if ($attribute === 'remainingSeats') {
            return Html::encode($this->getCpRemainingSeatsLabel());
        }

        return parent::attributeHtml($attribute);
    }

    private function getCpCapacitySummaryLabel(): string
    {
        if ($this->capacity !== null && $this->capacity !== '') {
            return (string)$this->capacity;
        }

        $sessions = $this->getSessions(true);
        $ticketTypes = $this->getTicketTypes(true);

        if ($sessions->isNotEmpty()) {
            $sum = 0;

            foreach ($sessions as $session) {
                $sessionCapacity = $session->getCapacityLimit();

                if ($sessionCapacity !== null) {
                    $sum += $sessionCapacity;

                    continue;
                }

                $sessionSum = $this->_ticketTypesCapacity($ticketTypes);

                if ($sessionSum === null) {
                    return Craft::t('events', 'Unlimited');
                }

                $sum += $sessionSum;
            }

            return (string)$sum;
        }

        $sum = $this->_ticketTypesCapacity($ticketTypes);

        return $sum !== null ? (string)$sum : Craft::t('events', 'Unlimited');
    }

    /**
     * The total capacity of the ticket types, or null when there are none or any of them is unlimited (blank capacity).
     */
    private function _ticketTypesCapacity(iterable $ticketTypes): ?int
    {
        $sum = null;

        foreach ($ticketTypes as $ticketType) {
            if ($ticketType->capacity === null || $ticketType->capacity === '') {
                return null;
            }

            $sum = ($sum ?? 0) + (int)$ticketType->capacity;
        }

        return $sum;
    }

    private function getCpRemainingSeatsLabel(): string
    {
        if ($this->capacity !== null && $this->capacity !== '') {
            return (string)max(0, (int)$this->capacity - $this->getPurchasedSeatsCount());
        }

        $aggregated = $this->getAggregatedTicketsRemaining();

        return $aggregated === null ? "\u{2014}" : (string)$aggregated;
    }

    /**
     * Sum of per-ticket remaining stock when there is no event-level capacity cap.
     * Returns null when any ticket is effectively unlimited.
     */
    private function getAggregatedTicketsRemaining(): ?int
    {
        $sum = 0;

        foreach ($this->getSessions(true) as $session) {
            $sessionRemaining = $session->getRemainingSeatsCount();

            if ($sessionRemaining !== null) {
                $sum += $sessionRemaining;

                continue;
            }

            foreach ($this->_getTicketTypeRemainingSeats()[$session->id] ?? [] as $remaining) {
                if ($remaining === null) {
                    return null;
                }

                $sum += $remaining;
            }
        }

        return $sum;
    }

    protected function cacheTags(): array
    {
        return [
            "eventType:$this->typeId",
            ...$this->_sessionCacheTags,
        ];
    }

    protected function cpEditUrl(): ?string
    {
        $eventType = $this->getType();

        $path = sprintf('events/events/%s/%s', $eventType->handle, $this->getCanonicalId());

        // Ignore homepage/temp slugs
        if ($this->slug && !str_starts_with($this->slug, '__')) {
            $path .= sprintf('-%s', str_replace('/', '-', $this->slug));
        }

        return $path;
    }

    protected function cpRevisionsUrl(): ?string
    {
        return sprintf('%s/revisions', $this->cpEditUrl());
    }


    // Private Methods
    // =========================================================================

    /**
     * Session titles are stored when a session is saved, so render those that include something from the event again. Only
     * the ones that change are written, and each site's titles use the event as it is on that site.
     */
    private function _updateSessionTitles(): void
    {
        if (!str_contains($this->getType()->sessionTitleFormat, 'event')) {
            return;
        }

        $updatedIds = [];
        $error = null;

        // Craft keeps the first formatter it creates, so set its definition again to get one for each site's language
        $formatter = Craft::$app->getComponents()['formatter'];

        try {
            // One site at a time, to limit how many sessions are loaded at once
            foreach (Craft::$app->getSites()->getAllSiteIds(true) as $siteId) {
                $event = self::find()->id($this->id)->siteId($siteId)->status(null)->one();

                if (!$event) {
                    continue;
                }

                Craft::$app->set('formatter', $formatter);

                foreach (Session::find()->eventId($this->id)->siteId($siteId)->status(null)->all() as $session) {
                    $session->setPrimaryOwner($event);
                    $session->setOwner($event);

                    try {
                        if ($session->replaceTitle($session->renderTitle($event))) {
                            $updatedIds[$session->id] = $session->id;
                        }
                    } catch (Throwable $e) {
                        // The title format can fail for a session, which shouldn't stop the event from being saved. Many
                        // sessions can fail the same way, so only log the first.
                        $error ??= "session $session->id on site $siteId: " . $e->getMessage();
                    }
                }
            }
        } finally {
            Craft::$app->set('formatter', $formatter);
        }

        if ($error !== null) {
            Events::error("Unable to update some session titles of event $this->id, starting with $error");
        }

        if (!$updatedIds) {
            return;
        }

        // Craft clears a session's caches when it's saved, but these aren't. Clear them once for all of the sessions, after the
        // transaction, as other visitors would only cache the old titles again before then.
        Craft::$app->getDb()->onAfterTransaction(function() use ($updatedIds) {
            $this->_sessionCacheTags = ['element::' . Session::class . '::*', ...array_map(fn(int $id) => "element::$id", array_values($updatedIds))];
            Craft::$app->getElements()->invalidateCachesForElement($this);
            $this->_sessionCacheTags = [];
        });

        // Update their search indexes as well. The job loads all of its sessions at once, so give it a limited number of them.
        foreach (array_chunk($updatedIds, 500) as $ids) {
            Queue::push(new UpdateSearchIndex([
                'elementType' => Session::class,
                'elementId' => $ids,
                'fieldHandles' => [],
            ]));
        }
    }

    /**
     * Returns the seats each ticket has left of its ticket type's capacity, or `null` when that's unlimited, by session.
     * An event can have thousands of tickets, so this reads rows for the whole query result and creates no tickets.
     */
    private function _getTicketTypeRemainingSeats(): array
    {
        if ($this->_ticketTypeRemainingSeats !== null) {
            return $this->_ticketTypeRemainingSeats;
        }

        $events = [$this->id => $this];

        foreach ($this->elementQueryResult ?? [] as $event) {
            if ($event instanceof self && $event->siteId === $this->siteId && $event->capacity === null) {
                $events[$event->id] ??= $event;
            }
        }

        $rows = Ticket::find()
            ->select(['elements.id', 'events_tickets.eventId', 'events_tickets.sessionId', 'events_tickets.typeId'])
            ->eventId(array_keys($events))
            ->siteId($this->siteId)
            ->status(null)
            ->asArray()
            ->all();

        // Tickets use their type in any status, so don't rely on the types loaded for the event.
        $ticketTypes = ParentElements::load([TicketType::class => array_column($rows, 'typeId')])[TicketType::class];
        $counts = Events::$plugin->getPurchasedTickets()->getMemoisedCounts('ticketId', array_column($rows, 'id'));

        foreach ($events as $event) {
            $event->_ticketTypeRemainingSeats = [];
        }

        foreach ($rows as $row) {
            $ticketType = $ticketTypes[$row['typeId']] ?? null;
            $remaining = null;

            if ($ticketType?->capacity !== null) {
                $remaining = max(0, $ticketType->capacity - ($counts[$row['id']] ?? 0));
            }

            $events[$row['eventId']]->_ticketTypeRemainingSeats[$row['sessionId']][] = $remaining;
        }

        return $this->_ticketTypeRemainingSeats;
    }

    /**
     * Whether this draft is being saved to publish it. If that save is refused, Craft saves the draft again to keep the
     * edits, with `applyingDraft` still set but the scenario changed to `essentials`.
     */
    private function _isPublishingDraft(): bool
    {
        return $this->applyingDraft && $this->getScenario() !== self::SCENARIO_ESSENTIALS;
    }

    private function _getSessionsToSave(): SessionCollection|SessionQuery
    {
        // Nested sessions save themselves, so a draft autosave only has to write new sessions and their order.
        // Applying a draft or creating an event still saves them all, as their titles can use the event's.
        if (!$this->_sessionsMarkedDirty || !$this->getIsDraft() || $this->_isPublishingDraft()) {
            return $this->getAllSessions();
        }

        // Craft saves every element in a collection, and only new or moved elements in a query's cached result.
        $query = self::createSessionQuery($this)->status(null);
        $query->setCachedResult($this->getAllSessions()->values()->all());

        return $query;
    }

    private function _getTicketTypesToSave(): TicketTypeCollection|TicketTypeQuery
    {
        // Nested ticket types save themselves, so a change in the panel only has to write new ticket types and their order.
        // Saving a draft must not save the ones it shares with the live event. Craft needs them all when it publishes a new event.
        if (!$this->_ticketTypesMarkedDirty || $this->propagateRequired) {
            return $this->getAllTicketTypes();
        }

        $query = self::createTicketTypeQuery($this)->status(null);
        $query->setCachedResult($this->getAllTicketTypes()->values()->all());

        return $query;
    }

    private function _shouldSaveRevision(): bool
    {
        return ($this->id && !$this->propagating && !$this->resaving && !$this->getIsDraft() && !$this->getIsRevision() && $this->getType()->enableVersioning);
    }

    /**
     * Shares this event with its eager-loaded sessions or ticket types, as `getSessions()` and `getTicketTypes()` do.
     */
    private function _setAsOwner(array $elements): array
    {
        foreach ($elements as $element) {
            // Setting the owner also sets the site, so leave elements that were loaded from another one
            if ($element->siteId !== $this->siteId) {
                continue;
            }

            if ($element->primaryOwnerId === $this->id) {
                $element->setPrimaryOwner($this);
            }

            if ($element->ownerId === $this->id) {
                $element->setOwner($this);
            }
        }

        return $elements;
    }

    private function _shouldQueueTicketUpdates(): bool
    {
        if (!$this->id || $this->propagating || $this->resaving || $this->getIsDraft() || $this->getIsRevision()) {
            return false;
        }

        if ($this->updateTickets) {
            return true;
        }

        return Events::$plugin->getSettings()->applyPendingTicketUpdates && $this->hasPendingTicketChanges();
    }

    /**
     * The site used to find this event's sessions and ticket types when syncing tickets. That's the current site, as it
     * always has been, unless the event's type isn't enabled for it (for example, a type that's only on another site,
     * while the control panel or the queue runs on the primary site). Nothing would be found on the current site then, so
     * the first site the event was saved for is used, whichever one it was loaded from. That's the one the queue loads.
     * Otherwise, the control panel could compare one site's sessions with the ones the queue found on another. Tickets
     * themselves aren't localized, so they're always on the primary site.
     */
    private function _getTicketSiteId(): int
    {
        $currentSiteId = (int)Craft::$app->getSites()->getCurrentSite()->id;
        $siteIds = array_column($this->getSupportedSites(), 'siteId');

        if (in_array($currentSiteId, $siteIds)) {
            return $currentSiteId;
        }

        if (count($siteIds) > 1) {
            $firstSiteId = (new Query())
                ->select(['siteId'])
                ->from([Table::ELEMENTS_SITES])
                ->where(['elementId' => $this->id, 'siteId' => $siteIds])
                ->orderBy(['id' => SORT_ASC])
                ->scalar();

            if ($firstSiteId) {
                return (int)$firstSiteId;
            }
        }

        return (int)$this->siteId;
    }

    /**
     * Brings new tickets' stored prices and names in line. They were given the event, sessions and ticket types as they
     * were when the update started, and one that was saved since then only updated the tickets that existed at the time.
     */
    private function _syncNewTickets(array $createdTicketIds): void
    {
        // Every ticket's price and whether it's promotable, as this is quick and a wrong one would otherwise stay wrong
        TicketPurchasableStoreSync::syncEventTicketPrices($this->id);
        TicketPurchasableStoreSync::syncEventTicketPromotable($this->id);

        // Names take longer, so only check the tickets this update created, and any created since the last one that finished,
        // which are from one that stopped partway. Calling this directly doesn't record an update, so there's nothing to go
        // by when the event has none.
        $ticketIds = $createdTicketIds;
        $updates = (new Query())
            ->from('{{%events_ticket_updates}}')
            ->where(['eventId' => $this->id]);

        if ((clone $updates)->exists()) {
            $lastFinished = $updates->andWhere(['status' => EventTicketUpdate::STATUS_COMPLETE])->max('[[dateUpdated]]');
            $ticketIds = array_values(array_unique([...$ticketIds, ...Ticket::find()
                ->eventId($this->id)
                ->status(null)
                ->andWhere($lastFinished ? ['>=', 'elements.dateCreated', $lastFinished] : [])
                ->ids()]));
        }

        if (!$ticketIds) {
            return;
        }

        $storedTitle = (new Query())
            ->select(['title'])
            ->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => $this->id, 'siteId' => $this->siteId])
            ->scalar();

        $storedTitleFormat = (new Query())
            ->select(['ticketTitleFormat'])
            ->from('{{%events_event_types}}')
            ->where(['id' => $this->typeId])
            ->scalar();

        if ($storedTitleFormat !== $this->getType()->ticketTitleFormat) {
            Events::$plugin->getEventTypes()->refreshEventTypes();
        }

        TicketDescriptions::sync(['id' => $ticketIds], $storedTitle !== $this->title || array_diff($ticketIds, $createdTicketIds) ? [$this->id] : []);
    }

    private function _getTicketParentIds(): array
    {
        $siteId = $this->_getTicketSiteId();

        // We only need to update tickets when session or ticket types have been added or removed.
        $sessionIds = Session::find()->eventId($this->id)->siteId($siteId)->ids();
        $ticketTypeIds = TicketType::find()->eventId($this->id)->siteId($siteId)->ids();

        return [$sessionIds, $ticketTypeIds];
    }

    private function _getTicketCacheIds(?array $parentIds = null): array
    {
        // Include tickets, in case they've been deleted through other means
        $ticketIds = Ticket::find()->eventId($this->id)->ids();

        return [...($parentIds ?? $this->_getTicketParentIds()), $ticketIds];
    }

    /**
     * Returns the new status of each ticket whose stored one is out of date, by ticket ID.
     *
     * Tickets aren't localized, so they have a single status. A ticket is enabled when its session and ticket type are
     * both enabled on at least one of the event's sites, and `Ticket::getStatus()` then checks the site it's viewed on. The stored statuses
     * are compared, as a ticket that's loaded on a site its event isn't on is always disabled.
     */
    private function _getTicketStatusChanges(): array
    {
        $enabledIds = (new Query())
            ->select(['tickets.id'])
            ->distinct()
            ->from(['tickets' => '{{%events_tickets}}'])
            ->innerJoin(['sessions' => Table::ELEMENTS], '[[sessions.id]] = [[tickets.sessionId]]')
            ->innerJoin(['types' => Table::ELEMENTS], '[[types.id]] = [[tickets.typeId]]')
            ->innerJoin(['sessions_sites' => Table::ELEMENTS_SITES], '[[sessions_sites.elementId]] = [[sessions.id]]')
            ->innerJoin(['types_sites' => Table::ELEMENTS_SITES], '[[types_sites.elementId]] = [[types.id]] AND [[types_sites.siteId]] = [[sessions_sites.siteId]]')
            ->where([
                'tickets.eventId' => $this->id,
                'sessions.enabled' => true,
                'types.enabled' => true,
                'sessions_sites.enabled' => true,
                'types_sites.enabled' => true,
                'sessions_sites.siteId' => array_column($this->getSupportedSites(), 'siteId'),
            ])
            ->column();

        $statuses = (new Query())
            ->select(['tickets.id', 'elements.enabled'])
            ->from(['tickets' => '{{%events_tickets}}'])
            ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[tickets.id]]')
            ->where(['tickets.eventId' => $this->id, 'elements.dateDeleted' => null])
            ->pairs();

        $enabledIds = array_flip($enabledIds);
        $changes = [];

        foreach ($statuses as $ticketId => $status) {
            $enabled = isset($enabledIds[$ticketId]);

            if ((bool)$status !== $enabled) {
                $changes[$ticketId] = $enabled;
            }
        }

        return $changes;
    }

    private function _createTicketCacheKey(array $ids, bool $ignoreOrder = true): string
    {
        // Sessions, ticket types and tickets come back in the order set for the event, which doesn't affect its tickets.
        if ($ignoreOrder) {
            foreach ($ids as &$group) {
                sort($group);
            }

            unset($group);
        }

        return hash('sha256', Json::encode(array_merge(...$ids)));
    }

    private function _getTicketStatusWidgetHtml(array $status, string $statusUrl, bool $readOnly, bool $canApply): string
    {
        $state = $status['state'] ?? EventTicketUpdate::STATUS_COMPLETE;
        $progress = round(($status['progress'] ?? 0) * 100);
        $description = $status['description'] ?? null;
        $error = $status['error'] ?? null;

        $html = Html::beginTag('div', [
            'class' => [
                'meta',
                'events-ticket-status',
                'events-ticket-status--' . $state,
            ],
            'style' => $this->_getTicketStatusContainerStyle($state),
            // The edit page polls this while an update runs and reloads when it's done, which a draft's page shouldn't
            'data-events-ticket-status' => !$readOnly,
            'data-event-id' => $this->id,
            'data-status-url' => $statusUrl,
            'data-state' => $state,
        ]);

        $html .= Html::beginTag('div', ['class' => 'events-ticket-status__header']) .
            Html::tag('span', null, [
                'class' => ['icon', 'events-ticket-status__icon'],
                'aria-hidden' => true,
                'data-icon' => $this->_getTicketStatusIcon($state),
            ]) .
            Html::tag('div', $this->_getTicketStatusTitle($state), [
                'class' => 'events-ticket-status__title',
            ]) .
        Html::endTag('div');

        if (in_array($state, [EventTicketUpdate::STATUS_QUEUED, EventTicketUpdate::STATUS_RUNNING], true)) {
            $html .= Html::beginTag('div', ['class' => 'events-ticket-status__progress-wrap']) .
                Html::beginTag('div', [
                    'class' => 'events-ticket-status__progress',
                    'role' => 'progressbar',
                    'aria-valuemin' => 0,
                    'aria-valuemax' => 100,
                    'aria-valuenow' => $progress,
                ]) .
                    Html::tag('div', null, [
                        'class' => 'events-ticket-status__progress-bar',
                        'style' => ['width' => $progress . '%'],
                    ]) .
                Html::endTag('div') .
                Html::tag('p', Html::encode($description ?: Craft::t('events', 'Updating tickets…')), [
                    'class' => 'events-ticket-status__description',
                ]) .
                Html::tag('p', $progress . '%', [
                    'class' => 'events-ticket-status__percent',
                ]) .
            Html::endTag('div');
        } elseif ($state === 'pending') {
            $html .= Html::tag('p', Craft::t('events', 'Changes to this event have affected your tickets and updates should be applied.'), [
                'class' => 'events-ticket-status__message',
            ]);

            if ($canApply) {
                $html .= Html::submitButton(Craft::t('events', 'Apply ticket updates'), [
                    'class' => 'formsubmit btn events-ticket-status__apply',
                    'data-redirect' => Craft::$app->getSecurity()->hashData('{cpEditUrl}'),
                    'data-params' => [
                        'updateTickets' => true,
                    ],
                ]);
            }
        } elseif ($state === EventTicketUpdate::STATUS_FAILED) {
            $html .= Html::tag('p', Html::encode($error ?: Craft::t('events', 'Ticket updates could not be applied.')), [
                'class' => 'events-ticket-status__error',
            ]);

            if ($canApply) {
                $html .= Html::submitButton(Craft::t('events', 'Retry ticket updates'), [
                    'class' => 'formsubmit btn events-ticket-status__apply',
                    'data-redirect' => Craft::$app->getSecurity()->hashData('{cpEditUrl}'),
                    'data-params' => [
                        'updateTickets' => true,
                    ],
                ]);
            }
        }

        return $html . Html::endTag('div');
    }

    private function _getTicketStatusContainerStyle(string $state): array
    {
        // Inline styles are required to override Craft's `.meta` sidebar background.
        return match ($state) {
            EventTicketUpdate::STATUS_QUEUED, EventTicketUpdate::STATUS_RUNNING => [
                'background-color' => 'var(--blue-050) !important',
                'box-shadow' => '0 0 0 1px #c8d9f0, 0 2px 12px rgba(205, 216, 228, .5)',
            ],
            EventTicketUpdate::STATUS_FAILED => [
                'background-color' => 'var(--red-050) !important',
                'box-shadow' => '0 0 0 1px #f0c8c8, 0 2px 12px rgba(205, 216, 228, .5)',
            ],
            'pending' => [
                'background-color' => 'var(--yellow-050) !important',
                'box-shadow' => '0 0 0 1px #f6d9b8, 0 2px 12px rgba(205, 216, 228, .5)',
            ],
            default => [
                'background-color' => 'var(--green-050) !important',
                'box-shadow' => '0 0 0 1px #c7e5d2, 0 2px 12px rgba(205, 216, 228, .5)',
            ],
        };
    }

    private function _getTicketStatusIcon(string $state): string
    {
        return match ($state) {
            EventTicketUpdate::STATUS_QUEUED, EventTicketUpdate::STATUS_RUNNING => 'time',
            EventTicketUpdate::STATUS_FAILED => 'alert',
            'pending' => 'alert',
            default => 'circle-check',
        };
    }

    private function _getTicketStatusTitle(string $state): string
    {
        return match ($state) {
            EventTicketUpdate::STATUS_QUEUED, EventTicketUpdate::STATUS_RUNNING => Craft::t('events', 'Updating tickets…'),
            EventTicketUpdate::STATUS_FAILED => Craft::t('events', 'Ticket update failed'),
            'pending' => Craft::t('events', 'Pending ticket updates'),
            default => Craft::t('events', 'No pending ticket updates.'),
        };
    }

    private static function createSessionQuery(Event $event): SessionQuery
    {
        return Session::find()
            ->eventId($event->id)
            ->siteId($event->siteId)
            // A revision owns revisions of its nested elements, as with Craft's Matrix entries. Reverting reads them here.
            ->revisions($event->getIsRevision() ? null : false)
            ->trashed($event->getIsRevision() ? null : false)
            ->orderBy(['sortOrder' => SORT_ASC]);
    }

    /**
     * Tickets are only generated for the canonical event, so a draft (including the ones previews use) lists the
     * canonical tickets whose session and ticket type it still shares. Sessions and ticket types the draft has added
     * or edited have no tickets until it's applied, so they're left out rather than shown with the live details. The
     * tickets are bound to the draft, so they show their prices but can't be bought from it.
     */
    private function _getDraftTickets(): TicketCollection
    {
        $sessionIds = $this->getSessions(true)->map(fn(Session $session) => $session->id)->all();
        $ticketTypeIds = $this->getTicketTypes(true)->map(fn(TicketType $ticketType) => $ticketType->id)->all();

        return self::createTicketQuery($this)
            ->eventId($this->getCanonicalId())
            ->status(null)
            ->collect()
            ->filter(fn(Ticket $ticket) => in_array($ticket->sessionId, $sessionIds) && in_array($ticket->typeId, $ticketTypeIds))
            ->each(fn(Ticket $ticket) => $ticket->setEvent($this))
            ->values();
    }

    private static function createTicketQuery(Event $event): TicketQuery
    {
        return Ticket::find()
            ->eventId($event->id)
            ->siteId($event->siteId)
            ->eventSiteId($event->siteId);
    }

    private static function createTicketTypeQuery(Event $event): TicketTypeQuery
    {
        return TicketType::find()
            ->eventId($event->id)
            ->siteId($event->siteId)
            // A revision owns revisions of its nested elements, as with Craft's Matrix entries. Reverting reads them here.
            ->revisions($event->getIsRevision() ? null : false)
            ->trashed($event->getIsRevision() ? null : false)
            ->orderBy(['sortOrder' => SORT_ASC]);
    }

}
