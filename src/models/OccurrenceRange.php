<?php
namespace verbb\events\models;

use verbb\events\elements\Session;
use verbb\events\helpers\TimeZones;

use Craft;
use craft\base\ElementContainerFieldInterface;
use craft\base\ElementInterface;
use craft\base\Model;
use craft\db\Table;
use craft\elements\db\ElementQueryInterface;
use craft\elements\ElementCollection;
use craft\elements\User;
use craft\errors\InvalidElementException;
use craft\helpers\Cp;
use craft\helpers\Db;
use craft\helpers\Html;
use craft\validators\DateTimeValidator;

use yii\web\ForbiddenHttpException;

use DateTime;
use DateTimeZone;
use Throwable;

class OccurrenceRange extends Model
{
    // Constants
    // =========================================================================

    public const TYPE_SINGLE = 'single';
    public const TYPE_ALL = 'all';
    public const TYPE_FUTURE = 'future';
    public const TYPE_CUSTOM = 'custom';


    // Static Methods
    // =========================================================================

    public static function getTypes(): array
    {
        return [
            self::TYPE_SINGLE,
            self::TYPE_ALL,
            self::TYPE_FUTURE,
            self::TYPE_CUSTOM,
        ];
    }

    public static function getTypeOptions(): array
    {
        return [
            ['label' => Craft::t('events', 'This occurrence'), 'value' => self::TYPE_SINGLE],
            ['label' => Craft::t('events', 'All occurrences'), 'value' => self::TYPE_ALL],
            ['label' => Craft::t('events', 'This and all future occurrences'), 'value' => self::TYPE_FUTURE],
            ['label' => Craft::t('events', 'Custom range'), 'value' => self::TYPE_CUSTOM],
        ];
    }


    // Properties
    // =========================================================================

    public ?string $type = self::TYPE_SINGLE;
    public ?DateTime $startDate = null;
    public ?int $startDateOffset = null;
    public ?DateTime $endDate = null;
    public ?int $endDateOffset = null;

    private bool $_requiresUserAuthorization = false;
    private ?User $_requestUser = null;
    private bool $_applied = false;


    // Public Methods
    // =========================================================================

    public function hasSessions(): bool
    {
        return $this->type !== self::TYPE_SINGLE;
    }

    public function setRequestUser(?User $user): void
    {
        $this->_requiresUserAuthorization = true;
        $this->_requestUser = $user;
    }

    public function validateForSession(Session $session): bool
    {
        if (!$this->_requiresUserAuthorization || !$this->hasSessions()) {
            return true;
        }

        if (!$this->validate()) {
            return false;
        }

        if (!$session->groupUid || !$session->getOwnerId() || $session->getPrimaryOwnerId() !== $session->getOwnerId()) {
            $this->addError('type', Craft::t('events', 'Bulk changes require an existing recurring session owned by this event.'));

            return false;
        }

        $this->_authorizeSession($session);

        return true;
    }

    public function canUpdateSessions(Session $session): bool
    {
        // A session draft must not change its published siblings before it is applied.
        return $this->hasSessions() && $session->groupUid && $session->getOwnerId() &&
            (!$session->getIsDraft() || $session->getOwner()->getIsDerivative());
    }

    public function getSessions(Session $startSession): array
    {
        if (!$this->canUpdateSessions($startSession)) {
            return [];
        }

        // There's no telling which occurrences come after one without a start date
        if ($this->type === self::TYPE_FUTURE && !$startSession->startDate) {
            return [];
        }

        // Every occurrence in the range, whatever its status
        $query = Session::find()
            ->groupUid($startSession->groupUid)
            ->ownerId($startSession->getOwnerId())
            ->siteId($startSession->siteId)
            ->status(null)
            ->drafts(null)
            ->provisionalDrafts(null);

        if ($this->type === self::TYPE_ALL) {
            $query->id(['not', $startSession->id, $startSession->getCanonicalId()]);
        } elseif ($this->type === self::TYPE_FUTURE) {
            // The edited occurrence has already been moved by the time this runs, so compare its siblings with where it
            // started before the change. Otherwise moving it by a day or more skips the siblings it passes, or pulls in
            // earlier ones. The offset is undone in the time zone the occurrence was edited in.
            $originalStartDate = clone $startSession->startDate;

            if ($this->startDateOffset) {
                $originalStartDate->modify(($this->startDateOffset >= 0 ? '-' : '+') . abs($this->startDateOffset) . ' seconds');
            }

            $query->id(['not', $startSession->id, $startSession->getCanonicalId()])
                ->startDate('> ' . $originalStartDate->format(DateTime::ATOM));
        } elseif ($this->type === self::TYPE_CUSTOM) {
            $start = $this->startDate->format(DateTime::ATOM);
            $end = $this->endDate->format(DateTime::ATOM);

            // Custom ranges include the starting session only when its stored date is in range.
            $query->startDate(['and', ">= {$start}", "< {$end}"]);
        } else {
            return [];
        }

        // Read fresh records for each operation, bypassing SessionQuery's request-local result cache.
        return array_values(array_filter(
            iterator_to_array($query->each()),
            fn(Session $session) =>
            !$session->getIsDraft() || $session->getPrimaryOwner()->getIsDerivative()
        ));
    }

    public function updateSessions(Session $startSession): void
    {
        // Craft may save the same nested element again while removing its draft metadata.
        // A submitted range represents one operation; trusted PHP ranges remain reusable.
        if (($this->_requiresUserAuthorization && $this->_applied) || !$this->canUpdateSessions($startSession)) {
            return;
        }

        $siteStatusChanges = $startSession->getSiteStatusChanges();
        $changedSiteStatuses = array_filter($siteStatusChanges, fn(?bool $status) => $status !== null);

        // If no data has changed, no need to change
        if (!$this->startDateOffset && !$this->endDateOffset && !$changedSiteStatuses && !$startSession->getDirtyAttributes() && !$startSession->getDirtyFields()) {
            return;
        }

        $elements = Craft::$app->getElements();
        $sessions = $this->getSessions($startSession);

        // Check every target before modifying any of them, including site permissions and authorization hooks.
        foreach ($sessions as $session) {
            $this->_authorizeSession($session);
        }

        $updates = [];

        foreach ($sessions as $original) {
            $session = clone $original;

            // Craft loads Content Block fields for a query's whole result at once. A clone isn't part of that result, so its
            // content would be replaced with an empty block.
            $session->elementQueryResult = null;

            $this->_moveDates($session, $startSession);

            // Only copy across dirty attributes and fields
            foreach ($startSession->getDirtyAttributes() as $attribute) {
                if (in_array($attribute, ['id', 'uid', 'canonicalId', 'draftId', 'revisionId', 'siteId', 'ownerId', 'primaryOwnerId', 'groupUid', 'occurrenceRange', 'frequency', 'enabledForSite'], true)) {
                    continue;
                }

                $session->$attribute = $startSession->$attribute;
            }

            $siteStatuses = $changedSiteStatuses;

            // An occurrence that's off overall has to be turned on first, without bringing its other sites on with it
            if (!$original->enabled && in_array(true, $siteStatuses, true)) {
                $session->enabled = true;
                $siteStatuses = array_map(fn(?bool $status) => (bool)$status, $siteStatusChanges);
            }

            if ($siteStatuses) {
                $session->setEnabledForSite($siteStatuses + [$session->siteId => $session->getEnabledForSite()]);
            }

            foreach ($startSession->getDirtyFields() as $fieldHandle) {
                // Nested elements belong to one session. Passing them on would share them with this one and delete its own.
                if ($this->_hasNestedElements($startSession, $fieldHandle) || $this->_hasNestedElements($session, $fieldHandle)) {
                    continue;
                }

                $session->setFieldValue($fieldHandle, $startSession->getFieldValue($fieldHandle));
            }

            $this->_authorizeSession($session);
            $updates[] = [$session, $siteStatuses];
        }

        $transaction = Craft::$app->getDb()->beginTransaction();

        try {
            foreach ($updates as [$session, $siteStatuses]) {
                $owner = $session->getOwner();

                // Event drafts initially share canonical sessions. Copy on write rather than editing published data.
                if ($session->getPrimaryOwnerId() !== $owner->id) {
                    $sharedId = $session->id;
                    $session = $elements->duplicateElement($session, [
                        'canonicalId' => $owner->getIsDerivative() ? $session->getCanonicalId() : null,
                        'primaryOwner' => $owner,
                        'owner' => $owner,
                        'occurrenceRange' => null,
                        'siteAttributes' => array_map(fn(bool $status) => ['enabledForSite' => $status], $siteStatuses),
                    ]);
                    Db::delete(Table::ELEMENTS_OWNERS, ['elementId' => $sharedId, 'ownerId' => $owner->id]);
                } elseif (!$elements->saveElement($session)) {
                    throw new InvalidElementException($session);
                }
            }

            $transaction->commit();
            $this->_applied = true;
        } catch (Throwable $e) {
            $transaction->rollBack();

            throw $e;
        }
    }

    /**
     * Whether every other occurrence in the range can take a session's changes. `updateSessions()` runs after the session is
     * saved, when it's too late to refuse the change with an error on the form.
     */
    public function validateSessions(Session $startSession): bool
    {
        if (($this->_requiresUserAuthorization && $this->_applied) || !$this->canUpdateSessions($startSession)) {
            return true;
        }

        // A disabled session's range hasn't been validated yet, and a custom range needs its dates to find the occurrences
        if (!$this->validate()) {
            return false;
        }

        foreach ($this->getSessions($startSession) as $session) {
            $this->_authorizeSession($session);

            // Validating gives the session a placeholder title, and one without dates has no title
            $title = $session->getUiLabel();

            $this->_moveDates($session, $startSession);

            // An event draft's shared occurrences are copied when they change, and Craft only checks the essentials for a copy
            if ($session->getPrimaryOwnerId() !== $session->getOwnerId()) {
                $session->setScenario(Session::SCENARIO_ESSENTIALS);
            }

            // The fields `updateSessions()` copies have been validated with the edited session, and only the content this one
            // keeps is left to check
            $copiedHandles = array_filter($startSession->getDirtyFields(), fn(string $handle) => !$this->_hasNestedElements($startSession, $handle) && !$this->_hasNestedElements($session, $handle));
            $fieldHandles = array_diff(array_map(fn($field) => $field->handle, $session->getFieldLayout()?->getCustomFields() ?? []), $copiedHandles);
            $attributes = [...$session->activeAttributes(), ...array_map(fn(string $handle) => "field:$handle", $fieldHandles)];

            if (!$session->validate($attributes)) {
                $this->addError('type', Craft::t('events', 'Couldn’t change “{title}”: {error}', [
                    'title' => $title,
                    'error' => current($session->getFirstErrors()),
                ]));

                return false;
            }
        }

        return true;
    }

    public function attributeLabels(): array
    {
        $labels = parent::attributeLabels();
        $labels['startDate'] = Craft::t('events', 'Apply Changes Start Date');
        $labels['endDate'] = Craft::t('events', 'Apply Changes End Date');

        return $labels;
    }

    public function getInputHtml(Session $session): string
    {
        $owner = $session->getOwner();

        // An event draft shares the live event's sessions, where only a single occurrence can be changed. Don't offer the
        // other choices there, as `validateForSession()` always refuses them.
        if (!$session->getIsDraft() && $session->getPrimaryOwnerId() !== $session->getOwnerId() && $owner?->getIsDraft()) {
            // Autosaved edits are made on the live event's own page, so sending people there wouldn't help
            $message = $owner->isProvisionalDraft
                ? Craft::t('events', 'To change several occurrences at once, save or discard your changes to this event first.')
                : Craft::t('events', 'To change several occurrences at once, edit the live event.');

            return Html::tag('p', Html::tag('span', null, ['class' => 'icon', 'aria-hidden' => true]) . Html::tag('span', $message), [
                'class' => ['notice', 'has-icon'],
            ]);
        }

        $html = '';

        $applyField = Cp::renderTemplate('_includes/forms/radioGroup.twig', [
            'label' => Craft::t('events', 'Apply Changes To'),
            'id' => 'occurrence-range-type',
            'name' => 'occurrenceRange[type]',
            'value' => $this->type,
            'options' => self::getTypeOptions(),
            'toggle' => true,
            'targetPrefix' => '.apply-changes--',
            'errors' => $this->getErrors('type'),
            'fieldAttributes' => [
                'data-error-key' => 'occurrenceRange.type',
            ],
        ]);

        $html .= Html::hiddenInput('occurrenceRange[startDateOffset]', $this->startDateOffset, [
            'id' => 'occurrence-range-start-date-offset',
        ]);

        $html .= Html::hiddenInput('occurrenceRange[endDateOffset]', $this->endDateOffset, [
            'id' => 'occurrence-range-end-date-offset',
        ]);

        $html .= Html::beginTag('div', ['class' => 'field occurrence-range-field']) .
            Html::tag('legend', Craft::t('events', 'Apply changes to'), ['class' => 'h6']) .
            Html::tag('div', $applyField) .
            Html::endTag('div');

        foreach ($this->_getSkippedFieldMessages($session) as $message) {
            $html .= Html::tag('p', Html::tag('span', null, ['class' => 'icon', 'aria-hidden' => true]) . Html::tag('span', Html::encode($message)), [
                'class' => ['notice', 'has-icon', 'occurrence-range-notice', $this->hasSessions() ? null : 'hidden'],
            ]);
        }

        $startDateField = Cp::dateFieldHtml([
            'label' => Craft::t('events', 'Start Date'),
            'id' => 'occurrence-range-start-date',
            'name' => 'occurrenceRange[startDate]',
            'value' => $this->startDate,
            'errors' => $this->getErrors('startDate'),
            'fieldAttributes' => [
                'data-error-key' => 'occurrenceRange.startDate',
            ],
        ]);

        $endDateField = Cp::dateFieldHtml([
            'label' => Craft::t('events', 'End Date'),
            'id' => 'occurrence-range-end-date',
            'name' => 'occurrenceRange[endDate]',
            'value' => $this->endDate,
            'errors' => $this->getErrors('endDate'),
            'fieldAttributes' => [
                'data-error-key' => 'occurrenceRange.endDate',
            ],
        ]);

        $html .= Html::tag('div', $startDateField . $endDateField, [
            'id' => 'apply-changes--custom',
            'class' => [
                'meta',
                'apply-changes--custom',
                ($this->type !== self::TYPE_CUSTOM ? 'hidden' : ''),
            ],
        ]);

        $html .= Html::beginTag('p', ['class' => 'notice hidden has-icon occurrence-hint']) .
            Html::tag('span', null, ['class' => 'icon', 'aria-hidden' => true]) .
            Html::tag('span', null, ['class' => 'hint-text']) .
        Html::endTag('p');

        return $html;
    }


    // Private Methods
    // =========================================================================

    /**
     * Moves an occurrence's dates by as much as the edited occurrence's were.
     */
    private function _moveDates(Session $session, Session $startSession): void
    {
        // Occurrences keep their time of day in the system time zone, as they do when the series is created. Craft loads
        // dates in the editor's preferred time zone, which can change for daylight saving on other days. A custom range can
        // include the edited occurrence, and that one is saved as it was entered, in the editor's time zone.
        $isEdited = in_array($session->id, [$startSession->id, $startSession->getCanonicalId()], true);

        foreach (['startDate' => $this->startDateOffset, 'endDate' => $this->endDateOffset] as $attribute => $offset) {
            $date = $session->$attribute;

            // A disabled occurrence can be saved without its dates, which leaves nothing to move
            if ($offset && $date) {
                $timeZone = $isEdited ? $date->getTimezone() : new DateTimeZone(TimeZones::system());

                $session->$attribute = (clone $date)
                    ->setTimezone($timeZone)
                    ->modify(sprintf('%+d seconds', $offset))
                    ->setTimezone($date->getTimezone());
            }
        }
    }

    private function _authorizeSession(Session $session): void
    {
        if ($this->_requiresUserAuthorization && (!$this->_requestUser || !Craft::$app->getElements()->canSave($session, $this->_requestUser))) {
            throw new ForbiddenHttpException('User not authorized to update every session in this occurrence range.');
        }
    }

    /**
     * Whether a session's value for a field is made up of nested elements, such as Matrix entries, or text that has
     * entries embedded in it, as CKEditor fields can.
     */
    private function _hasNestedElements(Session $session, string $fieldHandle): bool
    {
        $field = $session->getFieldLayout()?->getFieldByHandle($fieldHandle);

        if (!$field instanceof ElementContainerFieldInterface) {
            return false;
        }

        $value = $session->getFieldValue($fieldHandle);

        if ($this->_isNestedElementValue($value)) {
            return true;
        }

        $value = $field->serializeValue($value, $session);

        return is_string($value) ? str_contains($value, '<craft-entry') : $value !== null;
    }

    private function _isNestedElementValue(mixed $value): bool
    {
        return $value instanceof ElementQueryInterface || $value instanceof ElementCollection || $value instanceof ElementInterface;
    }

    /**
     * Explains which fields `updateSessions()` can leave out of a range.
     */
    private function _getSkippedFieldMessages(Session $session): array
    {
        $nestedFields = [];
        $textFields = [];

        foreach ($session->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if (!$field instanceof ElementContainerFieldInterface) {
                continue;
            }

            if ($this->_isNestedElementValue($session->getFieldValue($field->handle))) {
                $nestedFields[] = Craft::t('site', $field->name);
            } elseif ($field->getFieldLayoutProviders()) {
                // Whether the text is copied depends on the entries in each occurrence, including any added in this edit
                $textFields[] = Craft::t('site', $field->name);
            }
        }

        return array_filter([
            $nestedFields ? Craft::t('events', 'Changes to {fields} only apply to this occurrence.', ['fields' => implode(', ', $nestedFields)]) : null,
            $textFields ? Craft::t('events', 'Changes to {fields} aren’t copied to or from occurrences with entries in their text.', ['fields' => implode(', ', $textFields)]) : null,
        ]);
    }


    // Protected Methods
    // =========================================================================

    protected function defineRules(): array
    {
        $rules = parent::defineRules();

        $rules[] = [['type'], 'required'];
        $rules[] = [['type'], 'in', 'range' => self::getTypes()];

        $rules[] = [['startDate', 'endDate'], 'required', 'when' => fn() => $this->type === self::TYPE_CUSTOM];

        $rules[] = [['startDate', 'endDate'], DateTimeValidator::class];
        $rules[] = [['startDateOffset', 'endDateOffset'], 'integer'];

        return $rules;
    }

}
