<?php
namespace verbb\events\jobs;

use verbb\events\Events;
use verbb\events\helpers\TicketDescriptions;

use Craft;
use craft\db\Query;
use craft\helpers\Queue;
use craft\queue\BaseJob;

/**
 * Brings the names Commerce stores for an event type's tickets in line with its Ticket Title Format.
 */
class UpdateTicketDescriptions extends BaseJob
{
    // Constants
    // =========================================================================

    // How many tickets each job checks, so it stays well within the queue's time limit
    private const BATCH_SIZE = 500;


    // Properties
    // =========================================================================

    public ?int $eventTypeId = null;

    // The last ticket checked by the job before this one
    public int $lastTicketId = 0;


    // Public Methods
    // =========================================================================

    public function execute($queue): void
    {
        $ticketIds = (new Query())
            ->select(['tickets.id'])
            ->from(['tickets' => '{{%events_tickets}}'])
            ->innerJoin(['events' => '{{%events_events}}'], '[[events.id]] = [[tickets.eventId]]')
            ->where(['events.typeId' => $this->eventTypeId])
            ->andWhere(['>', 'tickets.id', $this->lastTicketId])
            ->orderBy(['tickets.id' => SORT_ASC])
            ->limit(self::BATCH_SIZE)
            ->column();

        if (!$ticketIds) {
            return;
        }

        // The same process can run many jobs, and may have loaded the event types before the format changed
        Events::$plugin->getEventTypes()->refreshEventTypes();

        TicketDescriptions::sync(['id' => $ticketIds]);

        if (count($ticketIds) === self::BATCH_SIZE) {
            Queue::push(new self([
                'eventTypeId' => $this->eventTypeId,
                'lastTicketId' => (int)end($ticketIds),
            ]));
        }
    }


    // Protected Methods
    // =========================================================================

    protected function defaultDescription(): ?string
    {
        // Craft also asks for this just before running the job, where an error would stop the rest of the queue. Events’
        // translations aren’t available while it’s disabled.
        return Events::$plugin ? Craft::t('events', 'Updating ticket names') : 'Updating ticket names';
    }
}
