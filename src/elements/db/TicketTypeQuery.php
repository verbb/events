<?php
namespace verbb\events\elements\db;

use verbb\events\elements\Event;
use verbb\events\elements\TicketTypeCollection;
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

class TicketTypeQuery extends ElementQuery implements NestedElementQueryInterface
{
    // Traits
    // =========================================================================

    use ElementIndexQueryTrait;


    // Properties
    // =========================================================================

    public mixed $hasEvent = null;
    public mixed $primaryOwnerId = null;
    public mixed $typeId = null;
    public mixed $price = null;
    public mixed $capacity = null;
    public mixed $ownerId = null;
    public mixed $eventId = null;
    public mixed $fieldId = null;
    public ?bool $allowOwnerDrafts = null;
    public ?bool $allowOwnerRevisions = null;

    protected array $defaultOrderBy = ['elements_owners.sortOrder' => SORT_ASC, 'elements.id' => SORT_ASC];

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
        if ($value instanceof Event) {
            $this->ownerId = [$value->id];
        } else {
            $this->ownerId = $value;
        }

        return $this;
    }

    public function owner(mixed $value): static
    {
        if ($value instanceof ElementInterface) {
            $this->ownerId = [$value->id];
            $this->_owner = $value;
            $this->siteId = $value->siteId;
        } else {
            $this->ownerId = $value;
            $this->_owner = null;
        }

        return $this;
    }

    public function primaryOwner(mixed $value): static
    {
        if ($value instanceof ElementInterface) {
            $this->primaryOwnerId = [$value->id];
            $this->siteId = $value->siteId;
        } else {
            $this->primaryOwnerId = $value;
        }

        return $this;
    }

    public function price(mixed $value): static
    {
        $this->price = $value;

        return $this;
    }

    public function capacity(mixed $value): static
    {
        $this->capacity = $value;

        return $this;
    }

    public function eventId(mixed $value): static
    {
        $this->ownerId = $value;

        return $this;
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
        // Ticket types belong directly to events, never to a custom field.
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

    public function collect(?Connection $db = null): TicketTypeCollection
    {
        return TicketTypeCollection::make(parent::collect($db));
    }

    public function createElement(array $row): ElementInterface
    {
        if ($owner = $this->_getOwnerForSite((int)($row['siteId'] ?? 0))) {
            $row['owner'] = $owner;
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

        $this->joinElementTable('events_ticket_types');

        $this->query->select([
            'events_ticket_types.id',
            'events_ticket_types.primaryOwnerId',
            'events_ticket_types.price',
            'events_ticket_types.capacity',
            'events_ticket_types.availableFrom',
            'events_ticket_types.availableTo',
            'events_elements_sites.slug as eventSlug',
            'events_event_types.handle as eventTypeHandle',
        ]);

        // Use column checks, rather than PC `schemaVersion` checks for performance
        $db = Craft::$app->getDb();

        if ($db->columnExists('{{%events_ticket_types}}', 'minQty')) {
            $this->query->addSelect([
                'events_ticket_types.minQty',
            ]);
        }

        if ($db->columnExists('{{%events_ticket_types}}', 'maxQty')) {
            $this->query->addSelect([
                'events_ticket_types.maxQty',
            ]);
        }

        if ($db->columnExists('{{%events_ticket_types}}', 'promotable')) {
            $this->query->addSelect([
                'events_ticket_types.promotable',
            ]);
        }

        if ($db->columnExists('{{%events_ticket_types}}', 'seatsPerTicket')) {
            $this->query->addSelect([
                'events_ticket_types.seatsPerTicket',
            ]);
        }

        // Join in the elements_owners table
        $ownersCondition = [
            'and',
            '[[elements_owners.elementId]] = [[elements.id]]',
            $this->ownerId && !$this->_isNegatedOwnerId($this->ownerId) ? ['elements_owners.ownerId' => $this->ownerId] : '[[elements_owners.ownerId]] = [[events_ticket_types.primaryOwnerId]]',
        ];

        $this->query
            ->addSelect([
                'elements_owners.ownerId',
                'elements_owners.sortOrder',
            ])
            ->innerJoin(['elements_owners' => Table::ELEMENTS_OWNERS], $ownersCondition);

        $this->subQuery->innerJoin(['elements_owners' => Table::ELEMENTS_OWNERS], $ownersCondition);

        if ($this->allowOwnerDrafts === false || $this->allowOwnerRevisions === false) {
            $this->subQuery->innerJoin(['ticket_type_owners' => Table::ELEMENTS], '[[ticket_type_owners.id]] = [[elements_owners.ownerId]]');

            if ($this->allowOwnerDrafts === false) {
                $this->subQuery->andWhere(['ticket_type_owners.draftId' => null]);
            }

            if ($this->allowOwnerRevisions === false) {
                $this->subQuery->andWhere(['ticket_type_owners.revisionId' => null]);
            }
        }

        // A negated owner matches by primary owner, like an unset owner, with the given owners excluded.
        if ($this->ownerId && $this->_isNegatedOwnerId($this->ownerId)) {
            $this->subQuery->andWhere($this->_ownerIdCondition('elements_owners.ownerId', $this->ownerId));
        }

        if ($this->primaryOwnerId) {
            $this->subQuery->andWhere($this->_ownerIdCondition('events_ticket_types.primaryOwnerId', $this->primaryOwnerId));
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
            $this->subQuery->andWhere($this->_ownerIdCondition('events_ticket_types.primaryOwnerId', $this->eventId));
        }

        if (isset($this->price)) {
            $this->subQuery->andWhere(EventQueryHelper::parseNumberParam('events_ticket_types.price', $this->price));
        }

        if (isset($this->capacity)) {
            $this->subQuery->andWhere(EventQueryHelper::parseNumberParam('events_ticket_types.capacity', $this->capacity));
        }

        $this->_applyHasEventParam();

        return true;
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
            new Expression("CONCAT([[events_ticket_types.primaryOwnerId]], ':', [[elements_sites.siteId]])"),
            $eventQuery,
        ]);
    }
}
