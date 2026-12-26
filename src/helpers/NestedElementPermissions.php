<?php
namespace verbb\events\helpers;

use verbb\events\elements\Event;

use Craft;
use craft\base\NestedElementInterface;
use craft\elements\User;

use yii\base\InvalidConfigException;

class NestedElementPermissions
{
    // Static Methods
    // =========================================================================

    public static function requiresOwner(): bool
    {
        // From 5.12.8, Craft only saves or deletes a nested element for someone who can also save the live elements it
        // belongs to. It added this method with that rule. Earlier versions go by the nested element's own permissions.
        return method_exists(Craft::$app->getElements(), 'canSaveWithOwners');
    }

    public static function canChangeEvent(Event $event, User $user): bool
    {
        // Craft leaves drafts and revisions out of the rule. That includes a new event that hasn't been created yet.
        if (!self::requiresOwner() || $event->getIsDraft() || !$event->getIsCanonical()) {
            return true;
        }

        return Craft::$app->getElements()->canSaveCanonical($event, $user);
    }

    public static function canChangeOwners(NestedElementInterface $element, User $user): bool
    {
        if (!self::requiresOwner()) {
            return true;
        }

        try {
            $owner = $element->getOwner();

            if (!$owner instanceof Event || !self::canChangeEvent($owner, $user)) {
                return false;
            }

            // Any others are the same event, or drafts and revisions of it
            if ((!$owner->getIsDraft() && $owner->getIsCanonical()) || Craft::$app->getElements()->canSaveCanonical($owner, $user)) {
                return true;
            }

            // Loaded for a draft or revision, it can belong to the live event as well
            foreach ([$element->getPrimaryOwner(), ...$element->getOwners(['revisions' => false])] as $otherOwner) {
                if ($otherOwner instanceof Event && !self::canChangeEvent($otherOwner, $user)) {
                    return false;
                }
            }
        } catch (InvalidConfigException) {
            return false;
        }

        return true;
    }
}
