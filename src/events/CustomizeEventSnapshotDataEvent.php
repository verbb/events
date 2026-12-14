<?php
namespace verbb\events\events;

use verbb\events\elements\Event as EventElement;

use yii\base\Event;

class CustomizeEventSnapshotDataEvent extends Event
{
    // Properties
    // =========================================================================

    // Null when the ticket’s event no longer exists or is in the trash.
    public ?EventElement $event = null;
    public array $fieldData = [];
}
