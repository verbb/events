<?php
namespace verbb\events\integrations\mcp;

use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\helpers\ElementIndexPermissions;

use Craft;
use craft\base\ElementInterface;
use craft\elements\db\ElementQueryInterface;
use craft\elements\User;
use craft\helpers\DateTimeHelper;
use craft\mcp\Authorization;
use craft\mcp\elements\BaseElementAdapter;
use craft\mcp\ElementQueryCriteria;

use Mcp\Exception\ToolCallException;

/**
 * Exposes event sessions through Craft’s `elements_*` MCP tools (Craft 5.12+).
 */
class SessionMcpAdapter extends BaseElementAdapter
{
    // Static Methods
    // =========================================================================

    public static function handle(): string
    {
        return 'events-sessions';
    }

    public static function elementType(): string
    {
        return Session::class;
    }


    // Public Methods
    // =========================================================================

    public function listQuery(User $actor): ElementQueryInterface
    {
        /* @var \verbb\events\elements\db\SessionQuery $query */
        $query = parent::listQuery($actor);

        // Sessions of event drafts and revisions are copies, so list only those of saved events.
        $query->allowOwnerDrafts(false)->allowOwnerRevisions(false);
        ElementIndexPermissions::restrictQuery($query);

        return $query;
    }

    public function serialize(ElementInterface $element, ?array $fields = null, bool $summary = false): array
    {
        /* @var Session $element */
        return $this->elementSerializer->serialize($element, data: [
            'type' => Session::class,
            ...$element->toArray(['id', 'uid', 'siteId', 'title', 'enabled', 'startDate', 'endDate', 'allDay', 'capacity', 'isRecurring', 'groupUid', 'sortOrder', 'dateCreated', 'dateUpdated']),
            'eventId' => $element->getPrimaryOwnerId(),
            'status' => $element->getStatus(),
        ], fields: $fields);
    }

    public function fieldSchemaElement(?ElementInterface $element, array $context, User $actor): ElementInterface
    {
        if ($element === null && !isset($context['eventId'])) {
            throw new ToolCallException('Provide a session ID or UID, or provide context.eventId for a new session.');
        }

        return parent::fieldSchemaElement($element, $context, $actor);
    }


    // Protected Methods
    // =========================================================================

    protected function criteriaProperties(): array
    {
        return [
            'eventId' => [...ElementQueryCriteria::IntegerOrIntegersSchema, 'description' => 'Event ID or IDs.'],
            'typeId' => [...ElementQueryCriteria::IntegerOrIntegersSchema, 'description' => 'Event type ID or IDs.'],
            'startDate' => ['type' => 'string', 'description' => 'Start date criteria, such as ">= 2026-01-01".'],
            'endDate' => ['type' => 'string', 'description' => 'End date criteria, such as "< 2026-02-01".'],
            'isRecurring' => ['type' => 'boolean', 'description' => 'Whether the session belongs to a recurring series.'],
        ];
    }

    protected function createAttributesSchema(): array
    {
        $schema = $this->_attributesSchema();
        $schema['properties'] = [
            'eventId' => ['type' => 'integer', 'description' => 'ID of the event the session belongs to.'],
            ...$schema['properties'],
        ];
        $schema['required'] = ['eventId', 'startDate', 'endDate'];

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
            'description' => 'For a new session, provide eventId to select its event type’s session field layout.',
            'properties' => [
                'eventId' => ['type' => 'integer', 'description' => 'Event ID.'],
            ],
            'additionalProperties' => false,
        ];
    }

    protected function notes(): array
    {
        $notes = [
            'Sessions are created and saved one at a time. Recurring sessions are set up in the control panel. Updating one session of a recurring series changes only that session.',
            'A session’s title comes from its event type’s session title format and its dates.',
        ];

        if (McpSupport::commerceAvailable()) {
            $notes[] = 'Adding or removing sessions doesn’t change an event’s tickets until ticket updates are applied. Update the event with {"updateTickets": true} afterwards.';
        }

        return $notes;
    }

    protected function findQuery(): ElementQueryInterface
    {
        return Session::find()->status(null);
    }

    protected function newElement(array $context, User $actor): ElementInterface
    {
        $session = new Session();

        if (isset($context['eventId'])) {
            $this->_setEvent($session, $this->_event($context['eventId'], $actor));
        }

        return $session;
    }

    protected function populate(ElementInterface $element, array $attributes, array $fields, User $actor): void
    {
        /* @var Session $element */
        if (isset($attributes['eventId'])) {
            $this->_setEvent($element, $this->_event($attributes['eventId'], $actor));
            unset($attributes['eventId']);
        }

        if ($element->id === null && !$element->getOwnerId()) {
            throw new ToolCallException('Provide eventId for a new session.');
        }

        foreach (['startDate', 'endDate'] as $attribute) {
            if (array_key_exists($attribute, $attributes)) {
                $attributes[$attribute] = DateTimeHelper::toDateTime($attributes[$attribute]) ?: throw new ToolCallException("Invalid $attribute value.");
            }
        }

        parent::populate($element, $attributes, $fields, $actor);
    }


    // Private Methods
    // =========================================================================

    private function _attributesSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'startDate' => ['type' => 'string', 'description' => 'Start date and time in ISO 8601 format.'],
                'endDate' => ['type' => 'string', 'description' => 'End date and time in ISO 8601 format.'],
                'allDay' => ['type' => 'boolean', 'description' => 'Whether the session lasts all day.'],
                'capacity' => ['type' => ['integer', 'null'], 'minimum' => 0, 'description' => 'Seats available in this session, or null for no session limit.'],
                'enabled' => ['type' => 'boolean', 'description' => 'Whether the session is enabled.'],
            ],
            'additionalProperties' => false,
        ];
    }

    private function _event(int $eventId, User $actor): Event
    {
        $event = Event::find()->id($eventId)->site('*')->preferSites([Craft::$app->getSites()->getPrimarySite()->id])->unique()->status(null)->one();

        // Report events the user can't view as missing, as Craft's own tools do.
        if (!$event || !Authorization::allows($actor, 'view', $event)) {
            throw new ToolCallException("Event $eventId not found.");
        }

        return $event;
    }

    private function _setEvent(Session $session, Event $event): void
    {
        if ($session->id !== null && $session->getPrimaryOwnerId() !== $event->id) {
            throw new ToolCallException('A session can’t be moved to another event.');
        }

        $session->setPrimaryOwner($event);
        $session->setOwner($event);
    }
}
