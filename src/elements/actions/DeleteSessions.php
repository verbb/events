<?php
namespace verbb\events\elements\actions;

use verbb\events\web\assets\cp\SessionIndexAsset;
use verbb\events\elements\Session;
use verbb\events\models\OccurrenceRange;

use Craft;
use craft\base\ElementAction;
use craft\db\Table;
use craft\elements\actions\DeleteActionInterface;
use craft\elements\db\ElementQueryInterface;
use craft\helpers\ArrayHelper;
use craft\helpers\Db;

use DateTime;

class DeleteSessions extends ElementAction implements DeleteActionInterface
{
    // Properties
    // =========================================================================

    public bool $hard = false;
    public ?string $contentAction = null;
    public array|DateTime|bool|null $contentActionStartDate = null;
    public array|DateTime|bool|null $contentActionEndDate = null;


    // Public Methods
    // =========================================================================

    public function canHardDelete(): bool
    {
        return true;
    }

    public function setHardDelete(): void
    {
        $this->hard = true;
    }

    public function getTriggerLabel(): string
    {
        if ($this->hard) {
            return Craft::t('app', 'Delete permanently');
        }

        return Craft::t('app', 'Delete…');
    }

    public static function isDestructive(): bool
    {
        return true;
    }

    public function getTriggerHtml(): ?string
    {
        if ($this->hard) {
            return '<div class="btn formsubmit">' . $this->getTriggerLabel() . '</div>';
        }

        $view = Craft::$app->getView();

        $view->registerAssetBundle(SessionIndexAsset::class);

        $view->registerJsWithVars(fn($type) => <<<JS
            (() => {
                const trigger = new Craft.ElementActionTrigger({
                    type: $type,
                    bulk: true,
                    activate: (selectedItems, elementIndex) => {
                        const ids = [];

                        for (let i = 0; i < selectedItems.length; i++) {
                            const element = selectedItems.eq(i).find('.element');

                            if (Garnish.hasAttr(element, 'data-recurring')) {
                                ids.push(element.attr('data-id'));
                            }
                        }

                        if (ids.length) {
                            const modal = new Craft.Events.DeleteSessionModal(ids, {
                                onSubmit: () => {
                                    elementIndex.submitAction($type, Garnish.getPostData(modal.\$container));
                                    modal.hide();
                                    return false;
                                },
                            });
                        } else {
                            elementIndex.submitAction(trigger.\$trigger.data('action'), Garnish.getPostData(trigger.\$trigger));
                        }
                    },
                });
            })();
        JS, [static::class]);

        return null;
    }

    public function getConfirmationMessage(): ?string
    {
        if ($this->hard) {
            return Craft::t('app', 'Are you sure you want to permanently delete the selected {type}?', [
                'type' => Session::pluralLowerDisplayName(),
            ]);
        }

        return null;
    }

    public function performAction(ElementQueryInterface $query): bool
    {
        $sessions = $query->all();
        $sessionIds = ArrayHelper::getColumn($sessions, 'id');

        // If this is a recurring session, get any additional sessions based on the occurrence
        if ($this->contentAction) {
            $selectedSessions = $sessions;

            // Special-case for custom occurence, we just use the range, ditching any recurring sessions we've selected.
            // One-off sessions aren't part of any range, so they're deleted as selected.
            if ($this->contentAction === 'custom') {
                $sessions = array_values(array_filter($sessions, fn(Session $session) => !$session->getIsRecurring()));
                $sessionIds = ArrayHelper::getColumn($sessions, 'id');
            }

            foreach ($selectedSessions as $selectedSession) {
                if ($selectedSession->getIsRecurring()) {
                    $occurenceRange = new OccurrenceRange([
                        'type' => $this->contentAction,
                        'startDate' => $this->contentActionStartDate,
                        'endDate' => $this->contentActionEndDate,
                    ]);

                    foreach ($occurenceRange->getSessions($selectedSession) as $extraSession) {
                        if (!in_array($extraSession->id, $sessionIds)) {
                            // Selected occurrences of one series share their siblings, so add each session only once
                            $sessions[] = $extraSession;
                            $sessionIds[] = $extraSession->id;
                        }
                    }
                }
            }
        }

        $elementsService = Craft::$app->getElements();
        $user = Craft::$app->getUser()->getIdentity();
        $deletedCount = 0;
        $deleteOwnership = [];
        $error = null;

        foreach ($sessions as $session) {
            if (
                !$elementsService->canView($session, $user) ||
                !$elementsService->canDelete($session, $user)
            ) {
                continue;
            }

            // An event draft shares the live event's sessions, so only take the session out of the draft, as Craft's own
            // Delete action does. Applying the draft then deletes it.
            if (!$this->hard && $session->getOwnerId() !== $session->getPrimaryOwnerId()) {
                if ($session->validatePurchasedTickets()) {
                    $deleteOwnership[$session->getOwnerId()][$session->id] = $session;
                    $deletedCount++;
                } else {
                    $error ??= $session->getFirstError('id');
                }

                continue;
            }

            if ($elementsService->deleteElement($session, $this->hard)) {
                $deletedCount++;
            } else {
                // Such as a session with purchased tickets
                $error ??= $session->getFirstError('id');
            }
        }

        foreach ($deleteOwnership as $ownerId => $removedSessions) {
            Db::delete(Table::ELEMENTS_OWNERS, [
                'elementId' => array_keys($removedSessions),
                'ownerId' => $ownerId,
            ]);

            // The panel lists its rows from a cached query, which only saving or deleting an element would clear
            foreach ($removedSessions as $session) {
                $elementsService->invalidateCachesForElement($session);
            }
        }

        // No sessions to delete isn't a success either, such as when they aren't on the site that was asked for
        if (!$sessions || $deletedCount !== count($sessions)) {
            if ($error !== null) {
                $this->setMessage($error);
            } elseif ($deletedCount === 0) {
                $this->setMessage(Craft::t('app', 'Couldn’t delete {type}.', [
                    'type' => Session::pluralLowerDisplayName(),
                ]));
            } else {
                $this->setMessage(Craft::t('app', 'Couldn’t delete all {type}.', [
                    'type' => Session::pluralLowerDisplayName(),
                ]));
            }

            return false;
        }

        $this->setMessage(Craft::t('app', '{type} deleted.', [
            'type' => Session::pluralDisplayName(),
        ]));

        return true;
    }
}
