<?php
namespace verbb\events\elements\deletionblockers;

use verbb\events\Events;

use Craft;
use craft\elements\deletionblockers\BaseDeletionBlocker;

/**
 * Stops sessions with purchased tickets being deleted from their edit page or a slideout, saying how many they have.
 * `Session::beforeDelete()` refuses the delete anyway, but Craft's deletion manager would only report that it failed.
 */
class PurchasedTicketsBlocker extends BaseDeletionBlocker
{
    // Properties
    // =========================================================================

    private int $count = 0;


    // Public Methods
    // =========================================================================

    public function init(): void
    {
        parent::init();

        $purchasedTickets = Events::$plugin->getPurchasedTickets();

        foreach ($this->elements as $session) {
            $this->count += $purchasedTickets->getPurchasedTicketElementCountForSession($session->id);
        }
    }

    public function isActive(): bool
    {
        return $this->count > 0;
    }

    public function getSummary(): string
    {
        return Craft::t('events', '{count, plural, =1{# purchased ticket is} other{# purchased tickets are}} for {sessions, plural, =1{this session} other{these sessions}}. A session with purchased tickets can only be deleted with its event.', [
            'count' => $this->count,
            'sessions' => $this->elements->count(),
        ]);
    }

    public function getActions(): array
    {
        return [];
    }
}
