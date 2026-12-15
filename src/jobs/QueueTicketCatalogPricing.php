<?php
namespace verbb\events\jobs;

use verbb\events\Events;
use verbb\events\helpers\TicketPurchasableStoreSync;

use Craft;
use craft\queue\BaseJob;

use craft\commerce\Plugin as Commerce;

class QueueTicketCatalogPricing extends BaseJob
{
    // Constants
    // =========================================================================

    // How many times to wait for Commerce's update, five minutes apart (24 hours)
    public const MAX_ATTEMPTS = 288;


    // Properties
    // =========================================================================

    // Ticket IDs, by store ID
    public array $ticketIdsByStore = [];
    public int $attempt = 0;


    // Public Methods
    // =========================================================================

    public function execute($queue): void
    {
        $commerce = Commerce::getInstance();

        if (!$commerce) {
            Events::warning('Ticket catalog prices weren’t updated, because Craft Commerce isn’t enabled.');

            return;
        }

        // Commerce's catalog pricing tables may not match its code until its own update has run, so try again later
        if (Craft::$app->getPlugins()->isPluginUpdatePending($commerce)) {
            if ($this->attempt >= self::MAX_ATTEMPTS) {
                Events::warning('Ticket catalog prices weren’t updated, because Craft Commerce’s update hasn’t been run. Run `php craft up`, then re-save the ticket types with catalog pricing rules.');

                return;
            }

            Craft::$app->getQueue()->delay(300)->push(new self([
                'ticketIdsByStore' => $this->ticketIdsByStore,
                'attempt' => $this->attempt + 1,
            ]));

            return;
        }

        foreach ($this->ticketIdsByStore as $storeId => $ticketIds) {
            TicketPurchasableStoreSync::queueCatalogPricing($ticketIds, (int)$storeId);
        }
    }


    // Protected Methods
    // =========================================================================

    protected function defaultDescription(): ?string
    {
        return Craft::t('events', 'Updating ticket catalog prices');
    }
}
