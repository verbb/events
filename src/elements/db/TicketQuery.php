<?php
namespace verbb\events\elements\db;

use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;
use verbb\events\elements\TicketCollection;
use verbb\events\helpers\EventQuery as EventQueryHelper;
use verbb\events\helpers\ParentElements;
use verbb\events\helpers\TimeZones;

use Craft;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\errors\SiteNotFoundException;
use craft\helpers\ArrayHelper;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;

use yii\db\Connection;
use yii\db\Expression;

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\db\PurchasableQuery;

use DateTimeZone;

class TicketQuery extends PurchasableQuery
{
    // Traits
    // =========================================================================

    use ElementIndexQueryTrait;


    // Properties
    // =========================================================================

    public mixed $hasEvent = null;
    public mixed $ownerId = null;
    public mixed $eventId = null;

    /**
     * @var int|null The site to load each ticket's event, session and ticket type from, instead of the current one. For the
     * tickets of an event, session or ticket type that has been loaded from a site.
     * @internal
     */
    public ?int $eventSiteId = null;

    public mixed $sessionId = null;
    public ?bool $sessionEnded = null;
    public mixed $typeId = null;

    // Tickets follow their session, then their ticket type, as ordered on the event, with the ticket ID breaking ties.
    // As a default order, an explicit `orderBy`, `fixedOrder` or `inReverse` wins, and Craft orders the subquery that
    // applies `limit` and `offset` the same way. The owner joins are added in `beforePrepare()`.
    protected array $defaultOrderBy = [
        'sessionOwners.sortOrder' => SORT_ASC,
        'typeOwners.sortOrder' => SORT_ASC,
        'elements.id' => SORT_ASC,
    ];

    private ?array $_arrayRows = null;
    private ?array $_arrayParents = null;
    private ?int $_storeSiteId = null;
    private ?EventQuery $_eventQuery = null;


    // Public Methods
    // =========================================================================

    public function __set($name, $value)
    {
        switch ($name) {
            case 'event':
                $this->event($value);

                break;
            case 'session':
                $this->session($value);

                break;
            case 'type':
                $this->type($value);

                break;
            default:
                parent::__set($name, $value);
        }
    }

    public function event(mixed $value): static
    {
        if ($value instanceof Event) {
            $this->eventId = [$value->id];
        } else {
            $this->eventId = $value;
        }

        return $this;
    }

    public function eventId(mixed $value): static
    {
        $this->eventId = $value;

        return $this;
    }

    /**
     * @internal
     */
    public function eventSiteId(?int $value): static
    {
        $this->eventSiteId = $value;

        return $this;
    }

    public function session(mixed $value): static
    {
        if ($value instanceof Session) {
            $this->sessionId = [$value->id];
        } else {
            $this->sessionId = $value;
        }

        return $this;
    }

    public function sessionId(mixed $value): static
    {
        $this->sessionId = $value;

        return $this;
    }

    public function sessionEnded(?bool $value = true): static
    {
        $this->sessionEnded = $value;

        return $this;
    }

    public function type(mixed $value): static
    {
        if ($value instanceof TicketType) {
            $this->typeId = [$value->id];
        } else {
            $this->typeId = $value;
        }

        return $this;
    }

    public function typeId(mixed $value): static
    {
        $this->typeId = $value;

        return $this;
    }

    public function hasEvent(mixed $value): static
    {
        $this->hasEvent = $value;

        return $this;
    }

    public function collect(?Connection $db = null): TicketCollection
    {
        return TicketCollection::make(parent::collect($db));
    }

    public function prepare($builder): Query
    {
        // Tickets aren't localized, so Craft replaces `siteId` with the primary site and Commerce would load the primary
        // store's purchasable data and catalog prices. Keep the requested site's store instead, as orders on other stores
        // load their tickets for the order's site.
        $requestedSiteId = $this->siteId;
        $this->_storeSiteId = $this->_resolveStoreSiteId($requestedSiteId);

        $query = parent::prepare($builder);

        // Restore the requested site so running the query again resolves the same store.
        if ($this->_storeSiteId !== null) {
            $this->siteId = $requestedSiteId;
        }

        return $query;
    }

    public function populate($rows): array
    {
        $this->_arrayRows = $this->_arrayParents = null;

        if (!$rows) {
            return parent::populate($rows);
        }

        // Craft's eager loading fetches rows as arrays and then creates each ticket with `createElement()`, so keep the
        // rows for those calls to share one parent batch. Plain array queries never load parents.
        if ($this->asArray) {
            $this->_arrayRows = $rows;

            return parent::populate($rows);
        }

        // Each ticket resolves its event, session and type in `init()`, so load them once for all rows.
        return ParentElements::populate($this->_loadParents($rows), fn() => parent::populate($rows));
    }

    public function createElement(array $row): ElementInterface
    {
        // Tickets keep their primary site row, but take Commerce store data from the requested site's store.
        if ($this->_storeSiteId !== null) {
            $row['storeSiteId'] = $this->_storeSiteId;
        }

        if ($this->_arrayRows === null) {
            return parent::createElement($row);
        }

        $this->_arrayParents ??= $this->_loadParents($this->_arrayRows);

        return ParentElements::populate($this->_arrayParents, fn() => parent::createElement($row));
    }

    public function afterPopulate(array $elements): array
    {
        // `populate()` also calls this for array rows. Eager loading switches `asArray` off before its own final call, so
        // the parent batch ends with the elements it created.
        if (!$this->asArray) {
            $this->_arrayRows = $this->_arrayParents = null;
        }

        return parent::afterPopulate($elements);
    }


    // Protected Methods
    // =========================================================================

    protected function beforePrepare(): bool
    {
        // An empty list of IDs (for example from a query that matched nothing) matches nothing, as session and ticket type
        // owner params do.
        if ($this->eventId === [] || $this->sessionId === [] || $this->typeId === []) {
            return false;
        }

        $this->joinElementTable('events_tickets');

        $this->query->select([
            'events_tickets.id',
            'events_tickets.eventId',
            'events_tickets.sessionId',
            'events_tickets.typeId',
        ]);

        if ($this->eventId) {
            $this->subQuery->andWhere(Db::parseParam('events_tickets.eventId', $this->eventId));
        }

        if ($this->sessionId) {
            $this->subQuery->andWhere(Db::parseParam('events_tickets.sessionId', $this->sessionId));
        }

        if ($this->typeId) {
            $this->subQuery->andWhere(Db::parseParam('events_tickets.typeId', $this->typeId));
        }

        // Join the sessions and ticket types for the default order
        $this->_applySessionAndTypeJoins($this->query);
        $this->_applySessionAndTypeJoins($this->subQuery);

        $this->_applySessionEndedParam();
        $this->_applyHasEventParam();

        return parent::beforePrepare();
    }

    protected function afterPrepare(): bool
    {
        if (!parent::afterPrepare()) {
            return false;
        }

        // Commerce joins store data on the element's site, which is always the primary site for tickets. Point those
        // joins at the requested site's store, which also selects that store's purchasable row and catalog prices.
        if ($this->_storeSiteId !== null) {
            $this->_joinStoreForSite($this->query);
            $this->_joinStoreForSite($this->subQuery);
        }

        // A ticket's title is worked out when it loads and never stored, so sort by the copy Commerce keeps as its description.
        // A distinct query can only sort by a column it selects, and that isn't one.
        foreach ($this->query->distinct ? [] : [$this->query, $this->subQuery] as $query) {
            if (is_array($query->orderBy)) {
                $orderBy = [];

                foreach ($query->orderBy as $column => $dir) {
                    $orderBy[in_array($column, ['title', 'elements_sites.title'], true) ? 'commerce_purchasables.description' : $column] = $dir;
                }

                $query->orderBy = $orderBy;
            }
        }

        return true;
    }

    protected function cacheTags(): array
    {
        $tags = [];

        foreach ($this->_normalizeCacheTagIds($this->eventId) as $eventId) {
            $tags[] = "event:$eventId";
        }

        if ($this->ownerId) {
            foreach ($this->_normalizeCacheTagIds($this->ownerId) as $ownerId) {
                $tags[] = "event:$ownerId";
            }
        }

        return array_values(array_unique($tags));
    }

    // Private Methods
    // =========================================================================

    private function _loadParents(array $rows): array
    {
        $eventSiteIds = $this->_getOtherEventSiteIds(array_column($rows, 'eventId'));
        $ids = $siteIds = [];

        foreach ([Event::class => 'eventId', Session::class => 'sessionId', TicketType::class => 'typeId'] as $class => $column) {
            $ids[$class] = array_column($rows, $column);

            if (!$eventSiteIds) {
                continue;
            }

            // A ticket's session and ticket type are on the same sites as its event
            foreach ($rows as $row) {
                if (isset($row[$column], $eventSiteIds[$row['eventId'] ?? 0])) {
                    $siteIds[$class][$row[$column]] = $eventSiteIds[$row['eventId']];
                }
            }
        }

        return ParentElements::load($ids, [], $siteIds);
    }

    /**
     * Returns the site each event should be loaded from, for the ones that shouldn't come from the current site.
     *
     * With an event site ID they're all loaded from that site.
     *
     * When the `hasEvent` criteria name one site, events are loaded from it. With several, an event can be missing or
     * disabled on the current site and still be found through another one.
     */
    private function _getOtherEventSiteIds(array $eventIds): array
    {
        $sites = Craft::$app->getSites();
        $currentSiteId = $sites->getCurrentSite()->id;

        // Preparing the ticket query has already resolved the event query's site to one or more IDs
        $siteIds = array_values(array_unique(array_map('intval', (array)$this->_eventQuery?->siteId)));
        $eventIds = array_values(array_unique(array_filter($eventIds)));

        if ($this->eventSiteId) {
            return $this->eventSiteId === $currentSiteId ? [] : array_fill_keys($eventIds, $this->eventSiteId);
        }

        if (!$eventIds || !array_diff($siteIds, [$currentSiteId])) {
            return [];
        }

        if (count($siteIds) === 1) {
            return array_fill_keys($eventIds, $siteIds[0]);
        }

        // Run the criteria again for just these events, so that a site only counts where the event matches them. The site is
        // picked here, as Craft's `unique()` finds nothing on MySQL for criteria with a `search`.
        $matches = (clone $this->_eventQuery)
            ->select(new Expression("CONCAT([[events_events.id]], ':', [[elements_sites.siteId]])"))
            ->andWhere(['events_events.id' => $eventIds])
            ->siteId(array_values(array_unique([$currentSiteId, ...$siteIds])))
            ->unique(false)
            ->offset(null)
            ->indexBy(null)
            ->column();

        $matchedSiteIds = [];

        foreach ($matches as $match) {
            [$eventId, $siteId] = array_map('intval', explode(':', $match));
            $matchedSiteIds[$eventId][] = $siteId;
        }

        $eventSiteIds = [];

        // Criteria can name disabled sites by their IDs, so those come last rather than being left out
        $orderedSiteIds = [...$sites->getAllSiteIds(), ...$sites->getAllSiteIds(true)];

        foreach ($matchedSiteIds as $eventId => $eventMatches) {
            // An event that matches on the current site is still loaded from there, otherwise the first site in order
            if (!in_array($currentSiteId, $eventMatches, true)) {
                $eventSiteIds[$eventId] = current(array_intersect($orderedSiteIds, $eventMatches));
            }
        }

        return $eventSiteIds;
    }

    private function _resolveStoreSiteId(mixed $siteId): ?int
    {
        try {
            $sites = Craft::$app->getSites();

            if ($siteId === null || $siteId === '') {
                $siteId = $sites->getCurrentSite()->id;
            }

            if (is_array($siteId)) {
                if (count($siteId) !== 1) {
                    return null;
                }

                $siteId = reset($siteId);
            }

            if (!is_numeric($siteId)) {
                return null;
            }

            $primarySiteId = $sites->getPrimarySite()->id;
        } catch (SiteNotFoundException) {
            // Let Craft's own site handling abort the query.
            return null;
        }

        $siteId = (int)$siteId;

        if ($siteId === $primarySiteId) {
            return null;
        }

        // Only sites on a different store than the primary site's need different store data.
        $stores = Commerce::getInstance()->getStores();
        $storeId = $stores->getStoreBySiteId($siteId)?->id;

        if ($storeId === null || $storeId === $stores->getStoreBySiteId($primarySiteId)?->id) {
            return null;
        }

        return $siteId;
    }

    private function _joinStoreForSite(Query $query): void
    {
        foreach ($query->join ?? [] as $i => $join) {
            $table = $join[1] ?? null;
            $isSiteStores = is_array($table) ? isset($table['sitestores']) : str_ends_with((string)$table, ' sitestores');

            if ($isSiteStores) {
                $query->join[$i][2] = ['sitestores.siteId' => $this->_storeSiteId];
            }
        }
    }

    private function _applySessionEndedParam(): void
    {
        if ($this->sessionEnded === null) {
            return;
        }

        // Match when `Ticket::getIsAvailable()` treats a session as ended. All-day sessions last until the end of their
        // last day in the system time zone, whatever time their end date has.
        $now = DateTimeHelper::now();
        $today = DateTimeHelper::now(new DateTimeZone(TimeZones::system()))->setTime(0, 0);

        // Sessions without an end date haven't ended. They need their own check, as comparing with null matches nothing.
        $this->subQuery->andWhere($this->sessionEnded ? [
            'and',
            ['<', 'sessions.endDate', Db::prepareDateForDb($now)],
            [
                'or',
                ['sessions.allDay' => null],
                ['sessions.allDay' => false],
                ['<', 'sessions.endDate', Db::prepareDateForDb($today)],
            ],
        ] : [
            'or',
            ['sessions.endDate' => null],
            ['>=', 'sessions.endDate', Db::prepareDateForDb($now)],
            [
                'and',
                ['sessions.allDay' => true],
                ['>=', 'sessions.endDate', Db::prepareDateForDb($today)],
            ],
        ]);
    }

    private function _applyHasEventParam(): void
    {
        $this->_eventQuery = null;

        if (!isset($this->hasEvent)) {
            return;
        }

        if ($this->hasEvent instanceof EventQuery) {
            // Leave the caller's query as it was, so it can still be used to get the events
            $eventQuery = clone $this->hasEvent;
        } elseif (is_array($this->hasEvent)) {
            $eventQuery = Event::find();
            $eventQuery = Craft::configure($eventQuery, EventQueryHelper::getEventCriteria($this->hasEvent));
        } else {
            return;
        }

        // Tickets aren't localized, so they only have a primary site row. Match events by ID alone, on the event query's
        // own site, rather than on the ticket's.
        $eventQuery->limit = null;
        $eventQuery->select(['events_events.id']);
        $eventQuery->andWhere(['not', ['events_events.id' => null]]);

        $this->subQuery->andWhere(['in', 'events_tickets.eventId', $eventQuery]);

        // Kept to work out which site to load each ticket's event from
        $this->_eventQuery = $eventQuery;
    }

    private function _normalizeCacheTagIds(mixed $value): array
    {
        $ids = (array)$value;

        // Anything but a plain list of IDs, such as `['not', 1]`, can match other events, so leave it to Craft's tag for
        // all tickets. So can an ID of 0, which isn't used as a condition.
        return $value && ArrayHelper::isNumeric($ids) ? $ids : [];
    }

    private function _applySessionAndTypeJoins($query): void
    {
        // Join sessions pivot table.
        $query->leftJoin('{{%events_sessions}} sessions', '[[sessions.id]] = [[events_tickets.sessionId]]');

        // Correlate owners to this ticket's event (avoids invalid `IN ()` / `IN (NULL)` when no eventId criterion is set).
        $query->leftJoin(
            '{{%elements_owners}} sessionOwners',
            '[[sessionOwners.elementId]] = [[sessions.id]] AND [[sessionOwners.ownerId]] = [[events_tickets.eventId]]'
        );

        // Join ticket types pivot table.
        $query->leftJoin('{{%events_ticket_types}} types', '[[types.id]] = [[events_tickets.typeId]]');

        $query->leftJoin(
            '{{%elements_owners}} typeOwners',
            '[[typeOwners.elementId]] = [[types.id]] AND [[typeOwners.ownerId]] = [[events_tickets.eventId]]'
        );
    }
}
