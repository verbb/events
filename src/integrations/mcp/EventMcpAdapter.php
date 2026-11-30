<?php
namespace verbb\events\integrations\mcp;

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\helpers\ElementIndexPermissions;
use verbb\events\models\EventType;

use Craft;
use craft\base\ElementInterface;
use craft\elements\db\ElementQueryInterface;
use craft\elements\User;
use craft\helpers\DateTimeHelper;
use craft\mcp\elements\BaseElementAdapter;
use craft\mcp\ElementQueryCriteria;

use Mcp\Exception\ToolCallException;

/**
 * Exposes events through Craft’s `elements_*` MCP tools (Craft 5.12+).
 */
class EventMcpAdapter extends BaseElementAdapter
{
    // Static Methods
    // =========================================================================

    public static function handle(): string
    {
        return 'events';
    }

    public static function elementType(): string
    {
        return Event::class;
    }


    // Public Methods
    // =========================================================================

    public function listQuery(User $actor): ElementQueryInterface
    {
        $query = parent::listQuery($actor);

        // Limit the query itself to viewable event types and sites, so paging counts only what the user can see.
        ElementIndexPermissions::restrictQuery($query);

        return $query;
    }

    public function serialize(ElementInterface $element, ?array $fields = null, bool $summary = false): array
    {
        /* @var Event $element */
        return $this->elementSerializer->serialize($element, data: [
            'type' => Event::class,
            ...$element->toArray(['id', 'uid', 'siteId', 'title', 'slug', 'uri', 'enabled', 'typeId', 'postDate', 'expiryDate', 'startDate', 'endDate', 'capacity', 'dateCreated', 'dateUpdated']),
            'eventType' => $element->getType()->handle,
            'status' => $element->getStatus(),
            'url' => $element->getUrl(),
        ], fields: $fields);
    }

    public function fieldSchemaElement(?ElementInterface $element, array $context, User $actor): ElementInterface
    {
        if ($element === null && !isset($context['typeId']) && !isset($context['typeHandle'])) {
            throw new ToolCallException('Provide an event ID or UID, or provide context.typeId or context.typeHandle for a new event.');
        }

        return parent::fieldSchemaElement($element, $context, $actor);
    }


    // Protected Methods
    // =========================================================================

    protected function criteriaProperties(): array
    {
        return [
            'typeId' => [...ElementQueryCriteria::IntegerOrIntegersSchema, 'description' => 'Event type ID or IDs.'],
            'type' => [...ElementQueryCriteria::StringOrStringsSchema, 'description' => 'Event type handle or handles.'],
            'startDate' => ['type' => 'string', 'description' => 'Date criteria for the first session’s start, such as ">= 2026-01-01".'],
            'endDate' => ['type' => 'string', 'description' => 'Date criteria for the last session’s end, such as "< 2026-02-01".'],
        ];
    }

    protected function createAttributesSchema(): array
    {
        $schema = $this->_attributesSchema();
        $schema['properties'] = [
            'typeId' => ['type' => 'integer', 'description' => 'Event type ID. Provide this or typeHandle.'],
            'typeHandle' => ['type' => 'string', 'description' => 'Event type handle. Provide this or typeId.'],
            'siteId' => ['type' => 'integer', 'description' => 'Site ID. Defaults to the primary site, or the event type’s first site.'],
            ...$schema['properties'],
        ];

        unset($schema['properties']['updateTickets']);

        return $schema;
    }

    protected function updateAttributesSchema(): array
    {
        return $this->_attributesSchema();
    }

    protected function fieldSchemaContextSchema(): array
    {
        return [
            'type' => 'object',
            'description' => 'For a new event, provide typeId or typeHandle to select its event type’s field layout.',
            'properties' => [
                'typeId' => ['type' => 'integer', 'description' => 'Event type ID.'],
                'typeHandle' => ['type' => 'string', 'description' => 'Event type handle.'],
                'siteId' => ['type' => 'integer', 'description' => 'Site ID. Defaults to the primary site, or the event type’s first site.'],
            ],
            'additionalProperties' => false,
        ];
    }

    protected function notes(): array
    {
        $notes = [
            'Call events_event_types_list for the event type IDs and handles you can use.',
            'Sessions are separate elements. Use the events-sessions type to add, change or remove them.',
            'Saves go live immediately. Drafts and duplicates aren’t supported through MCP.',
        ];

        if (McpSupport::commerceAvailable()) {
            $notes[] = 'Tickets are generated from an event’s sessions and ticket types. After changing sessions, update the event with {"updateTickets": true} to queue ticket updates, as the control panel’s Apply ticket updates button does.';
        }

        return $notes;
    }

    protected function findQuery(): ElementQueryInterface
    {
        return Event::find()->status(null);
    }

    protected function newElement(array $context, User $actor): ElementInterface
    {
        $event = new Event();

        if ($context === []) {
            return $event;
        }

        $eventType = $this->_eventType($context['typeId'] ?? null, $context['typeHandle'] ?? null);
        $event->typeId = $eventType->id;
        $event->siteId = $context['siteId'] ?? $this->_defaultSiteId($eventType);
        $event->fieldLayoutId = $eventType->fieldLayoutId;

        return $event;
    }

    protected function populate(ElementInterface $element, array $attributes, array $fields, User $actor): void
    {
        /* @var Event $element */
        if ($element->id === null) {
            $eventType = $this->_eventType($attributes['typeId'] ?? null, $attributes['typeHandle'] ?? null);
            $attributes['typeId'] = $eventType->id;
            $attributes['siteId'] ??= $this->_defaultSiteId($eventType);
            $element->fieldLayoutId = $eventType->fieldLayoutId;
            unset($attributes['typeHandle']);
        }

        foreach (['postDate', 'expiryDate'] as $attribute) {
            if (isset($attributes[$attribute])) {
                $attributes[$attribute] = DateTimeHelper::toDateTime($attributes[$attribute]) ?: throw new ToolCallException("Invalid $attribute value.");
            }
        }

        if (!empty($attributes['updateTickets']) && !McpSupport::commerceAvailable()) {
            throw new ToolCallException('Ticket updates need Craft Commerce.');
        }

        parent::populate($element, $attributes, $fields, $actor);
    }


    // Private Methods
    // =========================================================================

    private function _attributesSchema(): array
    {
        $properties = [
            'title' => ['type' => 'string', 'description' => 'Event title.'],
            'slug' => ['type' => ['string', 'null'], 'description' => 'Event slug. Generated from the title when blank.'],
            'enabled' => ['type' => 'boolean', 'description' => 'Whether the event is enabled.'],
            'postDate' => ['type' => ['string', 'null'], 'description' => 'Post date in ISO 8601 format. Defaults to now for enabled events.'],
            'expiryDate' => ['type' => ['string', 'null'], 'description' => 'Expiry date in ISO 8601 format, or null for none.'],
            'capacity' => ['type' => ['integer', 'null'], 'minimum' => 0, 'description' => 'Seats available across the whole event, or null to use each session’s and ticket type’s capacity.'],
        ];

        if (McpSupport::commerceAvailable()) {
            $properties['updateTickets'] = ['type' => 'boolean', 'description' => 'Queue ticket updates after sessions or ticket types change.'];
        }

        return [
            'type' => 'object',
            'properties' => $properties,
            'additionalProperties' => false,
        ];
    }

    private function _eventType(?int $id, ?string $handle): EventType
    {
        if (($id === null) === ($handle === null)) {
            throw new ToolCallException('Provide exactly one of: typeId, typeHandle.');
        }

        $eventTypes = Events::$plugin->getEventTypes();
        $eventType = $id !== null ? $eventTypes->getEventTypeById($id) : $eventTypes->getEventTypeByHandle($handle);

        if (!$eventType) {
            throw new ToolCallException('No event type exists with the ' . ($id !== null ? "ID $id." : "handle “{$handle}”."));
        }

        return $eventType;
    }

    private function _defaultSiteId(EventType $eventType): int
    {
        $siteIds = array_map('intval', array_keys($eventType->getSiteSettings()));
        $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;

        if (!$siteIds) {
            throw new ToolCallException("The “{$eventType->handle}” event type isn’t enabled for any sites.");
        }

        return in_array($primarySiteId, $siteIds, true) ? $primarySiteId : $siteIds[0];
    }
}
