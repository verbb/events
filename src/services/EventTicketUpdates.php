<?php
namespace verbb\events\services;

use verbb\events\elements\Event;
use verbb\events\jobs\UpdateEventTickets;
use verbb\events\models\EventTicketUpdate;
use verbb\events\records\EventTicketUpdate as EventTicketUpdateRecord;

use Craft;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Queue;
use craft\helpers\UrlHelper;

use yii\base\Component;
use yii\queue\ExecEvent;

class EventTicketUpdates extends Component
{
    // Constants
    // =========================================================================

    // How long a queued or running update can go without any change before it's treated as abandoned.
    private const STALE_UPDATE_DURATION = 3600;


    // Public Methods
    // =========================================================================

    public function queueUpdate(Event $event): EventTicketUpdate
    {
        $activeUpdate = $this->getActiveUpdate((int)$event->id);

        if ($activeUpdate) {
            return $activeUpdate;
        }

        $record = new EventTicketUpdateRecord();
        $record->eventId = (int)$event->id;
        $record->status = EventTicketUpdate::STATUS_QUEUED;
        $record->progress = 0;
        $record->description = Craft::t('events', 'Queued ticket updates…');
        $record->save(false);

        $update = $this->_hydrate($record);

        Queue::push(new UpdateEventTickets([
            'eventId' => (int)$event->id,
            'updateId' => (int)$update->id,
        ]));

        return $update;
    }

    public function getUpdateById(int $id): ?EventTicketUpdate
    {
        $record = EventTicketUpdateRecord::findOne($id);

        return $record ? $this->_hydrate($record) : null;
    }

    public function getActiveUpdate(int $eventId): ?EventTicketUpdate
    {
        $record = EventTicketUpdateRecord::find()
            ->where([
                'eventId' => $eventId,
                'status' => [EventTicketUpdate::STATUS_QUEUED, EventTicketUpdate::STATUS_RUNNING],
            ])
            ->orderBy(['id' => SORT_DESC])
            ->one();

        if (!$record) {
            return null;
        }

        $update = $this->_hydrate($record);

        // A running job records its progress as it goes, so an update that hasn't changed for this long has lost its
        // job (removed from the queue, or left by an older release). Fail it so the event can be applied again,
        // instead of reusing it forever. If its job does run later, it still completes the update.
        $dateUpdated = DateTimeHelper::toDateTime($record->dateUpdated);

        if ($dateUpdated && $dateUpdated->getTimestamp() < time() - self::STALE_UPDATE_DURATION) {
            $this->markFailed($update, Craft::t('events', 'Ticket updates didn’t finish. Apply them again.'));

            return null;
        }

        return $update;
    }

    public function getLatestFailedUpdate(int $eventId): ?EventTicketUpdate
    {
        $record = EventTicketUpdateRecord::find()
            ->where([
                'eventId' => $eventId,
                'status' => EventTicketUpdate::STATUS_FAILED,
            ])
            ->orderBy(['id' => SORT_DESC])
            ->one();

        return $record ? $this->_hydrate($record) : null;
    }

    public function getEventStatusPayload(Event $event): array
    {
        $hasPendingChanges = $event->hasPendingTicketChanges();
        $activeUpdate = $this->getActiveUpdate((int)$event->id);

        if ($activeUpdate) {
            return array_merge($this->getStatusPayload($activeUpdate), [
                'state' => $activeUpdate->status,
                'hasPendingChanges' => $hasPendingChanges,
            ]);
        }

        if ($hasPendingChanges) {
            // A failure only explains the pending changes when no other update has run since.
            $latestUpdate = $this->_getLatestUpdate((int)$event->id);

            if ($latestUpdate?->status === EventTicketUpdate::STATUS_FAILED) {
                return array_merge($this->getStatusPayload($latestUpdate), [
                    'state' => EventTicketUpdate::STATUS_FAILED,
                    'hasPendingChanges' => true,
                ]);
            }

            return [
                'state' => 'pending',
                'hasPendingChanges' => true,
                'progress' => 0,
                'description' => null,
                'error' => null,
                'uid' => null,
            ];
        }

        return [
            'state' => EventTicketUpdate::STATUS_COMPLETE,
            'hasPendingChanges' => false,
            'progress' => 1,
            'description' => null,
            'error' => null,
            'uid' => null,
        ];
    }

    public function getStatusPayload(EventTicketUpdate $update): array
    {
        return [
            'uid' => $update->uid,
            'state' => $update->status,
            'progress' => $update->progress,
            'description' => $update->description,
            'error' => $update->error,
        ];
    }

    public function getStatusUrl(int $eventId): string
    {
        return UrlHelper::actionUrl('events/events/ticket-update-status', [
            'eventId' => $eventId,
        ]);
    }

    public function markRunning(EventTicketUpdate $update): void
    {
        Db::update('{{%events_ticket_updates}}', [
            'status' => EventTicketUpdate::STATUS_RUNNING,
            'progress' => max($update->progress, 0.05),
            'description' => Craft::t('events', 'Updating tickets…'),
            'dateUpdated' => Db::prepareDateForDb(new \DateTime()),
        ], ['id' => $update->id]);

        $update->status = EventTicketUpdate::STATUS_RUNNING;
    }

    public function updateProgress(EventTicketUpdate $update, float $progress, string $description): void
    {
        Db::update('{{%events_ticket_updates}}', [
            'progress' => $progress,
            'description' => $description,
            'dateUpdated' => Db::prepareDateForDb(new \DateTime()),
        ], ['id' => $update->id]);

        $update->progress = $progress;
        $update->description = $description;
    }

    public function markComplete(EventTicketUpdate $update): void
    {
        Db::update('{{%events_ticket_updates}}', [
            'status' => EventTicketUpdate::STATUS_COMPLETE,
            'progress' => 1,
            'description' => Craft::t('events', 'Ticket updates complete.'),
            'error' => null,
            'dateUpdated' => Db::prepareDateForDb(new \DateTime()),
        ], ['id' => $update->id]);

        $update->status = EventTicketUpdate::STATUS_COMPLETE;
        $update->progress = 1;
    }

    public function markFailed(EventTicketUpdate $update, string $error): void
    {
        Db::update('{{%events_ticket_updates}}', [
            'status' => EventTicketUpdate::STATUS_FAILED,
            'error' => $error,
            'dateUpdated' => Db::prepareDateForDb(new \DateTime()),
        ], ['id' => $update->id]);

        $update->status = EventTicketUpdate::STATUS_FAILED;
        $update->error = $error;
    }

    /**
     * Fails the update of a job that was killed, such as at its time limit or when it runs out of memory. The job can't do
     * that itself, and the event page would show the update as running until it's treated as abandoned.
     */
    public function onJobError(ExecEvent $event): void
    {
        if (!$event->job instanceof UpdateEventTickets || $event->retry) {
            return;
        }

        $update = $this->getUpdateById((int)$event->job->updateId);

        // An error inside the job has already failed the update, with its own message
        if ($update?->isActive()) {
            $this->markFailed($update, Craft::t('events', 'Ticket updates didn’t finish. Apply them again.'));
        }
    }


    // Private Methods
    // =========================================================================

    private function _getLatestUpdate(int $eventId): ?EventTicketUpdate
    {
        $record = EventTicketUpdateRecord::find()
            ->where(['eventId' => $eventId])
            ->orderBy(['id' => SORT_DESC])
            ->one();

        return $record ? $this->_hydrate($record) : null;
    }

    private function _hydrate(EventTicketUpdateRecord $record): EventTicketUpdate
    {
        return new EventTicketUpdate([
            'id' => (int)$record->id,
            'eventId' => (int)$record->eventId,
            'status' => $record->status,
            'progress' => (float)$record->progress,
            'description' => $record->description,
            'error' => $record->error,
            'uid' => $record->uid,
        ]);
    }
}
