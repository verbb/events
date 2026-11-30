<?php
namespace verbb\events\integrations\mcp;

use verbb\events\elements\TicketType;
use verbb\events\helpers\ElementIndexPermissions;

use craft\base\ElementInterface;
use craft\elements\db\ElementQueryInterface;
use craft\elements\User;
use craft\mcp\elements\BaseElementAdapter;
use craft\mcp\ElementQueryCriteria;

use stdClass;

use Mcp\Exception\ToolCallException;

/**
 * Exposes ticket types through Craft’s `elements_*` MCP tools for reading only (Craft 5.12+). Registered only
 * while Craft Commerce is enabled, as ticket prices come from Commerce.
 */
class TicketTypeMcpAdapter extends BaseElementAdapter
{
    // Static Methods
    // =========================================================================

    public static function handle(): string
    {
        return 'events-ticket-types';
    }

    public static function elementType(): string
    {
        return TicketType::class;
    }


    // Public Methods
    // =========================================================================

    public function listQuery(User $actor): ElementQueryInterface
    {
        /* @var \verbb\events\elements\db\TicketTypeQuery $query */
        $query = parent::listQuery($actor);
        ElementIndexPermissions::restrictQuery($query);

        return $query;
    }

    public function serialize(ElementInterface $element, ?array $fields = null, bool $summary = false): array
    {
        /* @var TicketType $element */
        return $this->elementSerializer->serialize($element, data: [
            'type' => TicketType::class,
            ...$element->toArray(['id', 'uid', 'siteId', 'title', 'enabled', 'capacity', 'seatsPerTicket', 'minQty', 'maxQty', 'availableFrom', 'availableTo', 'promotable', 'sortOrder', 'dateCreated', 'dateUpdated']),
            'eventId' => $element->getPrimaryOwnerId(),
            'price' => $element->getPrice(),
            'status' => $element->getStatus(),
        ], fields: $fields);
    }

    public function canDelete(User $actor, ElementInterface $element): bool
    {
        return false;
    }

    public function fieldSchemaElement(?ElementInterface $element, array $context, User $actor): ElementInterface
    {
        throw $this->_readOnly();
    }

    public function update(ElementInterface $element, array $attributes, array $fields, User $actor): array
    {
        throw $this->_readOnly();
    }

    public function prepareValidation(ElementInterface $element, array $attributes, array $fields, User $actor): void
    {
        throw $this->_readOnly();
    }


    // Protected Methods
    // =========================================================================

    protected function criteriaProperties(): array
    {
        return [
            'eventId' => [...ElementQueryCriteria::IntegerOrIntegersSchema, 'description' => 'Event ID or IDs.'],
            'typeId' => [...ElementQueryCriteria::IntegerOrIntegersSchema, 'description' => 'Event type ID or IDs.'],
        ];
    }

    protected function updateAttributesSchema(): array
    {
        // Required by Craft. Nothing is writable, and an empty object must still encode as `{}`.
        return [
            'type' => 'object',
            'properties' => new stdClass(),
            'additionalProperties' => false,
        ];
    }

    protected function notes(): array
    {
        return [
            'Ticket types are read-only through MCP. Create and edit them in the control panel.',
            'Use events_sales_summary for tickets sold and seats remaining.',
        ];
    }

    protected function findQuery(): ElementQueryInterface
    {
        return TicketType::find()->status(null);
    }


    // Private Methods
    // =========================================================================

    private function _readOnly(): ToolCallException
    {
        return new ToolCallException('Ticket types are read-only through MCP. Edit them in the control panel.');
    }
}
