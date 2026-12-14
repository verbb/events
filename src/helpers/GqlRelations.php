<?php
namespace verbb\events\helpers;

use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

use Craft;
use craft\base\ElementInterface;
use craft\elements\db\ElementQuery;
use craft\helpers\Db;

class GqlRelations
{
    // Static Methods
    // =========================================================================

    /**
     * Starts sharing visibility results for the GraphQL query that is about to execute. Relation fields check the
     * same events, sessions and ticket types for every returned row, so each distinct check runs once per query.
     * Results are keyed by everything the check's query depends on, and are never kept between queries.
     */
    public static function beginQuery(): void
    {
        self::$_memoize = true;
        self::$_results = [];
    }

    public static function endQuery(): void
    {
        self::$_memoize = false;
        self::$_results = [];
    }

    public static function visible(Event|Session|Ticket|TicketType|null $element): ?ElementInterface
    {
        if (!$element) {
            return null;
        }

        $siteIds = array_map(static fn($site) => $site->id, Gql::getAllowedSites());

        if ($element::isLocalized() && !in_array($element->siteId, $siteIds, true)) {
            return null;
        }

        $id = $element->id;

        // Only Craft's registered, token-authorized preview can stand in for a canonical element.
        if (Craft::$app->getElements()->getPlaceholderElement($element->getCanonicalId(), $element->siteId) === $element) {
            $id = $element->getCanonicalId();
        }

        $drafts = Gql::canQueryDrafts();
        $revisions = Gql::canQueryRevisions();
        $inactive = Gql::canQueryInactiveElements();

        $query = $element::find()
            ->id($id)
            ->siteId($element->siteId)
            ->drafts($drafts ? null : false)
            ->provisionalDrafts($drafts ? null : false)
            ->revisions($revisions ? null : false);

        if ($inactive) {
            $query->status(null);
        }

        // The memo key holds every value the visibility query below is built from.
        $key = [$element::class, $id, $element->siteId, $drafts, $revisions, $inactive];

        if ($element instanceof Event) {
            $typeIds = self::_eventTypeIds();
            $query->typeId($typeIds)->andWhere(['elements_sites.siteId' => $siteIds]);
            $key[] = $typeIds;
            $key[] = $siteIds;
        } else {
            $event = $element->getEvent();

            if (!self::visible($event)) {
                return null;
            }

            if ($element instanceof Session || $element instanceof TicketType) {
                // A shared nested element must be checked in the same owner context that will be returned.
                $query->ownerId($event->id);
                $key[] = $event->id;
            }

            if ($element instanceof Ticket && (!self::visible($element->getSession()) || !self::visible($element->getType()))) {
                return null;
            }
        }

        // Recheck already-loaded objects against this schema without changing trusted PHP getters.
        return self::_exists($query, $key) ? $element : null;
    }

    private static function _eventTypeIds(): array
    {
        $uids = Gql::extractAllowedEntitiesFromSchema()['eventsEventTypes'] ?? [];

        if (!self::$_memoize) {
            return array_values(Db::idsByUids('{{%events_event_types}}', $uids));
        }

        return self::$_results['typeIds:' . json_encode($uids)] ??= array_values(Db::idsByUids('{{%events_event_types}}', $uids));
    }

    private static function _exists(ElementQuery $query, array $key): bool
    {
        if (!self::$_memoize) {
            return $query->exists();
        }

        return self::$_results['exists:' . json_encode($key)] ??= $query->exists();
    }


    // Properties
    // =========================================================================

    private static bool $_memoize = false;
    private static array $_results = [];
}
