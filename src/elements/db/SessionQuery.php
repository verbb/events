<?php
namespace verbb\events\elements\db;

use verbb\events\elements\SessionCollection;
use verbb\events\helpers\EventQuery as EventQueryHelper;

use Craft;
use craft\base\ElementInterface;
use craft\db\Table;
use craft\elements\db\ElementQuery;
use craft\elements\db\NestedElementQueryInterface;
use craft\helpers\ArrayHelper;
use craft\helpers\Db;

use yii\base\InvalidArgumentException;
use yii\base\InvalidConfigException;
use yii\db\Connection;
use yii\db\Expression;

use verbb\events\elements\Event;

class SessionQuery extends ElementQuery implements NestedElementQueryInterface
{
    // Traits
    // =========================================================================

    use ElementIndexQueryTrait;


    // Properties
    // =========================================================================

    public mixed $hasEvent = null;
    public mixed $primaryOwnerId = null;
    public mixed $ownerId = null;
    public mixed $eventId = null;
    public mixed $typeId = null;
    public mixed $fieldId = null;
    public ?bool $allowOwnerDrafts = null;
    public ?bool $allowOwnerRevisions = null;
    public mixed $startDate = null;
    public mixed $endDate = null;
    public mixed $capacity = null;
    public ?bool $allDay = null;
    public mixed $groupUid = null;
    public ?bool $isRecurring = null;

    protected array $defaultOrderBy = ['events_sessions.dateCreated' => SORT_ASC, 'elements.id' => SORT_ASC];

    private ?ElementInterface $_owner = null;
    private ?array $_siteOwners = null;


    // Public Methods
    // =========================================================================

    public function __set($name, $value)
    {
        switch ($name) {
            case 'field':
                $this->field($value);

                break;
            case 'event':
                $this->event($value);

                break;
            case 'eventId':
                // Added due to the removal of the `$eventId` property
                $this->ownerId($value);

                break;
            case 'owner':
                $this->owner($value);

                break;
            case 'primaryOwner':
                $this->primaryOwner($value);

                break;
            default:
                parent::__set($name, $value);
        }
    }

    public function event(mixed $value): static
    {
        return $this->ownerId($value instanceof Event ? [$value->id] : $value);
    }

    public function owner(mixed $value): static
    {
        $this->_owner = null;

        if ($value instanceof ElementInterface) {
            $this->ownerId = [$value->id];
            $this->_owner = $value;
            $this->siteId = $value->siteId;
        } else {
            $this->ownerId = $value;
        }

        return $this;
    }

    public function primaryOwner(mixed $value): static
    {
        $this->_owner = null;

        if ($value instanceof ElementInterface) {
            $this->primaryOwnerId = [$value->id];
            $this->_owner = $value;
            $this->siteId = $value->siteId;
        } else {
            $this->primaryOwnerId = $value;
        }

        return $this;
    }

    public function eventId(mixed $value): static
    {
        return $this->ownerId($value);
    }

    // The ID of the event's type
    public function typeId(mixed $value): static
    {
        $this->typeId = $value;

        return $this;
    }

    public function primaryOwnerId(mixed $value): static
    {
        $this->primaryOwnerId = $value;
        $this->_owner = null;

        return $this;
    }

    public function ownerId(mixed $value): static
    {
        $this->ownerId = $value;
        $this->_owner = null;

        return $this;
    }

    public function field(mixed $value): static
    {
        // Sessions belong directly to events, never to a custom field.
        $this->fieldId = $value === null ? null : false;

        return $this;
    }

    public function fieldId(mixed $value): static
    {
        $this->fieldId = $value;

        return $this;
    }

    public function allowOwnerDrafts(?bool $value = true): static
    {
        $this->allowOwnerDrafts = $value;

        return $this;
    }

    public function allowOwnerRevisions(?bool $value = true): static
    {
        $this->allowOwnerRevisions = $value;

        return $this;
    }

    public function hasEvent(mixed $value): static
    {
        $this->hasEvent = $value;

        return $this;
    }

    public function startDate(mixed $value): static
    {
        $this->startDate = $value;

        return $this;
    }

    public function endDate(mixed $value): static
    {
        $this->endDate = $value;

        return $this;
    }

    public function groupUid(mixed $value): static
    {
        $this->groupUid = $value;

        return $this;
    }

    public function capacity(mixed $value): static
    {
        $this->capacity = $value;

        return $this;
    }

    public function allDay(?bool $value): static
    {
        $this->allDay = $value;

        return $this;
    }

    public function isRecurring(?bool $value): static
    {
        $this->isRecurring = $value;

        return $this;
    }

    public function collect(?Connection $db = null): SessionCollection
    {
        return SessionCollection::make(parent::collect($db));
    }

    public function createElement(array $row): ElementInterface
    {
        if ($owner = $this->_getOwnerForSite((int)($row['siteId'] ?? 0))) {
            $row['owner'] = $owner;

            if (($row['primaryOwnerId'] ?? null) == $owner->id) {
                $row['primaryOwner'] = $owner;
            }
        }

        return parent::createElement($row);
    }


    // Protected Methods
    // =========================================================================

    protected function beforePrepare(): bool
    {
        if (!parent::beforePrepare()) {
            return false;
        }

        if ($this->fieldId !== null) {
            return false;
        }

        try {
            $this->primaryOwnerId = $this->_normalizeOwnerId($this->primaryOwnerId);
        } catch (InvalidArgumentException) {
            throw new InvalidConfigException('Invalid primaryOwnerId param value');
        }

        try {
            $this->ownerId = $this->_normalizeOwnerId($this->ownerId);
        } catch (InvalidArgumentException) {
            throw new InvalidConfigException('Invalid ownerId param value');
        }

        // An empty list of owners matches nothing, as in Craft's nested element queries. The same goes for event types.
        if ($this->ownerId === [] || $this->primaryOwnerId === [] || $this->typeId === []) {
            return false;
        }

        $this->joinElementTable('events_sessions');

        $this->query->select([
            'events_sessions.id',
            'events_sessions.primaryOwnerId',
            'events_sessions.startDate',
            'events_sessions.endDate',
            'events_sessions.allDay',
            'events_sessions.groupUid',
            'events_elements_sites.slug as eventSlug',
            'events_event_types.handle as eventTypeHandle',
            'isRecurring' => new Expression('[[events_sessions]].[[groupUid]] IS NOT NULL'),
        ]);

        // Use a column check so sessions can still be queried while migrations are adding new columns.
        $hasCapacityColumn = Craft::$app->getDb()->columnExists('{{%events_sessions}}', 'capacity');

        if ($hasCapacityColumn) {
            $this->query->addSelect([
                'events_sessions.capacity',
            ]);
        } elseif (isset($this->capacity)) {
            return false;
        }

        // Join in the elements_owners table
        $ownersCondition = [
            'and',
            '[[elements_owners.elementId]] = [[elements.id]]',
            $this->ownerId && !$this->_isNegatedOwnerId($this->ownerId) ? ['elements_owners.ownerId' => $this->ownerId] : '[[elements_owners.ownerId]] = [[events_sessions.primaryOwnerId]]',
        ];

        $this->query
            ->addSelect([
                'elements_owners.ownerId',
                'elements_owners.sortOrder',
            ])
            ->innerJoin(['elements_owners' => Table::ELEMENTS_OWNERS], $ownersCondition);

        $this->subQuery->innerJoin(['elements_owners' => Table::ELEMENTS_OWNERS], $ownersCondition);

        if ($this->allowOwnerDrafts === false || $this->allowOwnerRevisions === false) {
            $this->subQuery->innerJoin(['session_owners' => Table::ELEMENTS], '[[session_owners.id]] = [[elements_owners.ownerId]]');

            if ($this->allowOwnerDrafts === false) {
                $this->subQuery->andWhere(['session_owners.draftId' => null]);
            }

            if ($this->allowOwnerRevisions === false) {
                $this->subQuery->andWhere(['session_owners.revisionId' => null]);
            }
        }

        // A negated owner matches by primary owner, like an unset owner, with the given owners excluded.
        if ($this->ownerId && $this->_isNegatedOwnerId($this->ownerId)) {
            $this->subQuery->andWhere($this->_ownerIdCondition('elements_owners.ownerId', $this->ownerId));
        }

        if ($this->primaryOwnerId) {
            $this->subQuery->andWhere($this->_ownerIdCondition('events_sessions.primaryOwnerId', $this->primaryOwnerId));
        }

        $this->query->leftJoin('{{%events_events}} events_events', '[[elements_owners.ownerId]] = [[events_events.id]]');
        $this->query->leftJoin('{{%events_event_types}} events_event_types', '[[events_events.typeId]] = [[events_event_types.id]]');
        $this->query->leftJoin(Table::ELEMENTS_SITES . ' events_elements_sites', '[[elements_owners.ownerId]] = [[events_elements_sites.elementId]] and [[events_elements_sites.siteId]] =  [[elements_sites.siteId]]');

        $this->subQuery->leftJoin('{{%events_events}} events_events', '[[elements_owners.ownerId]] = [[events_events.id]]');
        $this->subQuery->leftJoin('{{%events_event_types}} events_event_types', '[[events_events.typeId]] = [[events_event_types.id]]');

        if (isset($this->typeId)) {
            $this->subQuery->andWhere(Db::parseParam('events_events.typeId', $this->typeId));
        }

        if (isset($this->eventId)) {
            $this->subQuery->andWhere($this->_ownerIdCondition('events_sessions.primaryOwnerId', $this->eventId));
        }

        if (isset($this->startDate)) {
            $this->subQuery->andWhere(Db::parseDateParam('events_sessions.startDate', $this->startDate));
        }

        if (isset($this->endDate)) {
            $this->subQuery->andWhere(Db::parseDateParam('events_sessions.endDate', $this->endDate));
        }

        if (isset($this->capacity)) {
            $this->subQuery->andWhere(EventQueryHelper::parseNumberParam('events_sessions.capacity', $this->capacity));
        }

        if (isset($this->allDay)) {
            $this->subQuery->andWhere(Db::parseBooleanParam('events_sessions.allDay', $this->allDay, false));
        }

        if (isset($this->groupUid)) {
            $this->subQuery->andWhere(Db::parseParam('events_sessions.groupUid', $this->groupUid));
        }

        if (isset($this->isRecurring)) {
            $this->subQuery->andWhere($this->isRecurring ? ['not', ['events_sessions.groupUid' => null]] : ['events_sessions.groupUid' => null]);
        }

        $this->_applyHasEventParam();

        return true;
    }

    protected function afterPrepare(): bool
    {
        // `isRecurring` is only an alias in the main query, so sort by what it stands for. The subquery has to sort by it too,
        // as that's where the limit and offset pick the page.
        foreach ([$this->query, $this->subQuery] as $query) {
            if (!is_array($query->orderBy) || !isset($query->orderBy['isRecurring'])) {
                continue;
            }

            $orderBy = [];

            foreach ($query->orderBy as $column => $direction) {
                $orderBy[$column === 'isRecurring' ? '([[events_sessions.groupUid]] IS NOT NULL)' : $column] = $direction;
            }

            // Most sessions tie on this, so finish with a unique column to stop pages repeating or skipping any.
            $query->orderBy = $orderBy + ['elements.id' => $this->inReverse ? SORT_DESC : SORT_ASC];
        }

        return parent::afterPrepare();
    }

    protected function cacheTags(): array
    {
        $tags = [];

        if ($this->primaryOwnerId && !$this->_isNegatedOwnerId($this->primaryOwnerId)) {
            foreach ($this->primaryOwnerId as $ownerId) {
                $tags[] = "element::$ownerId";
            }
        }

        if ($this->ownerId && !$this->_isNegatedOwnerId($this->ownerId)) {
            foreach ($this->ownerId as $ownerId) {
                $tags[] = "element::$ownerId";
            }
        }

        return $tags;
    }


    // Private Methods
    // =========================================================================

    // Results take their site from their event, so when the query covers other sites, each needs the event from its own.
    private function _getOwnerForSite(int $siteId): ?ElementInterface
    {
        if (!$this->_owner || !$siteId || !$this->_owner->siteId || $siteId === (int)$this->_owner->siteId) {
            return $this->_owner;
        }

        if ($this->_siteOwners === null || $this->_siteOwners[0] !== $this->_owner) {
            $this->_siteOwners = [$this->_owner, []];
        }

        return ($this->_siteOwners[1][$siteId] ??= Craft::$app->getElements()->getElementById($this->_owner->id, Event::class, $siteId, ['trashed' => null]) ?? false) ?: null;
    }

    private function _normalizeOwnerId(mixed $value): ?array
    {
        if ($value === []) {
            return [];
        }

        if (empty($value)) {
            return null;
        }

        if (is_numeric($value)) {
            return [$value];
        }

        if ($negatedIds = $this->_getNegatedOwnerIds($value)) {
            return ['not', ...$negatedIds];
        }

        if (!is_array($value) || !ArrayHelper::isNumeric($value)) {
            throw new InvalidArgumentException();
        }

        return $value;
    }

    // Returns the IDs from a `'not 1'`, `'not 1, 2'` or `['not', 1, 2]` value, or null for any other value.
    private function _getNegatedOwnerIds(mixed $value): ?array
    {
        if (is_string($value) && preg_match('/^not\s+(.+)$/i', trim($value), $match)) {
            $value = ['not', ...array_map('trim', explode(',', $match[1]))];
        }

        if (!is_array($value) || !is_string($value[0] ?? null) || strtolower($value[0]) !== 'not') {
            return null;
        }

        $ids = array_values(array_slice($value, 1));

        return $ids && ArrayHelper::isNumeric($ids) ? $ids : null;
    }

    private function _isNegatedOwnerId(mixed $value): bool
    {
        return $this->_getNegatedOwnerIds($value) !== null;
    }

    private function _ownerIdCondition(string $column, mixed $value): array
    {
        if ($negatedIds = $this->_getNegatedOwnerIds($value)) {
            return ['not', [$column => $negatedIds]];
        }

        return [$column => $value];
    }

    private function _applyHasEventParam(): void
    {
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

        // Look for events on the sites this query is for, unless the criteria name their own
        $eventQuery->siteId ??= $this->siteId;
        $eventQuery->limit = null;
        $eventQuery->select(new Expression("CONCAT([[events_events.id]], ':', [[elements_sites.siteId]])"));

        // Correlate owner visibility to the child element's site as well as its event ID.
        $eventQuery->andWhere(['not', ['events_events.id' => null]]);

        $this->subQuery->andWhere([
            'in',
            new Expression("CONCAT([[events_sessions.primaryOwnerId]], ':', [[elements_sites.siteId]])"),
            $eventQuery,
        ]);
    }
}
