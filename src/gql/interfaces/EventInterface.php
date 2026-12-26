<?php
namespace verbb\events\gql\interfaces;

use verbb\events\gql\resolvers\PurchasedTicketResolver;
use verbb\events\gql\types\generators\EventGenerator;
use verbb\events\helpers\Gql as GqlHelper;

use Craft;
use craft\gql\GqlEntityRegistry;
use craft\gql\interfaces\Element;
use craft\gql\TypeManager;
use craft\gql\types\DateTime;

use GraphQL\Type\Definition\InterfaceType;
use GraphQL\Type\Definition\Type;

class EventInterface extends Element
{
    // Static Methods
    // =========================================================================

    public static function getTypeGenerator(): string
    {
        return EventGenerator::class;
    }

    public static function getType($fields = null): Type
    {
        if ($type = GqlEntityRegistry::getEntity(self::getName())) {
            return $type;
        }

        $type = GqlEntityRegistry::createEntity(self::getName(), new InterfaceType([
            'name' => static::getName(),
            'fields' => self::class . '::getFieldDefinitions',
            'description' => 'This is the interface implemented by all events.',
            'resolveType' => self::class . '::resolveElementTypeName',
        ]));

        EventGenerator::generateTypes();

        return $type;
    }

    public static function getName(): string
    {
        return 'EventInterface';
    }

    public static function getFieldDefinitions(): array
    {
        $fields = [
            'url' => [
                'name' => 'url',
                'type' => Type::string(),
                'description' => 'The event’s full URL.',
            ],
            'sessions' => [
                'name' => 'sessions',
                'type' => Type::listOf(SessionInterface::getType()),
                'description' => 'The sessions associated with this event.',
            ],
            'ticketTypes' => [
                'name' => 'ticketTypes',
                'type' => Type::listOf(TicketTypeInterface::getType()),
                'description' => 'The ticket types associated with this event.',
            ],
            'tickets' => [
                'name' => 'tickets',
                'type' => Type::listOf(TicketInterface::getType()),
                'description' => 'The tickets associated with this event.',
            ],
            'eventTypeId' => [
                'name' => 'eventTypeId',
                'type' => Type::int(),
                'description' => 'The ID of the event type that contains the event.',
            ],
            'eventTypeHandle' => [
                'name' => 'eventTypeHandle',
                'type' => Type::string(),
                'description' => 'The handle of the event type that contains the event.',
            ],
            'startDate' => [
                'name' => 'startDate',
                'type' => DateTime::getType(),
                'description' => 'The first session‘s start date.',
            ],
            'endDate' => [
                'name' => 'endDate',
                'type' => DateTime::getType(),
                'description' => 'The last session‘s start date.',
            ],
            'allDay' => [
                'name' => 'allDay',
                'type' => Type::boolean(),
                'description' => 'Whether the event is an all-day event.',
                'deprecationReason' => 'Events don’t have an all-day setting. Use each session’s `allDay` instead. Always returns null.',
            ],
            'capacity' => [
                'name' => 'capacity',
                'type' => Type::int(),
                'description' => 'The event‘s capacity.',
            ],
        ];

        if (GqlHelper::canQueryPurchasedTickets()) {
            $fields['purchasedTickets'] = [
                'name' => 'purchasedTickets',
                'type' => Type::listOf(PurchasedTicketInterface::getType()),
                'resolve' => PurchasedTicketResolver::class . '::resolve',
                'description' => 'The purchased tickets associated with this event.',
            ];
        }

        return Craft::$app->getGql()->prepareFieldDefinitions(array_merge(parent::getFieldDefinitions(), $fields), self::getName());
    }
}
