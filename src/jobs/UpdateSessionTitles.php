<?php
namespace verbb\events\jobs;

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\helpers\TicketDescriptions;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\Json;
use craft\helpers\Queue;
use craft\queue\BaseJob;
use craft\queue\jobs\UpdateSearchIndex;

use Throwable;

/**
 * Corrects stored session titles that no longer match their session, then the names Commerce stores for their tickets.
 * Only the outdated values are written. The sessions aren't saved again, as Craft 5.12.0 to 5.12.8 would also give their
 * event an older Date Updated, which can make an event draft overwrite newer changes when it's applied.
 */
class UpdateSessionTitles extends BaseJob
{
    // Properties
    // =========================================================================

    public array $sessionIds = [];

    /** The sites still to do, starting with the primary site. Each job does the first one, then queues another for the rest. */
    public array $siteIds = [];


    // Public Methods
    // =========================================================================

    public function execute($queue): void
    {
        $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;
        $siteIds = $this->siteIds ?: array_values(array_unique([$primarySiteId, ...Craft::$app->getSites()->getAllSiteIds(true)]));
        $siteId = (int)array_shift($siteIds);
        $updatedIds = $this->_updateTitles($siteId);

        // Check every ticket after the primary site, as their names can be outdated when their session's title isn't. A
        // session that isn't on the primary site can name its tickets from another one.
        $sessionIds = $siteId === $primarySiteId ? $this->sessionIds : $updatedIds;

        if ($sessionIds) {
            TicketDescriptions::sync(['sessionId' => $sessionIds]);
        }

        if ($siteIds) {
            Queue::push(new self([
                'sessionIds' => $this->sessionIds,
                'siteIds' => $siteIds,
            ]));
        }
    }


    // Protected Methods
    // =========================================================================

    protected function defaultDescription(): ?string
    {
        // Craft also asks for this just before running the job, where an error would stop the rest of the queue. Events’
        // translations aren’t available while it’s disabled.
        return Events::$plugin ? Craft::t('events', 'Updating session titles') : 'Updating session titles';
    }


    // Private Methods
    // =========================================================================

    /**
     * Returns the IDs of the sessions whose title was corrected.
     */
    private function _updateTitles(int $siteId): array
    {
        $locales = $this->_getFormattingLocales();
        $updatedIds = [];
        $failed = 0;
        $error = null;

        // Craft keeps the first formatter it creates, so set its definition again to get one for each language
        $formatter = Craft::$app->getComponents()['formatter'];

        try {
            foreach ($this->_getSessions($siteId) as $session) {
                try {
                    if ($this->_updateTitle($session, $locales, $formatter)) {
                        $updatedIds[] = $session->id;
                        Craft::$app->getElements()->invalidateCachesForElement($session);
                    }
                } catch (Throwable $e) {
                    // The title format can fail for a session, which shouldn't stop the others. Many can fail the same way, so
                    // only log the first.
                    $failed++;
                    $error ??= "session $session->id: " . $e->getMessage();
                }
            }
        } finally {
            Craft::$app->set('formatter', $formatter);
        }

        if ($error !== null) {
            Events::error("Unable to update $failed session title(s) on site $siteId, starting with $error");
        }

        if ($updatedIds) {
            Queue::push(new UpdateSearchIndex([
                'elementType' => Session::class,
                'elementId' => $updatedIds,
                'fieldHandles' => [],
            ]));
        }

        return $updatedIds;
    }

    private function _getSessions(int $siteId): array
    {
        $sessions = Session::find()->id($this->sessionIds)->siteId($siteId)->status(null)->all();

        if (!$sessions) {
            return [];
        }

        // Sessions load their event one at a time, and a recurring event can have hundreds of them
        $events = Event::find()
            ->id(array_unique(array_map(fn(Session $session) => $session->getPrimaryOwnerId(), $sessions)))
            ->siteId($siteId)
            ->status(null)
            ->indexBy('id')
            ->all();

        $sessions = array_filter($sessions, fn(Session $session) => isset($events[$session->getPrimaryOwnerId()]));

        foreach ($sessions as $session) {
            $session->setPrimaryOwner($events[$session->getPrimaryOwnerId()]);
            $session->setOwner($events[$session->getPrimaryOwnerId()]);
        }

        return $sessions;
    }

    private function _updateTitle(Session $session, array $locales, mixed $formatter): bool
    {
        $event = $session->getOwner();
        $newTitle = null;

        // Older versions wrote dates in the format of whoever saved the session. A title that's only written differently
        // isn't outdated, so leave it as it is.
        foreach ([null, ...$locales] as $locale) {
            Craft::$app->set('formatter', $formatter);
            $title = $session->renderTitle($event, $locale);

            if ($title === '' || $this->_normalizeSpaces($title) === $this->_normalizeSpaces((string)$session->title)) {
                return false;
            }

            $newTitle ??= $title;
        }

        return $session->replaceTitle($newTitle);
    }

    /**
     * ICU versions differ in the space they put before AM and PM.
     */
    private function _normalizeSpaces(string $title): string
    {
        return str_replace(["\u{00A0}", "\u{202F}"], ' ', $title);
    }

    /**
     * Returns the locales that dates could have been written in, which are those of the sites and control panel users.
     */
    private function _getFormattingLocales(): array
    {
        $locales = array_map(fn($site) => $site->language, Craft::$app->getSites()->getAllSites(true));
        $locales[] = Craft::$app->getConfig()->getGeneral()->defaultCpLocale;
        $locales[] = Craft::$app->getConfig()->getGeneral()->defaultCpLanguage;

        foreach ((new Query())->select(['preferences'])->from(Table::USERPREFERENCES)->column() as $preferences) {
            $preferences = Json::decodeIfJson($preferences);
            $locales[] = $preferences['locale'] ?? null;
            $locales[] = $preferences['language'] ?? null;
        }

        return array_values(array_unique(array_filter($locales)));
    }
}
