<?php
namespace verbb\events\migrations;

use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Ticket;
use verbb\events\helpers\TicketDescriptions;

use Craft;
use craft\db\Migration;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\Db;
use craft\helpers\Queue;
use craft\queue\jobs\UpdateSearchIndex;

class m261225_000500_restore_event_titles extends Migration
{
    // Constants
    // =========================================================================

    private const BATCH_SIZE = 500;


    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        if (!$this->db->tableExists('{{%content}}') || !$this->db->tableExists('{{%events_events}}')) {
            return true;
        }

        foreach (['elementId', 'siteId', 'title'] as $column) {
            if (!$this->db->columnExists('{{%content}}', $column)) {
                return true;
            }
        }

        // The Events 2 upgrade used to skip events whose event type had no field layout, which left their titles behind in Craft
        // 4's content table. An event that has a title now was given it since, so leave it alone.
        $rows = (new Query())
            ->select(['sites.id', 'sites.elementId', 'sites.siteId', 'content.title'])
            ->from(['sites' => Table::ELEMENTS_SITES])
            ->innerJoin(['events' => '{{%events_events}}'], '[[events.id]] = [[sites.elementId]]')
            ->innerJoin(['content' => '{{%content}}'], '[[content.elementId]] = [[sites.elementId]] AND [[content.siteId]] = [[sites.siteId]]')
            ->where(['or', ['sites.title' => null], ['sites.title' => '']])
            ->andWhere(['not', ['content.title' => null]])
            ->andWhere(['not', ['content.title' => '']])
            ->all($this->db);

        if (!$rows) {
            return true;
        }

        $titles = [];

        foreach ($rows as $row) {
            $this->_updateTitle($row['id'], $row['title']);
            $titles[$row['elementId']][$row['siteId']] = $row['title'];
        }

        foreach (array_chunk(array_keys($titles), self::BATCH_SIZE) as $eventIds) {
            $this->_updateDrafts($eventIds, $titles);
            $this->_updateIndexes($eventIds);
        }

        // Tickets and purchased tickets can have their event's title in theirs
        foreach ([Event::class, Ticket::class, PurchasedTicket::class] as $elementType) {
            Craft::$app->getElements()->invalidateCachesForElementType($elementType);
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261225_000500_restore_event_titles cannot be reverted.\n";

        return false;
    }


    // Private Methods
    // =========================================================================

    private function _updateTitle(int|string $id, string $title): void
    {
        Db::update(Table::ELEMENTS_SITES, ['title' => $title], ['id' => $id], updateTimestamp: false, db: $this->db);
    }

    /**
     * Drafts and revisions made since the upgrade copied the empty title, so using one would clear the event's title again.
     * On the event's other sites, Craft gave them a stand-in title instead, such as “Event 150”, where 150 is their own ID.
     */
    private function _updateDrafts(array $eventIds, array $titles): void
    {
        $names = $this->_getEventNames();

        $rows = (new Query())
            ->select(['sites.id', 'sites.elementId', 'sites.siteId', 'sites.title', 'elements.canonicalId'])
            ->from(['sites' => Table::ELEMENTS_SITES])
            ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[sites.elementId]]')
            ->where(['elements.canonicalId' => $eventIds])
            ->all($this->db);

        foreach ($rows as $row) {
            $title = $titles[$row['canonicalId']][$row['siteId']] ?? null;
            $emptyTitles = ['', ...array_map(static fn($name) => "$name {$row['elementId']}", $names)];

            if ($title !== null && in_array((string)$row['title'], $emptyTitles, true)) {
                $this->_updateTitle($row['id'], $title);
            }
        }
    }

    /**
     * Craft starts a stand-in title with `Event::displayName()`, in the language of whoever made the draft. Events is only in
     * English, but a site can add its own translations.
     */
    private function _getEventNames(): array
    {
        $i18n = Craft::$app->getI18n();
        $languages = array_unique([Craft::$app->language, ...$i18n->getAppLocaleIds(), ...$i18n->getSiteLocaleIds()]);

        return array_values(array_unique(array_map(static fn($language) => Craft::t('events', 'Event', [], $language), $languages)));
    }

    private function _updateIndexes(array $eventIds): void
    {
        // Purchased tickets for an event in the trash can still be found by its name from Events 2, and would lose it
        $eventIds = (new Query())
            ->select(['id'])
            ->from(Table::ELEMENTS)
            ->where(['id' => $eventIds, 'dateDeleted' => null])
            ->column($this->db);

        if (!$eventIds) {
            return;
        }

        $eventIds = array_map('intval', $eventIds);

        Queue::push(new UpdateSearchIndex([
            'elementType' => Event::class,
            'elementId' => $eventIds,
            'fieldHandles' => [],
        ]));

        TicketDescriptions::sync(['eventId' => $eventIds], $eventIds);
    }
}
