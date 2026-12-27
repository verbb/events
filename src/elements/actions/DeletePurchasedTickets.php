<?php
namespace verbb\events\elements\actions;

use craft\elements\actions\Delete;

class DeletePurchasedTickets extends Delete
{
    // Public Methods
    // =========================================================================

    public function setHardDelete(): void
    {
        parent::setHardDelete();

        // Our message is for moving them to the trash. Craft's own says when they're deleted permanently.
        $this->confirmationMessage = null;
    }
}
