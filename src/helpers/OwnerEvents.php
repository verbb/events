<?php
namespace verbb\events\helpers;

use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;

use Craft;
use craft\helpers\Html;

use WeakMap;

/**
 * Loads the events that own sessions and ticket types.
 *
 * Reading the event of one session in a query result usually means reading it for the rest, so events are loaded up to
 * 100 at a time, as Craft's `NestedElementTrait` does for the whole result. Each one is what `Elements::getElementById()`
 * would return, and elements with the same event share it.
 *
 * @internal
 */
class OwnerEvents
{
    // Static Methods
    // =========================================================================

    /**
     * Returns the event with the given ID on the element's site, or `null` if it doesn't exist there.
     */
    public static function get(Session|TicketType $element, int $ownerId): ?Event
    {
        self::$_events ??= new WeakMap();

        if ($event = self::$_events[$element][$ownerId] ?? null) {
            // The query may have run outside the template cache that this read is in
            Craft::$app->getElements()->collectCacheInfoForElement($event);
        } else {
            $event = self::_load($element, $ownerId);
        }

        // Only hand it over once, so an element that's given another owner and then this one again gets a fresh copy
        self::$_events[$element] = array_diff_key(self::$_events[$element] ?? [], [$ownerId => true]);

        return $event;
    }

    /**
     * Returns a notice for the sidebar of a session or ticket type that an event draft shares with the live event, as saving
     * one changes the live event. Its own copies, and ones added in the draft, wait for the draft.
     */
    public static function getLiveNoticeHtml(Session|TicketType $element): string
    {
        if (!self::isSharedWithDraft($element)) {
            return '';
        }

        $message = $element instanceof Session
            ? Craft::t('events', 'Saving this session changes the live event straight away.')
            : Craft::t('events', 'Saving this ticket type changes the live event straight away.');

        return Html::tag('p', Html::tag('span', null, ['class' => 'icon', 'aria-hidden' => true]) . Html::tag('span', $message), [
            'class' => ['notice', 'has-icon'],
        ]);
    }

    public static function isSharedWithDraft(Session|TicketType $element): bool
    {
        return !$element->getIsDraft() && $element->getPrimaryOwnerId() !== $element->getOwnerId() && $element->getOwner()?->getIsDraft();
    }

    private static function _load(Session|TicketType $element, int $ownerId): ?Event
    {
        $ownerIds = [$ownerId => true];
        $siblings = [];
        $result = $element->elementQueryResult ?? [];

        // A clone isn't in the result it was copied from, and is usually about to be changed, so it only loads its own
        if (in_array($element, $result, true)) {
            foreach ($result as $sibling) {
                if ($sibling->siteId !== $element->siteId || isset(self::$_events[$sibling])) {
                    continue;
                }

                $siblingOwnerIds = array_fill_keys(array_filter([$sibling->getOwnerId(), $sibling->getPrimaryOwnerId()]), true);

                // The rest wait until one of them is read. Craft only tags template caches with a query's IDs up to 100.
                if (count($ownerIds + $siblingOwnerIds) <= 100) {
                    $ownerIds += $siblingOwnerIds;
                    $siblings[] = [$sibling, $siblingOwnerIds];
                }
            }
        }

        $query = Event::find()
            ->id(array_keys($ownerIds))
            ->siteId($element->siteId)
            ->status(null)
            ->drafts(null)
            ->provisionalDrafts(null)
            ->revisions(null)
            ->trashed(null)
            ->asArray();
        $rows = $query->all();
        $query->asArray(false);
        $events = [];

        // Populate them one at a time, so they aren't each other's previous and next events. An event that's being
        // previewed can have a different ID from its row.
        foreach ($rows as $row) {
            $events[$row['id']] = $query->populate([$row])[0];
        }

        foreach ($siblings as [$sibling, $siblingOwnerIds]) {
            self::$_events[$sibling] = array_intersect_key($events, $siblingOwnerIds);
        }

        return $events[$ownerId] ?? null;
    }


    // Properties
    // =========================================================================

    private static ?WeakMap $_events = null;
}
