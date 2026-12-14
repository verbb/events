<?php
namespace verbb\events\gql\resolvers;

use verbb\events\elements\Event;
use verbb\events\helpers\Gql as GqlHelper;
use verbb\events\helpers\Table;

use Craft;
use craft\elements\db\ElementQuery;
use craft\elements\ElementCollection;
use craft\gql\base\ElementResolver;
use craft\helpers\Db;

use GraphQL\Type\Definition\ResolveInfo;

class EventResolver extends ElementResolver
{
    // Static Methods
    // =========================================================================

    public static function resolve(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): mixed
    {
        $events = parent::resolve($source, $arguments, $context, $resolveInfo);

        // An Events field resolves once for each element it's on, usually with few events, so each event loads its own
        if ($source !== null) {
            return $events;
        }

        // Load what was asked for across every event at once. Registering these as eager-loadable GraphQL fields would also
        // affect custom fields with the same handles on other elements.
        $handles = array_values(array_intersect(['sessions', 'ticketTypes', 'tickets'], array_keys($resolveInfo->getFieldSelection())));

        // Drafts and revisions can share their event's sessions and ticket types, so each still loads its own
        $canonical = collect($events)->filter(fn($event) => $event instanceof Event && $event->getIsCanonical())->values()->all();

        if ($handles && count($canonical) > 1) {
            Craft::$app->getElements()->eagerLoadElements(Event::class, $canonical, $handles);
        }

        return $events;
    }

    public static function prepareQuery(mixed $source, array $arguments, $fieldName = null): mixed
    {
        if ($source === null) {
            $query = Event::find();
        } else {
            $query = $source->$fieldName;
        }

        if (!$query instanceof ElementQuery) {
            return $query;
        }

        foreach ($arguments as $key => $value) {
            $query->$key($value);
        }

        $pairs = GqlHelper::extractAllowedEntitiesFromSchema();

        if (!GqlHelper::canQueryEvents()) {
            return ElementCollection::empty();
        }

        $query->andWhere(['in', 'typeId', array_values(Db::idsByUids('{{%events_event_types}}', $pairs['eventsEventTypes']))]);

        return $query;
    }
}
