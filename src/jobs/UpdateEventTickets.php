<?php
namespace verbb\events\jobs;

use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;
use verbb\events\Events;
use verbb\events\models\EventTicketUpdate;
use verbb\events\records\EventTicketUpdate as EventTicketUpdateRecord;

use Craft;
use craft\queue\BaseJob;

use Throwable;

class UpdateEventTickets extends BaseJob
{
    // Properties
    // =========================================================================

    public ?int $eventId = null;
    public ?int $updateId = null;


    // Public Methods
    // =========================================================================

    public function execute($queue): void
    {
        $service = Events::$plugin->getEventTicketUpdates();
        $update = $service->getUpdateById((int)$this->updateId);

        // A newer update for the event replaced this one (for example after this job was reported as stale), so leave
        // the work to its job rather than syncing the same tickets twice.
        if (!$update || $this->_isReplaced($update)) {
            return;
        }

        // The queue runs on the primary site, which the event's type might not be enabled for.
        $event = Event::find()->id((int)$this->eventId)->site('*')->unique()->status(null)->one();

        // The event was trashed or deleted before the job ran. Fail the update rather than leaving it queued, which would
        // stop any later apply from queueing a new job.
        if (!$event) {
            $service->markFailed($update, Craft::t('events', 'The event couldn’t be found when the ticket updates ran. Apply them again.'));

            Events::warning('Ticket update {updateId} for event {eventId} skipped, because the event could not be found.', [
                'updateId' => $update->id,
                'eventId' => $this->eventId,
            ]);

            return;
        }

        $parentIds = $this->_getParentIds($event);
        $service->markRunning($update);
        $this->setProgress($queue, 0.05, Craft::t('events', 'Preparing ticket updates…'));

        try {
            $lastPercent = null;

            $event->updateTickets(function(float $progress, string $description) use ($queue, $service, $update, &$lastPercent): void {
                // This runs for every ticket, and each write takes a queue lock, so only record whole percentages.
                $percent = round(100 * $progress);

                if ($percent === $lastPercent) {
                    return;
                }

                $lastPercent = $percent;

                $service->updateProgress($update, $progress, $description);
                $this->setProgress($queue, $progress, $description);
            });

            $service->markComplete($update);
            $this->setProgress($queue, 1, Craft::t('events', 'Ticket updates complete.'));
        } catch (Throwable $e) {
            $service->markFailed($update, $e->getMessage());

            Events::error('Ticket update failed for event {eventId}: {message}', [
                'eventId' => $this->eventId,
                'message' => $e->getMessage(),
            ], false);

            throw $e;
        }

        // An event saved while this ran was given this update, so with automatic updates on, its changes still need one.
        // Comparing the IDs, regardless of order, means an update is only followed by another after a real change.
        if (Events::$plugin->getSettings()->applyPendingTicketUpdates) {
            $event = Event::find()->id((int)$this->eventId)->site('*')->unique()->status(null)->one();

            if ($event && $this->_getParentIds($event) !== $parentIds) {
                $service->queueUpdate($event);
            }
        }
    }


    // Protected Methods
    // =========================================================================

    protected function defaultDescription(): ?string
    {
        // Craft also asks for this just before running the job, where an error would stop the rest of the queue. Events’
        // translations aren’t available while it’s disabled.
        return Events::$plugin ? Craft::t('events', 'Updating event tickets') : 'Updating event tickets';
    }


    // Private Methods
    // =========================================================================

    private function _isReplaced(EventTicketUpdate $update): bool
    {
        return EventTicketUpdateRecord::find()
            ->where(['eventId' => $update->eventId])
            ->andWhere(['>', 'id', $update->id])
            ->exists();
    }

    private function _getParentIds(Event $event): array
    {
        $ids = array_merge(
            Session::find()->eventId($event->id)->siteId($event->siteId)->ids(),
            TicketType::find()->eventId($event->id)->siteId($event->siteId)->ids(),
        );

        sort($ids);

        return $ids;
    }
}
