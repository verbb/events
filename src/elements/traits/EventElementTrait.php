<?php
namespace verbb\events\elements\traits;

use verbb\events\helpers\NestedElementPermissions;

use Craft;
use craft\elements\User;
use craft\helpers\DateTimeHelper;

trait EventElementTrait
{
    // Properties
    // =========================================================================

    private ?int $_resaveStarted = null;
    private bool $_keepsOwnerDate = false;


    // Private Methods
    // =========================================================================

    private function _canDeleteFromOwner(User $user): bool
    {
        // Taking it out of a draft, or discarding one that was never created, doesn't change the live event
        if (
            !NestedElementPermissions::requiresOwner() ||
            $this->getIsDraft() ||
            !$this->getIsCanonical() ||
            $this->getOwnerId() !== $this->getPrimaryOwnerId()
        ) {
            return true;
        }

        // Craft asks for permission to save it as well
        return Craft::$app->getElements()->canSaveCanonical($this, $user);
    }

    private function _beforeResave(): void
    {
        $this->_resaveStarted = $this->resaving ? DateTimeHelper::now()->getTimestamp() : null;

        // The same object can be resaved and then edited
        if ($this->_keepsOwnerDate) {
            $this->_keepsOwnerDate = false;
            $this->touchOwnersOnSave = true;
        }
    }

    private function _afterResave(): void
    {
        // Craft 5.12.0 to 5.12.8 give the event this element's Date Updated even when a resave has kept the old one, which
        // moves the event's date back. Craft then doesn't notice that an open draft is out of date, and applying it
        // overwrites newer changes to the live event. See https://github.com/craftcms/cms/pull/22016
        // A date from before this save started is one that was kept.
        if (
            $this->resaving &&
            !$this->propagating &&
            $this->_resaveStarted &&
            $this->dateUpdated?->getTimestamp() < $this->_resaveStarted &&
            property_exists($this, 'touchOwnersOnSave') &&
            $this->touchOwnersOnSave
        ) {
            $this->_keepsOwnerDate = true;
            $this->touchOwnersOnSave = false;
        }
    }
}
