<?php
namespace verbb\events\elements;

use verbb\events\Events;
use verbb\events\web\assets\cp\SessionEditAsset;
use verbb\events\web\assets\cp\SessionIndexAsset;
use verbb\events\base\Frequency;
use verbb\events\base\FrequencyInterface;
use verbb\events\elements\actions\DeleteSessions;
use verbb\events\elements\db\SessionQuery;
use verbb\events\elements\deletionblockers\PurchasedTicketsBlocker;
use verbb\events\elements\traits\EventElementTrait;
use verbb\events\elements\traits\IntegerInputTrait;
use verbb\events\elements\traits\PurchasedTicketTrait;
use verbb\events\fieldlayoutelements\SessionStartDateTimeField;
use verbb\events\frequencies;
use verbb\events\helpers\NestedElementPermissions;
use verbb\events\helpers\OwnerEvents;
use verbb\events\helpers\TicketDescriptions;
use verbb\events\helpers\TimeZones;
use verbb\events\models\EventType;
use verbb\events\models\FrequencyRepeatEnd;
use verbb\events\models\OccurrenceRange;
use verbb\events\models\SessionRecurrenceData;
use verbb\events\records\Session as SessionRecord;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\Model;
use craft\base\NestedElementInterface;
use craft\base\NestedElementTrait;
use craft\db\Query;
use craft\db\Table;
use craft\elements\actions\Restore;
use craft\elements\db\EagerLoadPlan;
use craft\elements\ElementCollection;
use craft\elements\User;
use craft\errors\InvalidPluginException;
use craft\helpers\Cp;
use craft\helpers\Component as ComponentHelper;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\helpers\Html;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use craft\i18n\Formatter;
use craft\i18n\Locale;
use craft\models\FieldLayout;
use craft\validators\DateTimeValidator;

use yii\base\Exception;
use yii\base\InvalidArgumentException;
use yii\base\InvalidConfigException;
use yii\db\Expression;

use verbb\base\helpers\Locale as LocaleHelper;

use DateTime;
use DateTimeZone;
use OverflowException;
use Throwable;

use Jsvrcek\ICS\Model\CalendarEvent;

class Session extends Element implements NestedElementInterface
{
    // Static Methods
    // =========================================================================

    public static function displayName(): string
    {
        // Craft’s own jobs, such as a queued resave, use this in their names, where an error would stop the rest of the queue.
        // Events’ translations aren’t available while it’s disabled.
        return Events::$plugin ? Craft::t('events', 'Session') : 'Session';
    }

    public static function lowerDisplayName(): string
    {
        return Events::$plugin ? Craft::t('events', 'session') : 'session';
    }

    public static function pluralDisplayName(): string
    {
        return Events::$plugin ? Craft::t('events', 'Sessions') : 'Sessions';
    }

    public static function pluralLowerDisplayName(): string
    {
        return Events::$plugin ? Craft::t('events', 'sessions') : 'sessions';
    }

    public static function refHandle(): ?string
    {
        return 'session';
    }

    public static function hasTitles(): bool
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

    public static function trackChanges(): bool
    {
        return true;
    }

    public static function find(): SessionQuery
    {
        return new SessionQuery(static::class);
    }

    public static function gqlTypeNameByContext(mixed $context): string
    {
        return $context->handle . '_Session';
    }

    public static function gqlScopesByContext(mixed $context): array
    {
        return ['eventsEventTypes.' . $context->uid];
    }

    public static function deletionBlockers(ElementCollection $elements, bool $hardDelete): array
    {
        return [
            new PurchasedTicketsBlocker($elements, $hardDelete),
            ...parent::deletionBlockers($elements, $hardDelete),
        ];
    }

    public static function eagerLoadingMap(array $sourceElements, string $handle): array|null|false
    {
        if (in_array($handle, ['event', 'owner', 'primaryOwner'])) {
            // Get the source element IDs
            $sourceElementIds = [];

            foreach ($sourceElements as $sourceElement) {
                $sourceElementIds[] = $sourceElement->id;
            }

            $map = (new Query())
                ->select('id as source, primaryOwnerId as target')
                ->from('{{%events_sessions}}')
                ->where(['in', 'id', $sourceElementIds])
                ->all();

            return [
                'elementType' => Event::class,
                'map' => $map,
                'criteria' => [
                    'status' => null,
                ],
            ];
        }

        return self::traitEagerLoadingMap($sourceElements, $handle);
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

        return array_map(fn(EventType $eventType) => $eventType->getSessionFieldLayout(), $eventTypes);
    }

    protected static function defineSources(?string $context = null): array
    {
        $eventTypes = Events::$plugin->getEventTypes()->getViewableEventTypes();

        $sources = [
            [
                'key' => '*',
                'label' => Craft::t('events', 'All sessions'),
                'defaultSort' => ['startDate', 'desc'],
            ],
        ];

        foreach ($eventTypes as $eventType) {
            $sources[] = ['heading' => $eventType->name];

            $events = Event::find()->typeId($eventType->id)->all();

            foreach ($events as $event) {
                $key = 'event:' . $event->uid;

                $sources[] = [
                    'key' => $key,
                    'label' => $event->title,
                    'criteria' => [
                        'eventId' => $event->id,
                    ],
                ];
            }
        }

        return $sources;
    }

    protected static function defineActions(string $source): array
    {
        $actions = [];
        $actions[] = DeleteSessions::class;
        $actions[] = Restore::class;

        return $actions;
    }

    protected static function includeSetStatusAction(): bool
    {
        return true;
    }

    protected static function defineTableAttributes(): array
    {
        return [
            'startDate' => ['label' => Craft::t('events', 'Start Date')],
            'endDate' => ['label' => Craft::t('events', 'End Date')],
            'allDay' => ['label' => Craft::t('events', 'All Day')],
            'capacity' => ['label' => Craft::t('events', 'Capacity')],
            'isRecurring' => ['label' => Craft::t('events', 'Is Occurrence?')],
        ];
    }

    protected static function defineDefaultTableAttributes(string $source): array
    {
        $attributes = [];
        $attributes[] = 'startDate';
        $attributes[] = 'endDate';
        $attributes[] = 'allDay';
        $attributes[] = 'isRecurring';

        return $attributes;
    }


    // Traits
    // =========================================================================

    use EventElementTrait;
    use IntegerInputTrait;
    use PurchasedTicketTrait;

    use NestedElementTrait {
        eagerLoadingMap as traitEagerLoadingMap;
        setPrimaryOwner as traitSetPrimaryOwner;
        setOwner as traitSetOwner;
        setEagerLoadedElements as traitSetEagerLoadedElements;
    }


    // Properties
    // =========================================================================

    public ?DateTime $startDate = null;
    public ?DateTime $endDate = null;
    public bool $allDay = false;
    public ?int $capacity = null;
    public ?string $groupUid = null;
    public bool $isRecurring = false;
    public ?int $sortOrder = null;
    public bool $deletedWithEvent = false;

    public FrequencyInterface $frequency;
    public ?OccurrenceRange $occurrenceRange = null;

    private static array $_duplicateGroupUids = [];
    private static array $_failedTitleFormats = [];
    private ?string $_lastTitle = null;
    private bool $_datesChanged = false;
    private ?TicketCollection $_tickets = null;
    private ?string $_eventSlug = null;
    private ?string $_eventTypeHandle = null;
    private ?string $_timeZone = null;
    private bool $_syncTicketDescriptions = false;


    // Public Methods
    // =========================================================================

    public function __construct(array $config = [])
    {
        // Ensure that `frequencyData` is always typecast properly
        if (!array_key_exists('frequency', $config) || !($config['frequency'] instanceof FrequencyInterface)) {
            $config['frequency'] = new frequencies\Once();
        }

        parent::__construct($config);
    }

    public function setScenario($value): void
    {
        // Craft’s resave and propagate jobs set this just before they save each of these. While Events is disabled they’d otherwise
        // finish without doing their work, so this makes them fail instead, and they can be retried.
        if (!Events::$plugin) {
            throw new InvalidPluginException('events', 'Sessions can’t be saved while Events is disabled.');
        }

        parent::setScenario($value);
    }

    public function init(): void
    {
        parent::init();

        // Validating a session replaces its title with a placeholder
        $this->_lastTitle = $this->title;
    }

    public function canView(User $user): bool
    {
        if (parent::canView($user)) {
            return true;
        }

        $event = $this->getOwner();

        if ($event === null) {
            return false;
        }

        try {
            $eventType = $event->getType();
        } catch (Exception) {
            return false;
        }

        return $user->can("events-viewSessions:{$eventType->uid}");
    }

    public function canSave(User $user): bool
    {
        $event = $this->getOwner();

        if ($event === null) {
            return false;
        }

        try {
            $eventType = $event->getType();
        } catch (Exception) {
            return false;
        }

        $permission = !$this->id || $this->getIsUnpublishedDraft() ? 'events-createSessions' : 'events-editSessions';

        return $user->can("$permission:{$eventType->uid}") && NestedElementPermissions::canChangeOwners($this, $user);
    }

    public function canDelete(User $user): bool
    {
        if (parent::canDelete($user)) {
            return true;
        }

        $event = $this->getOwner();

        if ($event === null) {
            return false;
        }

        try {
            $eventType = $event->getType();
        } catch (Exception) {
            return false;
        }

        return $user->can("events-deleteSessions:{$eventType->uid}") && $this->_canDeleteFromOwner($user);
    }

    public function canDuplicate(User $user): bool
    {
        $event = $this->getOwner();

        if ($event === null) {
            return false;
        }

        try {
            $eventType = $event->getType();
        } catch (Exception) {
            return false;
        }

        return $user->can("events-createSessions:{$eventType->uid}") &&
            $user->can("events-editSessions:{$eventType->uid}") &&
            NestedElementPermissions::canChangeOwners($this, $user);
    }

    public function canDuplicateAsDraft(User $user): bool
    {
        $event = $this->getOwner();

        if ($event === null) {
            return false;
        }

        try {
            $eventType = $event->getType();
        } catch (Exception) {
            return false;
        }

        return $user->can("events-createSessions:{$eventType->uid}") &&
            NestedElementPermissions::canChangeOwners($this, $user);
    }

    public function safeAttributes()
    {
        $attributes = parent::safeAttributes();
        $attributes[] = 'eventId';

        return $attributes;
    }

    public function attributes(): array
    {
        $attributes = parent::attributes();
        $attributes[] = 'event';

        return $attributes;
    }

    public function setAttributes($values, $safeOnly = true): void
    {
        $values = $this->captureIntegerInputs($values, ['capacity']);

        parent::setAttributes($values, $safeOnly);
    }

    public function setAttributesFromRequest(array $values): void
    {
        if (array_key_exists('frequencyData', $values)) {
            $typedFrequency = new frequencies\Once();
            $frequencyInput = $values['frequencyData'];

            if (is_array($frequencyInput)) {
                $frequencyType = $frequencyInput['type'] ?? null;
                $frequencyData = is_string($frequencyType) ? ($frequencyInput[$frequencyType] ?? []) : [];

                if (is_string($frequencyType) && is_array($frequencyData)) {
                    $frequency = Events::$plugin->getSessions()->getFrequencyById($frequencyType);

                    if ($frequency) {
                        $frequencyData = $this->_requestModelConfig($frequency, $frequencyData);

                        if (isset($frequencyData['repeatEnd']) && is_array($frequencyData['repeatEnd'])) {
                            $repeatEnd = new FrequencyRepeatEnd();
                            $frequencyData['repeatEnd'] = $this->_requestModelConfig($repeatEnd, $frequencyData['repeatEnd']);
                        }

                        // Create a new class of the same type, just in case
                        $typedFrequency = new (get_class($frequency))($frequencyData);
                    }
                }
            }

            $values['frequency'] = $typedFrequency;
        }

        // A time zone chosen with the start date's time zone picker, when the field layout shows it. Craft converts the
        // posted dates to the editor's time zone, so keep the choice for generating recurring occurrences. Date inputs
        // without the picker post the editor's time zone too, and the picker starts on it, so only a different time
        // zone is a choice.
        $startDateField = $this->getFieldLayout()?->getFirstElementByType(SessionStartDateTimeField::class);

        if ($startDateField?->showTimeZone && is_array($values['startDate'] ?? null) && is_string($values['startDate']['timezone'] ?? null)) {
            $postedTimeZone = DateTimeHelper::normalizeTimeZone($values['startDate']['timezone']);

            if ($postedTimeZone && (new DateTimeZone($postedTimeZone))->getName() !== (new DateTimeZone(Craft::$app->getTimeZone()))->getName()) {
                $this->_timeZone = $postedTimeZone;
            }
        }

        if (array_key_exists('occurrenceRange', $values)) {
            $occurrenceRange = new OccurrenceRange();
            $occurrenceRangeData = is_array($values['occurrenceRange']) ? $values['occurrenceRange'] : [];
            $values['occurrenceRange'] = new OccurrenceRange($this->_requestModelConfig($occurrenceRange, $occurrenceRangeData));
            $values['occurrenceRange']->setRequestUser(Craft::$app->getUser()->getIdentity());
        }

        parent::setAttributesFromRequest($values);
    }

    public function getIsRecurring(): bool
    {
        return $this->isRecurring;
    }

    public function getIsAvailable(): bool
    {
        if (!$this->getPrimaryOwner()) {
            return false;
        }

        if ($this->getPrimaryOwner()->getIsDraft()) {
            return false;
        }

        if ($this->getPrimaryOwner()->status != Event::STATUS_LIVE) {
            return false;
        }

        // An available ticket here also makes the event available, so there's no need to check the event's other tickets.
        return $this->getTickets()->contains(fn(Ticket $ticket) => $ticket->getIsAvailable());
    }

    public function getAvailableTickets(): TicketCollection
    {
        // Filter a copy, so the memoised `getTickets()` collection keeps every ticket.
        return $this->getTickets()->filter(fn(Ticket $ticket) => $ticket->getIsAvailable());
    }

    public function getFieldLayout(): ?FieldLayout
    {
        $fieldLayout = parent::getFieldLayout();

        if ($fieldLayout) {
            // Session field layouts are stored on the event type so retrieving the field layout by ID does not set the provider
            $eventType = collect(Events::$plugin->getEventTypes()->getAllEventTypes())->firstWhere('sessionFieldLayoutId', $fieldLayout->id);

            if ($eventType) {
                $fieldLayout->provider = $eventType;

                return $fieldLayout;
            }
        }

        try {
            if ($this->getOwner() === null) {
                return parent::getFieldLayout();
            }

            return $this->getOwner()->getType()->getSessionFieldLayout();
        } catch (InvalidConfigException) {
            // The event type was probably deleted
            return null;
        }
    }

    public function setPrimaryOwner(?ElementInterface $owner): void
    {
        if (!$owner instanceof Event) {
            throw new InvalidArgumentException('Event sessions can only be assigned to events.');
        }

        if ($owner->siteId) {
            $this->siteId = $owner->siteId;
        }

        $this->fieldLayoutId = $owner->getType()->sessionFieldLayoutId;

        $this->traitSetPrimaryOwner($owner);
    }

    public function setOwner(?ElementInterface $owner): void
    {
        if (!$owner instanceof Event) {
            throw new InvalidArgumentException('Event sessions can only be assigned to events.');
        }

        if ($owner->siteId) {
            $this->siteId = $owner->siteId;
        }

        $this->fieldLayoutId = $owner->getType()->sessionFieldLayoutId;

        $this->traitSetOwner($owner);
    }

    public function getPrimaryOwner(): ?Event
    {
        // TODO remove implementation when `NestedElementTrait::getOwner()` is updated
        if (!isset($this->_primaryOwner)) {
            $primaryOwnerId = $this->getPrimaryOwnerId();

            if (!$primaryOwnerId) {
                return null;
            }

            $this->_primaryOwner = OwnerEvents::get($this, $primaryOwnerId) ?? false;

            if (!$this->_primaryOwner) {
                throw new InvalidConfigException("Invalid owner ID: $primaryOwnerId");
            }
        }

        /** @phpstan-ignore-next-line */
        return $this->_primaryOwner ?: null;
    }

    public function getOwner(): ?Event
    {
        // TODO remove implementation when `NestedElementTrait::getOwner()` is updated
        if (!isset($this->_owner)) {
            $ownerId = $this->getOwnerId();

            if (!$ownerId) {
                return null;
            }

            // If ownerId and primaryOwnerId are the same, return the primary owner
            if ($ownerId === $this->getPrimaryOwnerId()) {
                return $this->getPrimaryOwner();
            }

            $this->_owner = OwnerEvents::get($this, $ownerId) ?? false;

            if (!$this->_owner) {
                throw new InvalidConfigException("Invalid owner ID: $ownerId");
            }
        }

        return $this->_owner ?: null;
    }

    public function getEvent(): ?Event
    {
        return $this->getOwner();
    }

    public function setEvent(Event $event): void
    {
        $this->setOwner($event);
    }

    public function getIcsUrl(): string
    {
        return UrlHelper::actionUrl('events/ics', ['sessionId' => $this->id, 'eventSite' => $this->getSite()->handle]);
    }

    public function getIcsEvent(): ?CalendarEvent
    {
        return Events::$plugin->getIcs()->getIcsEvent($this);
    }

    public function setEventSlug(?string $eventSlug): void
    {
        $this->_eventSlug = $eventSlug;
    }

    public function getEventSlug(): ?string
    {
        if ($this->_eventSlug === null) {
            $event = $this->getOwner();

            $this->_eventSlug = $event?->slug ?? null;
        }

        return $this->_eventSlug;
    }

    public function setEventTypeHandle(?string $eventTypeHandle): void
    {
        $this->_eventTypeHandle = $eventTypeHandle;
    }

    public function getEventTypeHandle(): ?string
    {
        if ($this->_eventTypeHandle === null) {
            $event = $this->getOwner();

            $this->_eventTypeHandle = $event ? ($event->getType()?->handle ?? null) : null;
        }

        return $this->_eventTypeHandle;
    }

    public function updateTitle(Event $event): void
    {
        try {
            $title = $this->renderTitle($event);
        } catch (Throwable $e) {
            // Don't fail the save. The format may use a removed field, or read through a value that's still empty.
            $title = $this->_hasTitleToKeep() ? $this->_lastTitle : $this->renderTitle($event, format: '{dateSummary}');

            // A new session is saved before anyone can fill it in, so only log ones that should have their values
            if (!$this->getIsUnpublishedDraft()) {
                $this->_logTitleFormatError($event->getType(), $e->getMessage());
            }
        }

        // Direct DB update, as this is `afterSave`
        Db::update(Table::ELEMENTS_SITES, ['title' => $title], ['elementId' => $this->id, 'siteId' => $this->siteId]);

        $this->title = $title;
        $this->_lastTitle = $title;
    }

    public function renderTitle(Event $event, ?string $formattingLocale = null, ?string $format = null): string
    {
        $title = '';

        // Ensure that we execute any code within the correct language
        LocaleHelper::switchAppLanguage($this->getSite()->language, $formattingLocale, function() use ($event, $format, &$title) {
            // Render dates in the system time zone rather than the saving user's preferred one (which Craft uses for CP
            // requests), so the stored title doesn't depend on who saved the session last.
            $formatter = Craft::$app->getFormatter();
            $appTimeZone = Craft::$app->getTimeZone();
            $formatterTimeZone = $formatter->timeZone;
            $systemTimeZone = TimeZones::system();

            try {
                Craft::$app->setTimeZone($systemTimeZone);
                $formatter->timeZone = $systemTimeZone;
                $title = Events::$plugin->getTemplates()->renderSandboxedObjectTemplate($format ?? $event->getType()->sessionTitleFormat, $this);
            } finally {
                Craft::$app->setTimeZone($appTimeZone);
                $formatter->timeZone = $formatterTimeZone;
            }
        });

        // The rendered format isn't validated, so keep it within the title column's length
        return mb_substr($title, 0, 255);
    }

    /**
     * Stores a title from `renderTitle()` without saving the session. If something else has stored a newer title since this
     * session was loaded, that one is kept. The session's caches still need to be cleared afterwards.
     *
     * @internal
     */
    public function replaceTitle(string $title): bool
    {
        if ($title === $this->title || !Db::update(Table::ELEMENTS_SITES, ['title' => $title], ['elementId' => $this->id, 'siteId' => $this->siteId, 'title' => $this->title], [], false)) {
            return false;
        }

        $this->title = $title;

        return true;
    }

    public function getTickets(): TicketCollection
    {
        if ($this->_tickets) {
            return $this->_tickets;
        }

        return $this->_tickets = Ticket::find()
            ->eventId($this->primaryOwnerId)
            ->sessionId($this->id)
            ->eventSiteId($this->siteId)
            ->collect();
    }

    public function getCapacityLimit(): ?int
    {
        return ($this->capacity === null || $this->capacity === '') ? null : (int)$this->capacity;
    }

    public function getPurchasedSeatsCount(): int
    {
        // Memoised and loaded for the whole query result, as availability checks ask for it per ticket.
        return Events::$plugin->getPurchasedTickets()->getMemoisedCount('sessionId', $this);
    }

    public function getRemainingSeatsCount(): ?int
    {
        $capacity = $this->getCapacityLimit();

        if ($capacity === null) {
            return null;
        }

        return max(0, $capacity - $this->getPurchasedSeatsCount());
    }

    public function getSidebarHtml(bool $static): string
    {
        $view = Craft::$app->getView();
        $containerId = 'events-session-pane';
        $id = $view->namespaceInputId($containerId);

        $view->registerAssetBundle(SessionEditAsset::class);

        $js = <<<JS
            (() => { new Craft.Events.SessionEdit('$id'); })();
        JS;

        $view->registerJs($js, $view::POS_END);

        $html = Html::tag('div', null, ['id' => $containerId, ...$this->_getSavedDateAttributes()]);

        if (!$static) {
            $html .= OwnerEvents::getLiveNoticeHtml($this);
        }

        if ($this->getIsRecurring()) {
            $occurrenceRange = $this->occurrenceRange ?? new OccurrenceRange();

            $html .= $occurrenceRange->getInputHtml($this);
        }

        $html .= parent::getSidebarHtml($static);

        return $html;
    }

    public function generateRecurringSessions(): void
    {
        // Don't generate recurring sessions if it isn't a recurring session
        if (!$this->frequency->isRecurring()) {
            return;
        }

        // Get the calculated dates to create new sessions for
        if ($dates = $this->_getRecurringSessionDates()) {
            // Generate a unique token that groups all sessions we're about to create together, so we can edit things in bulk later.
            $groupUid = StringHelper::UUID();

            foreach ($dates as $date) {
                // Create new elements, based off this main session
                Craft::$app->getElements()->duplicateElement($this, [
                    'startDate' => $date['startDate'],
                    'endDate' => $date['endDate'],
                    'groupUid' => $groupUid,

                    // Important to empty the frequency data, else we'll infinite loop
                    'frequency' => new frequencies\Once(),
                ]);
            }

            // Update the main session, to include a reference to `groupUid` to group with recurring sessions.
            Db::update('{{%events_sessions}}', ['groupUid' => $groupUid], ['id' => $this->id]);
        }
    }

    /**
     * Returns what this save does to the session's status switch for each site, indexed by site ID: the new status where the
     * switch changed, or `null` where it didn't. A session that's off overall shows every switch as off, whatever its sites'
     * own statuses are, so the two are compared together.
     *
     * @internal
     */
    public function getSiteStatusChanges(): array
    {
        // Turning a session off overall leaves its sites' own statuses alone
        if (!$this->enabled) {
            return [];
        }

        $dirtyAttributes = $this->getDirtyAttributes();
        $wasEnabled = !in_array('enabled', $dirtyAttributes, true);

        $storedStatuses = (new Query())
            ->select(['enabled', 'siteId'])
            ->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => $this->id])
            ->indexBy('siteId')
            ->column();

        $changes = [];

        foreach ($storedStatuses as $siteId => $storedStatus) {
            $status = $this->getEnabledForSite($siteId);

            if ($status === null) {
                // Not part of this save. Turning the session on overall brings the site's own status back, so leave it out.
                if ($wasEnabled) {
                    $changes[$siteId] = null;
                }

                continue;
            }

            // Craft saves the session's other sites after `afterSave()`, so only this site's stored status is already new
            $oldStatus = (bool)$storedStatus;

            if ($siteId === $this->siteId && in_array('enabledForSite', $dirtyAttributes, true)) {
                $oldStatus = !$status;
            }

            $changes[$siteId] = $status !== ($wasEnabled && $oldStatus) ? $status : null;
        }

        return $changes;
    }

    public function getDateSummary(): string
    {
        $parts = [];
        $formatter = Craft::$app->getFormatter();

        // All Day sessions show their dates only, and the last day when there's more than one
        if ($this->allDay && $this->startDate && $this->endDate) {
            $startDateDate = $formatter->asDate($this->startDate, Formatter::FORMAT_WIDTH_SHORT);
            $endDateDate = $formatter->asDate($this->endDate, Formatter::FORMAT_WIDTH_SHORT);

            if ($this->endDate <= $this->startDate || $startDateDate === $endDateDate) {
                return $startDateDate;
            }

            return implode(' ', [$startDateDate, '—', $endDateDate]);
        }

        if ($this->startDate && $this->endDate) {
            $startDateDate = $formatter->asDate($this->startDate, Formatter::FORMAT_WIDTH_SHORT);
            $startDateTime = $formatter->asTime($this->startDate, Formatter::FORMAT_WIDTH_SHORT);
            $endDateDate = $formatter->asDate($this->endDate, Formatter::FORMAT_WIDTH_SHORT);
            $endDateTime = $formatter->asTime($this->endDate, Formatter::FORMAT_WIDTH_SHORT);

            $combineTime = false;

            if ($startDateDate === $endDateDate) {
                // Same day, format the output accordingly
                $combineTime = true;
            } else {
                // Check if the second date is exactly midnight of the next day, in the time zone the dates are shown in
                $midnight = (clone $this->startDate)->setTimezone(new DateTimeZone($formatter->timeZone))->setTime(0, 0, 0)->modify('+1 day');

                if ($this->endDate == $midnight) {
                    // If the second date is midnight of the next day, format the output accordingly
                    $combineTime = true;
                }
            }

            $parts = [
                $startDateDate,
                $startDateTime,
                '—',
            ];

            if (!$combineTime) {
                $parts[] = $endDateDate;
            }

            $parts[] = $endDateTime;
        }

        return implode(' ', $parts);
    }

    public function getSupportedSites(): array
    {
        $owner = $this->getOwner();

        if (!$owner) {
            return [Craft::$app->getSites()->getPrimarySite()->id];
        }

        // Only the event's sites. The event type's Default Status applies to new events, and children follow their
        // event's status on each site, so they're created enabled on every site.
        return array_map(fn($site) => is_array($site) ? $site['siteId'] : $site, $owner->getSupportedSites());
    }

    public function getGqlTypeName(): string
    {
        $event = $this->getOwner();

        if (!$event) {
            return 'Session';
        }

        try {
            $eventType = $event->getType();
        } catch (Exception) {
            return 'Session';
        }

        return static::gqlTypeNameByContext($eventType);
    }

    public function setEagerLoadedElements(string $handle, array $elements, EagerLoadPlan $plan): void
    {
        if (in_array($handle, ['event', 'owner', 'primaryOwner'])) {
            $event = $elements[0] ?? null;

            if ($event instanceof Event) {
                if ($handle == 'primaryOwner') {
                    $this->setPrimaryOwner($event);
                } else {
                    $this->setOwner($event);
                }
            }
        } else {
            $this->traitSetEagerLoadedElements($handle, $elements, $plan);
        }
    }

    public function beforeValidate(): bool
    {
        // Generate a placeholder title, as it'll be added after save
        if (!$this->id || $this->getIsUnpublishedDraft()) {
            $this->title = Craft::t('app', 'New {type}', [
                'type' => static::lowerDisplayName(),
            ]);
        } elseif (!$this->trashed || !$this->title) {
            // Craft validates a trashed session to restore it, then indexes it without saving it, so it keeps its title
            $this->title = sprintf('%s %s', static::displayName(), $this->id);
        }

        return parent::beforeValidate();
    }

    public function afterValidate(): void
    {
        parent::afterValidate();

        // Once this session is fine, make sure the other occurrences it's about to change are too
        if (!$this->propagating && !$this->hasErrors() && $this->occurrenceRange && !$this->occurrenceRange->validateSessions($this)) {
            foreach ($this->occurrenceRange->getErrors() as $attribute => $errors) {
                foreach ($errors as $error) {
                    $this->addError("occurrenceRange.$attribute", $error);
                }
            }
        }
    }

    public function beforeSave(bool $isNew): bool
    {
        if ($this->occurrenceRange && !$this->occurrenceRange->validateForSession($this)) {
            foreach ($this->occurrenceRange->getErrors() as $attribute => $errors) {
                foreach ($errors as $error) {
                    $this->addError("occurrenceRange.$attribute", $error);
                }
            }

            return false;
        }

        if ($isNew && !$this->propagating && $this->duplicateOf instanceof self) {
            $this->_updateDuplicateGroup($this->duplicateOf);
        }

        // Set the field layout
        if ($event = $this->getOwner()) {
            $eventType = $event->getType();
            $this->fieldLayoutId = $eventType->sessionFieldLayoutId;
        }

        // Match Event capacity: posted empty string means auto (null)
        if ($this->capacity === '' || $this->capacity === false) {
            $this->capacity = null;
        }

        $this->_beforeResave();

        return parent::beforeSave($isNew);
    }

    public function afterSave(bool $isNew): void
    {
        $this->_afterResave();

        $ownerId = $this->getOwnerId();

        if (!$this->propagating) {
            if (!$isNew) {
                $record = SessionRecord::findOne($this->id);

                if (!$record) {
                    throw new Exception('Invalid session id: ' . $this->id);
                }
            } else {
                $record = new SessionRecord();
                $record->id = $this->id;
            }

            // Mark changed session columns as dirty, as Craft only tracks element attributes. An occurrence range copies
            // dirty attributes to the other sessions in the series.
            if (!$isNew) {
                $this->setDirtyAttributes($this->_getChangedRecordAttributes($record));
            }

            $this->_datesChanged = $this->_hasChangedDates($record);

            // Save the current ID for later, in this is a draft and there are recurring sessions that need updating
            $currentId = $this->id;

            // Special-case for editing recurring sessions, where we want to only update sessions for custom start/end dates.
            // The `OccurenceRange` class will take care of saving this session if it's within the range.
            $shouldSaveRecord = true;

            if ($this->occurrenceRange && $this->occurrenceRange->type === OccurrenceRange::TYPE_CUSTOM && $this->occurrenceRange->canUpdateSessions($this)) {
                $shouldSaveRecord = false;
            }

            if ($shouldSaveRecord) {
                $record->primaryOwnerId = $this->getPrimaryOwnerId();
                $record->startDate = $this->startDate;
                $record->endDate = $this->endDate;
                $record->allDay = $this->allDay;

                // Just in case the database column isn't there yet
                if ($record->hasAttribute('capacity')) {
                    $record->capacity = $this->capacity;
                }

                $record->groupUid = $this->groupUid;

                // We want to always have the same date as the element table, based on the logic for updating these in the element service i.e resaving
                $record->dateUpdated = $this->dateUpdated;
                $record->dateCreated = $this->dateCreated;

                $record->save(false);

                // Update the title, based on the start/end dates
                $this->updateTitle($this->getOwner());
            }

            $this->id = $record->id;

            if ($shouldSaveRecord && $ownerId && $this->saveOwnership) {
                if (!isset($this->sortOrder) && (!$isNew || $this->duplicateOf)) {
                    // figure out if we should proceed this way
                    // if we're dealing with an element that's being duplicated, and it has a draftId
                    // it means we're creating a draft of something
                    // if we're duplicating element via duplicate action - draftId would be empty
                    // Same as https://github.com/craftcms/cms/pull/14497/files
                    $elementId = null;

                    if ($this->duplicateOf) {
                        if ($this->draftId) {
                            $elementId = $this->duplicateOf->id;
                        }
                    } else {
                        // if we're not duplicating - use element's id
                        $elementId = $this->id;
                    }

                    if ($elementId) {
                        $this->sortOrder = (new Query())
                            ->select('sortOrder')
                            ->from(Table::ELEMENTS_OWNERS)
                            ->where([
                                'elementId' => $elementId,
                                'ownerId' => $ownerId,
                            ])
                            ->scalar() ?: null;
                    }
                }

                if (!isset($this->sortOrder)) {
                    $max = (new Query())
                        ->from(['eo' => Table::ELEMENTS_OWNERS])
                        ->innerJoin(['s' => '{{%events_sessions}}'], '[[s.id]] = [[eo.elementId]]')
                        ->where([
                            'eo.ownerId' => $ownerId,
                        ])
                        ->max('[[eo.sortOrder]]');
                    $this->sortOrder = $max ? $max + 1 : 1;
                }

                // Craft can move an existing session draft to a new owner before saving it.
                Db::upsert(Table::ELEMENTS_OWNERS, [
                    'elementId' => $this->id,
                    'ownerId' => $ownerId,
                    'sortOrder' => $this->sortOrder,
                ], ['sortOrder' => $this->sortOrder]);

                // Shared session drafts must also be loadable through their primary owner during propagation.
                if ($this->getPrimaryOwnerId() !== $ownerId) {
                    Db::upsert(Table::ELEMENTS_OWNERS, [
                        'elementId' => $this->id,
                        'ownerId' => $this->getPrimaryOwnerId(),
                        'sortOrder' => $this->sortOrder,
                    ], false);
                }
            }
        } elseif ($owner = $this->getOwner()) {
            $this->_datesChanged = $this->propagatingFrom instanceof self && $this->propagatingFrom->_datesChanged;

            // Each of the session's other sites needs its own title, rendered with the event as it is on that site. Craft can
            // pass the saved site's event, and the live event doesn't have a draft's title while the draft is being applied.
            $source = $this->propagatingFrom instanceof self ? $this->propagatingFrom->getOwner() : null;
            $eventId = $source?->applyingDraft ? $source->id : $owner->id;
            $event = $owner;

            if ($eventId !== $owner->id || $owner->siteId !== $this->siteId) {
                $event = Craft::$app->getElements()->getElementById($eventId, Event::class, $this->siteId, ['trashed' => null]) ?? $owner;
            }

            // The format reads the event from the session, so only swap it while rendering
            $this->traitSetOwner($event);
            $this->updateTitle($event);
            $this->traitSetOwner($owner);
        }

        parent::afterSave($isNew);

        // When we've saved a brand-new session for the first time, we want to generate any recurring sessions as new elements.
        if (!$this->propagating) {
            if ($this->getIsFresh() && !$this->getIsDraft()) {
                $this->generateRecurringSessions();
            }

            // Check if we should update any other recurring sessions
            TicketDescriptions::syncTogether(fn() => $this->occurrenceRange?->updateSessions($this));

            // The title is still the placeholder from validation when a custom range is left to save this session, and it
            // might not be within the range. Use the title for the dates it now has.
            if (!$shouldSaveRecord) {
                $session = self::find()
                    ->id($this->id)
                    ->ownerId($ownerId)
                    ->siteId($this->siteId)
                    ->status(null)
                    ->drafts(null)
                    ->provisionalDrafts(null)
                    ->one();

                if ($session) {
                    $session->updateTitle($this->getOwner());
                    $this->title = $session->title;
                }
            }

            // Ticket titles include the session's title, which Commerce stores as the ticket's description
            if (!$isNew && !$this->getIsDraft() && !$this->getIsRevision()) {
                $this->_syncTicketDescriptions = true;
            }
        }
    }

    /**
     * Checks that the session can be deleted on its own, adding an error if not. Purchased tickets keep their session
     * and ticket, so a session with any can only go with its event.
     */
    public function validatePurchasedTickets(): bool
    {
        $count = Events::$plugin->getPurchasedTickets()->getPurchasedTicketElementCountForSession($this->id);

        if ($count) {
            $this->addError('id', Craft::t('events', 'Couldn’t delete “{title}”, as it has {count, plural, =1{# purchased ticket} other{# purchased tickets}}.', [
                'title' => (string)$this,
                'count' => $count,
            ]));

            return false;
        }

        return true;
    }

    public function beforeDelete(): bool
    {
        // Craft sets `deletedWithOwner` when it deletes an event's sessions along with the event.
        if (!$this->deletedWithOwner && $this->id && !$this->validatePurchasedTickets()) {
            return false;
        }

        if (!parent::beforeDelete()) {
            return false;
        }

        Db::update('{{%events_tickets}}', ['deletedWithSession' => true], ['sessionId' => $this->id]);

        return true;
    }

    public function afterRestore(): void
    {
        $this->deletedWithEvent = false;
        Db::update('{{%events_sessions}}', ['deletedWithEvent' => false], ['id' => $this->id]);

        parent::afterRestore();
    }

    public function afterPropagate(bool $isNew): void
    {
        parent::afterPropagate($isNew);

        // Tickets read the session on the current site, so wait until a save made on another site has reached it
        if ($this->_syncTicketDescriptions) {
            $this->_syncTicketDescriptions = false;
            TicketDescriptions::sync(['sessionId' => $this->id, 'siteId' => $this->siteId]);
        }
    }


    // Private Methods
    // =========================================================================

    /**
     * Whether saving this session can generate its recurring occurrences: it's new, or an unpublished draft about to be
     * applied. Occurrences are generated for disabled sessions too.
     */
    private function _generatesOccurrences(): bool
    {
        return $this->frequency->isRecurring() && (!$this->id || $this->getIsUnpublishedDraft());
    }

    private function _getSavedDateAttributes(): array
    {
        // When a save is refused, the session's own page is shown again with the posted dates. The editor's script counts
        // changes from the saved ones, so give it any that differ, in the time zone the form shows.
        $savedDates = SessionRecord::find()
            ->select(['startDate', 'endDate'])
            ->where(['id' => $this->id])
            ->asArray()
            ->one();

        $timeZone = new DateTimeZone(Craft::$app->getTimeZone());
        $attributes = [];

        // The form doesn't show seconds
        $format = fn(?DateTime $date): string => $date ? (clone $date)->setTimezone($timeZone)->format('Y-m-d\TH:i') : '';

        foreach (['startDate' => 'data-saved-start-date', 'endDate' => 'data-saved-end-date'] as $property => $attribute) {
            $savedDate = $format(DateTimeHelper::toDateTime($savedDates[$property] ?? null) ?: null);

            if ($format($this->$property) !== $savedDate) {
                $attributes[$attribute] = $savedDate;
            }
        }

        return $attributes;
    }

    private function _requestModelConfig(Model $model, array $config): array
    {
        $safeAttributes = array_flip($model->safeAttributes());

        return array_intersect_key(ComponentHelper::cleanseConfig($config), $safeAttributes);
    }

    private function _getChangedRecordAttributes(SessionRecord $record): array
    {
        $changed = [];

        if ((bool)$record->allDay !== $this->allDay) {
            $changed[] = 'allDay';
        }

        // Just in case the database column isn't there yet
        if ($record->hasAttribute('capacity')) {
            $capacity = $record->capacity === null ? null : (int)$record->capacity;

            if ($capacity !== $this->capacity) {
                $changed[] = 'capacity';
            }
        }

        return $changed;
    }

    private function _getRecurringSessionDates(): array
    {
        // Occurrences repeat the session's time of day in the system time zone, rather than the preferred time zone of
        // whoever saves it, which Craft uses for CP requests. Otherwise they drift by an hour or two whenever one of
        // the two time zones changes for daylight saving. A time zone chosen with the session's own picker wins.
        $timeZone = new DateTimeZone($this->_timeZone ?? TimeZones::system());
        $frequency = $this->frequency;

        // Weekly repeat days were picked against the start date as it was entered, which can fall on another day in
        // the time zone the series follows. Move them by the same number of days. With a chosen time zone, the date was
        // entered in the one the series follows, so the days are already right.
        $enteredDay = new DateTime($this->startDate->format('Y-m-d'), new DateTimeZone('UTC'));
        $day = new DateTime((clone $this->startDate)->setTimezone($timeZone)->format('Y-m-d'), new DateTimeZone('UTC'));
        $dayShift = (int)$enteredDay->diff($day)->format('%r%a');

        if ($dayShift && !$this->_timeZone && $frequency instanceof frequencies\Weekly) {
            $weekdays = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
            $frequency = clone $frequency;
            $frequency->repeatDays = array_values(array_unique(array_map(static function($repeatDay) use ($weekdays, $dayShift) {
                $index = array_search(strtolower((string)$repeatDay), $weekdays, true);

                return $index === false ? $repeatDay : $weekdays[(($index + $dayShift) % 7 + 7) % 7];
            }, $frequency->repeatDays)));
        }

        // The end date has no time zone picker of its own, so it's a date in the chosen time zone too
        if ($this->_timeZone && $frequency->repeatEnd->date) {
            $frequency = clone $frequency;
            $frequency->repeatEnd = clone $frequency->repeatEnd;
            $frequency->repeatEnd->date = new DateTime($frequency->repeatEnd->date->format('Y-m-d'), $timeZone);
        }

        // Generate from copies of the dates in that time zone, leaving the session's own dates as they are
        $startDate = $this->startDate;
        $endDate = $this->endDate;

        try {
            $this->startDate = (clone $startDate)->setTimezone($timeZone);
            $this->endDate = (clone $endDate)->setTimezone($timeZone);
            $dates = $frequency->getRecurringSessionDates($this);
        } finally {
            $this->startDate = $startDate;
            $this->endDate = $endDate;
        }

        if (count($dates) + 1 > Frequency::MAX_OCCURRENCES) {
            throw new OverflowException(Craft::t('events', 'Recurring sessions are limited to {count} total occurrences.', [
                'count' => Frequency::MAX_OCCURRENCES,
            ]));
        }

        return $dates;
    }

    private function _updateDuplicateGroup(self $source): void
    {
        // Generated occurrences are given their own group. Drafts and revisions stand in for an existing occurrence.
        if (!$this->groupUid || $this->groupUid !== $source->groupUid || !$this->getIsCanonical()) {
            return;
        }

        if ($this->getOwnerId() === $source->getOwnerId()) {
            // Saved as a new session, so bulk changes to the original's series must leave it alone
            $this->groupUid = null;
            $this->isRecurring = false;

            return;
        }

        $eventId = $this->getOwner()?->getCanonicalId();

        // Copied with its event, so keep the copies together as a series of their own. Sessions that were added in an
        // event's draft stay in their series when the draft is applied.
        if ($eventId !== $source->getOwner()?->getCanonicalId()) {
            $this->groupUid = self::$_duplicateGroupUids[$eventId][$source->groupUid] ??= StringHelper::UUID();
        }
    }

    /**
     * Returns whether a session whose title can't be rendered should keep the one it has. Its dates are the only change that
     * replaces it, as they're all that's left to make a title from.
     */
    private function _hasTitleToKeep(): bool
    {
        $placeholder = sprintf('%s %s', static::displayName(), $this->id);

        return !$this->isNewForSite && !$this->_datesChanged && !in_array(trim((string)$this->_lastTitle), ['', $placeholder], true);
    }

    private function _hasChangedDates(SessionRecord $record): bool
    {
        return $record->startDate !== Db::prepareDateForDb($this->startDate)
            || $record->endDate !== Db::prepareDateForDb($this->endDate)
            || (bool)$record->allDay !== (bool)$this->allDay;
    }

    private function _logTitleFormatError(EventType $eventType, string $reason): void
    {
        // Many sessions can be saved at once, so log each format once per request
        if (isset(self::$_failedTitleFormats[$eventType->id][$eventType->sessionTitleFormat])) {
            return;
        }

        self::$_failedTitleFormats[$eventType->id][$eventType->sessionTitleFormat] = true;

        Events::error("Couldn’t render the Session Title Format “{$eventType->sessionTitleFormat}” for the event type “{$eventType->name}”: {$reason}");
    }


    // Protected Methods
    // =========================================================================

    protected function cacheTags(): array
    {
        // An event's dates come from its sessions, and event queries filter and sort by them. Clear the same cached event
        // lists as saving the event does. Craft already clears anything cached for the event itself.
        try {
            $event = $this->getOwner();
        } catch (InvalidConfigException) {
            return [];
        }

        return $event ? [
            'element::' . Event::class . '::*',
            'element::' . Event::class . "::eventType:$event->typeId",
        ] : [];
    }

    protected function defineRules(): array
    {
        $rules = parent::defineRules();

        $rules[] = [['startDate', 'endDate'], 'required', 'on' => self::SCENARIO_LIVE];

        // A new recurring session generates its occurrences when it's first saved, even when disabled, so it needs its
        // dates and a valid frequency then.
        $rules[] = [['startDate', 'endDate'], 'required', 'on' => self::SCENARIO_DEFAULT, 'when' => fn() => $this->_generatesOccurrences()];
        $rules[] = [['startDate', 'endDate'], DateTimeValidator::class];
        $rules[] = [['capacity'], 'number', 'integerOnly' => true];
        $rules[] = [['capacity'], 'validateIntegerInput', 'skipOnEmpty' => false];

        $rules[] = [
            ['startDate'], function($attribute) {
                if ($this->startDate > $this->endDate) {
                    $this->addError('startDate', Craft::t('events', 'Start Date must be before End Date'));
                }
            },
        ];

        $rules[] = [
            ['endDate'], function($attribute) {
                if ($this->endDate < $this->startDate) {
                    $this->addError('endDate', Craft::t('events', 'End Date must be after Start Date'));
                }
            },
        ];

        $rules[] = [
            ['frequency'], function($model) {
                if (!$this->frequency->isRecurring()) {
                    return;
                }

                if (!$this->frequency->validate()) {
                    foreach ($this->frequency->getErrors() as $key => $errors) {
                        // Namespace (most) errors to their respective type
                        $errorKey = $key === 'type' ? "frequencyData.$key" : "frequencyData.{$this->frequency::id()}.$key";

                        foreach ($errors as $error) {
                            $this->addError($errorKey, $error);
                        }
                    }

                    return;
                }

                if (!$this->startDate || !$this->endDate || $this->hasErrors('startDate') || $this->hasErrors('endDate')) {
                    return;
                }

                try {
                    $this->_getRecurringSessionDates();
                } catch (OverflowException $e) {
                    $this->addError("frequencyData.{$this->frequency::id()}.repeatEnd", $e->getMessage());
                }
            }, 'on' => [self::SCENARIO_DEFAULT, self::SCENARIO_LIVE], 'when' => fn() => $this->getScenario() === self::SCENARIO_LIVE || $this->_generatesOccurrences(),
        ];

        $rules[] = [
            ['occurrenceRange'], function($model) {
                if ($this->occurrenceRange && !$this->occurrenceRange->validate()) {
                    foreach ($this->occurrenceRange->getErrors() as $key => $errors) {
                        foreach ($errors as $error) {
                            $this->addError("occurrenceRange.$key", $error);
                        }
                    }
                }
            }, 'on' => self::SCENARIO_LIVE,
        ];

        $rules[] = [['ownerId', 'primaryOwnerId', 'allDay', 'capacity'], 'safe'];

        return $rules;
    }

    protected function metaFieldsHtml(bool $static): string
    {
        $fields = [];

        $view = Craft::$app->getView();
        $isDeltaRegistrationActive = $view->getIsDeltaRegistrationActive();
        $view->setIsDeltaRegistrationActive(true);
        $view->registerDeltaName('capacity');
        $view->setIsDeltaRegistrationActive($isDeltaRegistrationActive);

        $capacity = $this->getIntegerForInput('capacity');
        $autoCapacity = $capacity === null || $capacity === '';

        $fields[] = Cp::textFieldHtml([
            'attribute' => 'session-capacity',
            'status' => $this->getAttributeStatus('capacity'),
            'label' => Craft::t('events', 'Capacity'),
            'instructions' => Craft::t('events', 'Optional shared capacity for this session across all ticket types. Leave as auto to use ticket type capacity only.'),
            'id' => 'session-capacity',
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

        $fields[] = parent::metaFieldsHtml($static);

        return implode("\n", $fields);
    }

    protected function attributeHtml(string $attribute): string
    {
        if ($attribute === 'startDate' || $attribute === 'endDate') {
            $value = $this->$attribute;
            $formatter = Craft::$app->getFormatter();

            return Html::tag('span', $formatter->asDatetime($value, Locale::LENGTH_SHORT));
        }

        return parent::attributeHtml($attribute);
    }

    protected function inlineAttributeInputHtml(string $attribute): string
    {
        if ($attribute === 'startDate') {
            return Cp::dateTimeFieldHtml([
                'name' => 'startDate',
                'value' => $this->startDate,
            ]);
        }

        if ($attribute === 'endDate') {
            return Cp::dateTimeFieldHtml([
                'name' => 'endDate',
                'value' => $this->endDate,
            ]);
        }

        return parent::inlineAttributeInputHtml($attribute);
    }

    protected function htmlAttributes(string $context): array
    {
        $attributes = [];

        if ($this->getIsRecurring()) {
            $attributes['data']['recurring'] = true;
        }

        return $attributes;
    }

    protected function destructiveActionMenuItems(): array
    {
        if (!$this->id || $this->getIsUnpublishedDraft() || !$this->getIsRecurring()) {
            return parent::destructiveActionMenuItems();
        }

        // Intentionally not calling parent::destructiveActionMenuItems() here,
        // because we want to override the core deletion UX.
        $items = [];

        $view = Craft::$app->getView();
        $deleteId = sprintf('action-delete-%s', mt_rand());

        $items[] = [
            'id' => $deleteId,
            'icon' => 'trash',
            'label' => Craft::t('app', 'Delete {type}', [
                'type' => static::lowerDisplayName(),
            ]),
        ];

        $view->registerAssetBundle(SessionIndexAsset::class);

        // A session with purchased tickets can't be deleted, so say so before anything is, as Craft's own delete does
        $purchasedCounts = Events::$plugin->getPurchasedTickets()->getPurchasedTicketElementCountsForSeries($this);
        $purchasedCount = $purchasedCounts[$this->id] ?? 0;

        $view->registerJsWithVars(fn($id, $sessionId, $siteId, $redirect, $occurrenceNotice, $seriesNotice) => <<<JS
            $('#' + $id).on('activate', () => {
                new Craft.Events.DeleteSessionModal($sessionId, {
                    siteId: $siteId,
                    redirect: $redirect,
                    occurrenceNotice: $occurrenceNotice,
                    seriesNotice: $seriesNotice,
                });
            });
        JS, [
            $view->namespaceInputId($deleteId),
            $this->id,
            $this->siteId,
            Craft::$app->getSecurity()->hashData(ElementHelper::postEditUrl($this)),
            $purchasedCount ? Craft::t('events', '{count, plural, =1{# purchased ticket is} other{# purchased tickets are}} for {sessions, plural, =1{this session} other{these sessions}}. A session with purchased tickets can only be deleted with its event.', [
                'count' => $purchasedCount,
                'sessions' => 1,
            ]) : null,
            $purchasedCounts ? Craft::t('events', '{count, plural, =1{# session in this series has purchased tickets, so it won’t be deleted.} other{# sessions in this series have purchased tickets, so they won’t be deleted.}}', [
                'count' => count($purchasedCounts),
            ]) : null,
        ]);

        return $items;
    }

    protected function cpEditUrl(): ?string
    {
        return UrlHelper::cpUrl('events/sessions/' . $this->id);
    }

    protected function ownerType(): ?string
    {
        return Event::class;
    }

}
