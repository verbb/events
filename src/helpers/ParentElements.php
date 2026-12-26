<?php
namespace verbb\events\helpers;

use Craft;
use craft\base\ElementInterface;
use craft\elements\db\ElementQueryInterface;

/**
 * Shares the parent elements of a query's rows while that query populates them.
 *
 * Tickets and purchased tickets resolve their event, session, ticket type or ticket in `init()`, which used to run one
 * query per parent per row. Their queries now load each kind of parent once for the whole result and expose it here
 * only for the duration of `populate()`, so nothing outlives the query that loaded it and no later query can see stale
 * or mutated parents. Lookups use the same criteria as the services' `get*ById()` methods (current site, any status),
 * then other sites. The control panel and the queue use the primary site, where an event type might not be enabled.
 *
 * @internal
 */
class ParentElements
{
    // Static Methods
    // =========================================================================

    /**
     * Loads parents by ID for each element class, skipping any already supplied in `$known`. IDs that don't resolve
     * are recorded as `null`, so rows pointing at a missing parent don't each query for it again. Parents come from the
     * current site, except those with another site ID in `$siteIdsByClass` and those that aren't on the current site.
     */
    public static function load(array $idsByClass, array $known = [], array $siteIdsByClass = []): array
    {
        $parents = [];

        foreach ($idsByClass as $class => $ids) {
            $parents[$class] = $known[$class] ?? [];

            $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
            $missing = array_values(array_diff($ids, array_keys($parents[$class])));

            if (!$missing) {
                continue;
            }

            /* @var ElementInterface $class */
            $query = $class::find()
                ->id($missing)
                ->site(null)
                ->status(null)
                ->limit(null)
                ->indexBy(self::_indexBy($missing));

            // Match each parent on its own site in the one query, rather than running a query per site.
            if ($siteIds = array_intersect_key($siteIdsByClass[$class] ?? [], array_flip($missing))) {
                $idsBySite = [self::_currentSiteId() => array_values(array_diff($missing, array_keys($siteIds)))];

                foreach ($siteIds as $id => $siteId) {
                    $idsBySite[$siteId][] = $id;
                }

                $condition = ['or'];

                foreach ($idsBySite as $siteId => $siteParentIds) {
                    $condition[] = ['elements.id' => $siteParentIds, 'elements_sites.siteId' => $siteId];
                }

                $query->siteId(array_keys($idsBySite))->andWhere($condition);
            }

            $elements = $query->all();
            $elements += self::_getFromOtherSites($class, array_values(array_diff($missing, array_keys($elements))));

            foreach ($missing as $id) {
                $parents[$class][$id] = $elements[$id] ?? null;
            }

            self::_rememberMissing($class, array_keys($parents[$class], null, true));
        }

        return $parents;
    }

    /**
     * Forgets which parents are missing. `PurchasedTickets::clearCountCaches()` calls this whenever an Events element is
     * saved, deleted or restored, and before each queue job.
     */
    public static function clearMissing(): void
    {
        self::$_missing = [];
    }

    /**
     * Returns a parent that the current batch couldn't find, from the trash or another site. The first call looks them all
     * up. Returns `false` when the ID isn't one of them and the caller should look it up itself.
     */
    public static function getUnavailable(string $class, int $id): ElementInterface|false|null
    {
        $ids = array_keys(self::$_batch['parents'][$class] ?? [], null, true);

        if (!in_array($id, $ids, true)) {
            return false;
        }

        /* @var ElementInterface $class */
        self::$_batch['unavailable'][$class] ??= $class::find()
            ->id($ids)
            ->site('*')
            ->unique()
            ->status(null)
            ->trashed(null)
            ->limit(null)
            ->indexBy('id')
            ->all();

        return self::$_batch['unavailable'][$class][$id] ?? null;
    }

    /**
     * Runs a query's population with the given parents available to `get()`, restoring any outer batch afterwards.
     */
    public static function populate(array $parents, callable $populate): mixed
    {
        $previous = self::$_batch;

        self::$_batch = [
            'siteId' => self::_currentSiteId(),
            'parents' => $parents,
        ];

        try {
            return $populate();
        } finally {
            self::$_batch = $previous;
        }
    }

    /**
     * Returns a parent, from the batch if it's part of one.
     */
    public static function find(string $class, ?int $id): ?ElementInterface
    {
        if (!$id) {
            return null;
        }

        $parent = self::get($class, $id);

        if ($parent !== false) {
            return $parent;
        }

        /* @var ElementInterface $class */
        if (!$class::isLocalized() || !Craft::$app->getIsMultiSite()) {
            return $class::find()->id($id)->site(null)->status(null)->one();
        }

        return self::_findOnSites($class, [$id], [self::_currentSiteId(), ...Craft::$app->getSites()->getAllSiteIds()])->one();
    }

    /**
     * Returns the batched parent (or `null` when it's known to be missing), or `false` when the ID isn't part of a batch
     * for the current site and the caller should look it up itself.
     */
    public static function get(string $class, ?int $id): ElementInterface|false|null
    {
        if (!$id || self::$_batch === null || !array_key_exists($id, self::$_batch['parents'][$class] ?? [])) {
            return self::_isMissing($class, $id) ? null : false;
        }

        // A template switching sites mid-populate would expect parents from the new current site.
        if (self::$_batch['siteId'] !== self::_currentSiteId()) {
            return false;
        }

        return self::$_batch['parents'][$class][$id];
    }

    /**
     * Returns the parents that are on other sites, by ID. An event's sessions and ticket types are on the same sites as the
     * event, so taking the first site in order gives a ticket all of its parents from the same one.
     */
    private static function _getFromOtherSites(string $class, array $ids): array
    {
        /* @var ElementInterface $class */
        if (!$ids || !$class::isLocalized() || !Craft::$app->getIsMultiSite()) {
            return [];
        }

        return self::_findOnSites($class, $ids, Craft::$app->getSites()->getAllSiteIds())
            ->limit(null)
            ->indexBy(self::_indexBy($ids))
            ->all();
    }

    /**
     * Returns a query for parents in any status, each on the first of the given sites that it's on.
     */
    private static function _findOnSites(string $class, array $ids, array $siteIds): ElementQueryInterface
    {
        /* @var ElementInterface $class */
        return $class::find()
            ->id($ids)
            ->siteId(array_values(array_unique($siteIds)))
            ->unique()
            ->preferSites($siteIds)
            ->status(null);
    }

    /**
     * Indexes parents by the IDs they were looked up with. In a preview, Craft returns the draft or revision being previewed
     * for the canonical element's ID, and that has an ID of its own.
     */
    private static function _indexBy(array $ids): callable
    {
        $ids = array_flip($ids);

        return fn(ElementInterface $element) => isset($ids[$element->id]) ? $element->id : $element->getCanonicalId();
    }

    private static function _currentSiteId(): ?int
    {
        return Craft::$app->getSites()->getCurrentSite()?->id;
    }

    /**
     * Remembers parents that a batch couldn't find, as tickets are often read several times once they've loaded. Only the
     * IDs are kept, never an element, and nothing found inside a transaction, because it may still roll back (savepoint
     * rollbacks trigger no event).
     */
    private static function _rememberMissing(string $class, array $ids): void
    {
        if (Craft::$app->getDb()->getTransaction() === null) {
            foreach ($ids as $id) {
                self::$_missing[self::_currentSiteId()][$class][$id] = true;
            }
        }
    }

    private static function _isMissing(string $class, ?int $id): bool
    {
        // A parent that's being saved or restored is back before the event that clears these, but inside its transaction.
        return isset(self::$_missing[self::_currentSiteId()][$class][$id]) && Craft::$app->getDb()->getTransaction() === null;
    }


    // Properties
    // =========================================================================

    private static ?array $_batch = null;
    private static array $_missing = [];
}
