<?php
namespace verbb\events\elements\conditions\events;

use craft\base\conditions\ConditionRuleInterface;
use craft\elements\conditions\ElementCondition;

class EventCondition extends ElementCondition
{
    // Protected Methods
    // =========================================================================

    protected function selectableConditionRules(): array
    {
        return array_merge(parent::selectableConditionRules(), [
            EventTypeConditionRule::class,
            StartDateConditionRule::class,
            EndDateConditionRule::class,
        ]);
    }

    protected function isConditionRuleSelectable(ConditionRuleInterface $rule): bool
    {
        // An event type's source already sets the type, which this rule would replace. It isn't done with `typeId` in the
        // rule's exclusive params, because "All events" sets `typeId` as well and the rule is useful there.
        if ($rule instanceof EventTypeConditionRule && str_starts_with($this->sourceKey ?? '', 'eventType:')) {
            return false;
        }

        return parent::isConditionRuleSelectable($rule);
    }
}
