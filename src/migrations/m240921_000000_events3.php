<?php
namespace verbb\events\migrations;

use verbb\events\elements\Event;
use verbb\events\elements\LegacyTicket;
use verbb\events\elements\LegacyTicketType;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\fieldlayoutelements as LayoutFields;

use Craft;
use craft\db\Migration;
use craft\db\Query;
use craft\db\Table;
use craft\fields\Matrix;
use craft\helpers\App;
use craft\helpers\Json;
use craft\migrations\BaseContentRefactorMigration;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;

use Exception;
use ReflectionClass;
use DateTime;

use yii\db\Expression;

class m240921_000000_events3 extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        // Increase memory limit for this migration
        App::maxPowerCaptain();

        // MySQL can't undo table changes, so an upgrade that stops partway leaves its tables behind, even once Craft has
        // restored its backup. Running this again on top of them loses purchased tickets' links and makes every session and
        // ticket type twice. They can also be the only copy of the data, so don't remove them, and stop before any changes.
        if ($this->db->tableExists('{{%events_legacy_ticket_types}}')) {
            throw new Exception('An earlier attempt to upgrade Events didn’t finish, and left tables behind. Restore the backup from before the first attempt with `php craft db/restore <file> --drop-all-tables`, then run the upgrade again. That drops every table in the database, so read this first: https://verbb.io/craft-plugins/events/docs/get-started/upgrading-from-v2#if-the-upgrade-fails');
        }

        $this->update(Table::ELEMENTS, ['type' => LegacyTicket::class], ['type' => Ticket::class]);
        $this->update(Table::ELEMENTS, ['type' => LegacyTicketType::class], ['type' => TicketType::class]);

        $this->update(Table::FIELDLAYOUTS, ['type' => LegacyTicket::class], ['type' => Ticket::class]);
        $this->update(Table::FIELDLAYOUTS, ['type' => LegacyTicketType::class], ['type' => TicketType::class]);

        // Mark as legacy for now
        if (!$this->db->tableExists('{{%events_legacy_ticket_types}}')) {
            $this->renameTable('{{%events_tickettypes}}', '{{%events_legacy_ticket_types}}');

            $this->dropAllForeignKeysToTable('{{%events_legacy_ticket_types}}');
            $this->_dropAllForeignKeysOnTable('{{%events_legacy_ticket_types}}');
            $this->_dropAllIndexesOnTable('{{%events_legacy_ticket_types}}');
        }

        if (!$this->db->tableExists('{{%events_legacy_tickets}}')) {
            $this->renameTable('{{%events_tickets}}', '{{%events_legacy_tickets}}');

            $this->dropAllForeignKeysToTable('{{%events_legacy_tickets}}');
            $this->_dropAllForeignKeysOnTable('{{%events_legacy_tickets}}');
            $this->_dropAllIndexesOnTable('{{%events_legacy_tickets}}');
        }

        // Rename tables and make any schema changes for events data
        if (!$this->db->tableExists('{{%events_event_types}}')) {
            $this->_renameTable('{{%events_eventtypes}}', '{{%events_event_types}}');
        }

        if (!$this->db->tableExists('{{%events_event_types_sites}}')) {
            $this->_renameTable('{{%events_eventtypes_sites}}', '{{%events_event_types_sites}}');
        }

        if (!$this->db->tableExists('{{%events_purchased_tickets}}')) {
            $this->_renameTable('{{%events_purchasedtickets}}', '{{%events_purchased_tickets}}');
        }

        // Add new columns
        if (!$this->db->columnExists('{{%events_events}}', 'ticketsCache')) {
            $this->addColumn('{{%events_events}}', 'ticketsCache', $this->string()->after('expiryDate'));
        }


        if (!$this->db->columnExists('{{%events_event_types}}', 'sessionFieldLayoutId')) {
            $this->addColumn('{{%events_event_types}}', 'sessionFieldLayoutId', $this->integer()->after('fieldLayoutId'));
        }

        if (!$this->db->columnExists('{{%events_event_types}}', 'ticketTypeFieldLayoutId')) {
            $this->addColumn('{{%events_event_types}}', 'ticketTypeFieldLayoutId', $this->integer()->after('sessionFieldLayoutId'));
        }

        if (!$this->db->columnExists('{{%events_event_types}}', 'enableVersioning')) {
            $this->addColumn('{{%events_event_types}}', 'enableVersioning', $this->boolean()->defaultValue(false)->after('handle'));
        }

        if (!$this->db->columnExists('{{%events_event_types}}', 'sessionTitleFormat')) {
            $this->addColumn('{{%events_event_types}}', 'sessionTitleFormat', $this->string()->after('enableVersioning'));
        }

        if (!$this->db->columnExists('{{%events_event_types}}', 'ticketTitleFormat')) {
            $this->addColumn('{{%events_event_types}}', 'ticketTitleFormat', $this->string()->after('sessionTitleFormat'));
        }

        if (!$this->db->columnExists('{{%events_event_types}}', 'ticketSkuFormat')) {
            $this->addColumn('{{%events_event_types}}', 'ticketSkuFormat', $this->string()->after('ticketTitleFormat'));
        }

        if (!$this->db->columnExists('{{%events_event_types}}', 'purchasedTicketTitleFormat')) {
            $this->addColumn('{{%events_event_types}}', 'purchasedTicketTitleFormat', $this->string()->after('ticketSkuFormat'));
        }


        if (!$this->db->columnExists('{{%events_event_types}}', 'taxCategoryId')) {
            $this->addColumn('{{%events_event_types}}', 'taxCategoryId', $this->integer()->after('icsLocationFieldHandle'));
            $this->addForeignKey(null, '{{%events_event_types}}', 'taxCategoryId', '{{%commerce_taxcategories}}', 'id', 'SET NULL', null);
        }

        if (!$this->db->columnExists('{{%events_event_types}}', 'shippingCategoryId')) {
            $this->addColumn('{{%events_event_types}}', 'shippingCategoryId', $this->integer()->after('taxCategoryId'));
            $this->addForeignKey(null, '{{%events_event_types}}', 'shippingCategoryId', '{{%commerce_shippingcategories}}', 'id', 'SET NULL', null);
        }

        if (!$this->db->columnExists('{{%events_event_types_sites}}', 'template')) {
            $this->addColumn('{{%events_event_types_sites}}', 'template', $this->string(500)->after('uriFormat'));
        }

        if (!$this->db->columnExists('{{%events_event_types_sites}}', 'enabledByDefault')) {
            $this->addColumn('{{%events_event_types_sites}}', 'enabledByDefault', $this->boolean()->defaultValue(true)->notNull()->after('hasUrls'));
        }


        if (!$this->db->columnExists('{{%events_purchased_tickets}}', 'sessionId')) {
            $this->addColumn('{{%events_purchased_tickets}}', 'sessionId', $this->integer()->after('eventId'));
        }

        if (!$this->db->columnExists('{{%events_purchased_tickets}}', 'ticketTypeId')) {
            $this->addColumn('{{%events_purchased_tickets}}', 'ticketTypeId', $this->integer()->after('ticketId'));
        }

        if (!$this->db->columnExists('{{%events_purchased_tickets}}', 'legacyTicketId')) {
            // The steps below look up purchased tickets by this column for every Events 2 ticket, which reads the whole
            // table each time without an index. It only holds an ID, and a full-length string can't be indexed on
            // `utf8mb4` tables that still use MySQL's older `COMPACT` row format.
            $this->addColumn('{{%events_purchased_tickets}}', 'legacyTicketId', $this->string(20)->after('checkedInDate'));
            $this->createIndex(null, '{{%events_purchased_tickets}}', 'legacyTicketId', false);
        }


        if (!$this->db->tableExists('{{%events_sessions}}')) {
            $this->createTable('{{%events_sessions}}', [
                'id' => $this->primaryKey(),
                'primaryOwnerId' => $this->integer(),
                'startDate' => $this->dateTime(),
                'endDate' => $this->dateTime(),
                'allDay' => $this->boolean(),
                'groupUid' => $this->char(36),
                'deletedWithEvent' => $this->boolean()->notNull()->defaultValue(false),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
        }

        if (!$this->db->tableExists('{{%events_ticket_types}}')) {
            $this->createTable('{{%events_ticket_types}}', [
                'id' => $this->primaryKey(),
                'primaryOwnerId' => $this->integer(),
                'price' => $this->decimal(14, 4),
                'capacity' => $this->integer(),
                'availableFrom' => $this->dateTime(),
                'availableTo' => $this->dateTime(),
                'deletedWithEvent' => $this->boolean()->notNull()->defaultValue(false),
                'legacyTicketId' => $this->string(),
                'legacyTicketTypeId' => $this->string(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
        }

        if (!$this->db->tableExists('{{%events_tickets}}')) {
            $this->createTable('{{%events_tickets}}', [
                'id' => $this->primaryKey(),
                'eventId' => $this->integer(),
                'sessionId' => $this->integer(),
                'typeId' => $this->integer(),
                'deletedWithEvent' => $this->boolean()->notNull()->defaultValue(false),
                'deletedWithSession' => $this->boolean()->notNull()->defaultValue(false),
                'deletedWithType' => $this->boolean()->notNull()->defaultValue(false),
                'legacyTicketId' => $this->string(),
                'legacyTicketTypeId' => $this->string(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
        }

        // Move columns to legacy
        $this->update('{{%events_purchased_tickets}}', ['legacyTicketId' => new Expression($this->db->quoteColumnName('ticketId'))]);
        $this->update('{{%events_purchased_tickets}}', ['ticketId' => null]);

        // Setup Indexes
        $this->createIndex(null, '{{%events_event_types}}', 'sessionFieldLayoutId', false);
        $this->createIndex(null, '{{%events_event_types}}', 'ticketTypeFieldLayoutId', false);

        $this->createIndex(null, '{{%events_purchased_tickets}}', 'sessionId', false);
        $this->createIndex(null, '{{%events_purchased_tickets}}', 'ticketTypeId', false);

        $this->createIndex(null, '{{%events_sessions}}', 'primaryOwnerId', false);

        $this->createIndex(null, '{{%events_ticket_types}}', 'primaryOwnerId', false);

        $this->createIndex(null, '{{%events_tickets}}', 'eventId', false);
        $this->createIndex(null, '{{%events_tickets}}', 'sessionId', false);
        $this->createIndex(null, '{{%events_tickets}}', 'typeId', false);

        // Setup Foreign Keys
        $this->addForeignKey(null, '{{%events_event_types}}', 'sessionFieldLayoutId', '{{%fieldlayouts}}', 'id', 'SET NULL', null);
        $this->addForeignKey(null, '{{%events_event_types}}', 'ticketTypeFieldLayoutId', '{{%fieldlayouts}}', 'id', 'SET NULL', null);

        $this->addForeignKey(null, '{{%events_purchased_tickets}}', 'sessionId', '{{%events_sessions}}', 'id', 'SET NULL', null);
        $this->addForeignKey(null, '{{%events_purchased_tickets}}', 'ticketId', '{{%events_tickets}}', 'id', 'SET NULL', null);
        $this->addForeignKey(null, '{{%events_purchased_tickets}}', 'ticketTypeId', '{{%events_ticket_types}}', 'id', 'SET NULL', null);

        $this->addForeignKey(null, '{{%events_sessions}}', 'id', '{{%elements}}', 'id', 'CASCADE', null);
        $this->addForeignKey(null, '{{%events_sessions}}', 'primaryOwnerId', '{{%events_events}}', 'id', 'CASCADE', null);

        $this->addForeignKey(null, '{{%events_ticket_types}}', 'id', '{{%elements}}', 'id', 'CASCADE', null);
        $this->addForeignKey(null, '{{%events_ticket_types}}', 'primaryOwnerId', '{{%events_events}}', 'id', 'CASCADE', null);

        $this->addForeignKey(null, '{{%events_tickets}}', 'id', '{{%elements}}', 'id', 'CASCADE', null);
        $this->addForeignKey(null, '{{%events_tickets}}', 'eventId', '{{%events_events}}', 'id', 'CASCADE', null);
        $this->addForeignKey(null, '{{%events_tickets}}', 'sessionId', '{{%events_sessions}}', 'id', 'CASCADE', null);
        $this->addForeignKey(null, '{{%events_tickets}}', 'typeId', '{{%events_ticket_types}}', 'id', 'CASCADE', null);


        //
        // Update Element Content
        //

        // Before proceeding, update the legacy Ticket Types and Ticket elements to have their content moved for Craft 4 > 5
        // We'll need to do this to fetch field values for the new Ticket Types/Ticket elements.
        $contentRefactorMigration = new BaseContentRefactorMigration();

        // Use reflection to access the protected method
        $reflectionClass = new ReflectionClass($contentRefactorMigration);
        $updateElements = $reflectionClass->getMethod('updateElements');
        $updateElements->setAccessible(true);
        $preserveOldData = $reflectionClass->getProperty('preserveOldData');

        $eventTypes = (new Query())
            ->from('{{%events_event_types}}')
            ->all();

        foreach ($eventTypes as $eventType) {
            $query = (new Query())->from('{{%events_events}}')->where(['typeId' => $eventType['id']]);

            $layout = $eventType['fieldLayoutId'] ? Craft::$app->getFields()->getLayoutById($eventType['fieldLayoutId']) : null;

            // This moves event titles as well as their field values, so it's needed without a field layout too. Early Events 2
            // releases didn't give an event type one until it had a field. Craft deletes the old rows once they've moved, so
            // keep them if there's no layout, as any field values in them have nowhere to go.
            $preserveOldData->setValue($contentRefactorMigration, !$layout);
            $updateElements->invoke($contentRefactorMigration, $query, $layout);

            if ($eventType['fieldLayoutId'] && !$layout) {
                Craft::warning("The field layout of the “{$eventType['name']}” event type couldn’t be found, so any custom field values its events had weren’t moved. They’re still in the `content` table.", __METHOD__);
            }
        }

        $preserveOldData->setValue($contentRefactorMigration, false);

        $ticketTypes = (new Query())
            ->from('{{%events_legacy_ticket_types}}')
            ->all();

        foreach ($ticketTypes as $ticketType) {
            if ($ticketType['fieldLayoutId']) {
                $layout = Craft::$app->getFields()->getLayoutById($ticketType['fieldLayoutId']);

                if ($layout) {
                    $ticketIds = (new Query())
                        ->select(['id'])
                        ->from('{{%events_legacy_tickets}}')
                        ->where(['typeId' => $ticketType['id']])
                        ->column();

                    if ($ticketIds) {
                        $updateElements->invoke($contentRefactorMigration, $ticketIds, $layout);
                    }

                    foreach ($ticketIds as $ticketId) {
                        $purchasedTicketIds = (new Query())
                            ->select(['id'])
                            ->from('{{%events_purchased_tickets}}')
                            ->where(['legacyTicketId' => (string)$ticketId])
                            ->column();

                        if ($purchasedTicketIds) {
                            $updateElements->invoke($contentRefactorMigration, $purchasedTicketIds, $layout);
                        }
                    }

                    $updateElements->invoke($contentRefactorMigration, [$ticketType['id']], $layout);
                }
            }
        }

        //
        // Setup Field Layouts
        //

        // Session and Ticket Type field layouts are brand-new
        $eventTypes = (new Query())
            ->from('{{%events_event_types}}')
            ->all();

        foreach ($eventTypes as $eventType) {
            $eventFieldLayout = null;

            if ($eventType['fieldLayoutId']) {
                $eventFieldLayout = Craft::$app->getFields()->getLayoutById($eventType['fieldLayoutId']);
            }

            // Add the new fields, or create a new field layout
            $eventFieldLayout = $this->getEventFieldLayout($eventFieldLayout);

            // Sessions and Ticket Types will be brand-new
            $sessionFieldLayout = $this->getSessionFieldLayout();
            $ticketTypeFieldLayout = $this->getTicketTypeFieldLayout();

            Craft::$app->getFields()->saveLayout($eventFieldLayout);
            Craft::$app->getFields()->saveLayout($sessionFieldLayout);
            Craft::$app->getFields()->saveLayout($ticketTypeFieldLayout);

            // Setup defaults for titles/skus just in case
            $newAttributes = [
                'fieldLayoutId' => $eventFieldLayout->id,
                'sessionFieldLayoutId' => $sessionFieldLayout->id,
                'ticketTypeFieldLayoutId' => $ticketTypeFieldLayout->id,
                'sessionTitleFormat' => '{dateSummary}',
                'ticketTitleFormat' => '{type.title} - {session.title}',
                'purchasedTicketTitleFormat' => '{event.title} - {ticket.title}',
            ];

            $this->update('{{%events_event_types}}', $newAttributes, ['id' => $eventType['id']]);
            $this->_updateCategories($eventType);
        }

        //
        // Setup Sessions
        //

        // Sessions now store the event dates, and there will only ever be one for Events 2.x, so create them.
        $events = (new Query())
            ->from('{{%events_events}}')
            ->all();

        foreach ($events as $event) {
            $startDate = $event['startDate'] ?? null;
            $endDate = $event['endDate'] ?? null;

            // Fix invalid date combinations
            if (!$startDate && !$endDate) {
                // Both null: set to 1/1/1970 12am-1am
                $startDate = '1970-01-01 00:00:00';
                $endDate = '1970-01-01 01:00:00';
            } elseif (!$startDate) {
                // Start date null: set to end date - 1 hour
                $endDateObj = new DateTime($endDate);
                $endDateObj->modify('-1 hour');
                $startDate = $endDateObj->format('Y-m-d H:i:s');
            } elseif (!$endDate || strtotime($endDate) < strtotime($startDate)) {
                // End date null or before start: set to start date + 1 hour
                $startDateObj = new DateTime($startDate);
                $startDateObj->modify('+1 hour');
                $endDate = $startDateObj->format('Y-m-d H:i:s');
            }

            // Find or create (in case we run this again)
            $session = Session::find()
                ->eventId($event['id'])
                ->startDate($startDate)
                ->endDate($endDate)
                ->one() ?? new Session();

            $session->setAttributes([
                'startDate' => $startDate,
                'endDate' => $endDate,
                'allDay' => (bool)$event['allDay'],
            ], false);

            // Use setters to ensure things work correctly
            $session->setPrimaryOwnerId($event['id']);

            if (!Craft::$app->getElements()->saveElement($session)) {
                throw new Exception(Json::encode($session->getErrors()));
            }

            // Update all tickets with a reference to this session (it's the only one)
            $this->update('{{%events_tickets}}', ['sessionId' => $session->id], ['eventId' => $event['id']]);
            $this->update('{{%events_purchased_tickets}}', ['sessionId' => $session->id], ['eventId' => $event['id']]);
        }


        //
        // Setup Ticket Types
        //

        $legacyTickets = (new Query())
            ->from('{{%events_legacy_tickets}}')
            ->all();

        // Events 2 marked the tickets it deleted along with their event, and only brought those back with the event. Any
        // others in the trash were removed on their own, so they shouldn't go back on sale.
        $removedTicketIds = [];

        if ($this->db->columnExists('{{%events_legacy_tickets}}', 'deletedWithEvent')) {
            $trashedTickets = (new Query())
                ->select(['tickets.id', 'tickets.deletedWithEvent'])
                ->from(['tickets' => '{{%events_legacy_tickets}}'])
                ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[tickets.id]]')
                ->where(['not', ['elements.dateDeleted' => null]])
                ->pairs();

            $removedTicketIds = array_keys(array_filter($trashedTickets, fn($deletedWithEvent) => !$deletedWithEvent));
        }

        $updatedFieldLayouts = [];

        foreach ($legacyTickets as $legacyTicket) {
            $legacyTicketElement = LegacyTicket::find()
                ->siteId(Craft::$app->getSites()->getPrimarySite()->id)
                ->id($legacyTicket['id'])
                ->trashed(null)
                ->one();

            $legacyTicketTypeElement = LegacyTicketType::find()
                ->siteId(Craft::$app->getSites()->getPrimarySite()->id)
                ->id($legacyTicket['typeId'])
                ->trashed(null)
                ->one();

            $isRemoved = in_array($legacyTicket['id'], $removedTicketIds);
            $ticketType = new TicketType();

            $ticketType->setAttributes([
                'enabled' => !$isRemoved,
                'title' => $legacyTicketTypeElement->title ?? 'Ticket Type ' . rand(),
                'capacity' => $legacyTicket['quantity'],
                'availableFrom' => $legacyTicket['availableFrom'],
                'availableTo' => $legacyTicket['availableTo'],
            ], false);

            // Use setters to ensure things work correctly
            $ticketType->setPrimaryOwnerId($legacyTicket['eventId']);
            $ticketType->setPrice($legacyTicket['price']);

            // Before adding content, ensure that the new ticket type has the same fields as the legacy ticket and type.
            $customFieldContent = [];

            $updateFieldLayout = function($element) use ($ticketType, &$updatedFieldLayouts) {
                if ($element && ($legacyFieldLayout = $element->getFieldLayout())) {
                    $fieldLayout = $ticketType->getFieldLayout();
                    $mergedFieldLayouts = $updatedFieldLayouts[$fieldLayout->id] ?? [];

                    // An event type's tickets can have had a different field layout each, so add the fields of every one
                    if (!in_array($legacyFieldLayout->id, $mergedFieldLayouts)) {
                        $this->_mergeCustomFields($fieldLayout, $legacyFieldLayout, !$mergedFieldLayouts);
                        $updatedFieldLayouts[$fieldLayout->id][] = $legacyFieldLayout->id;
                    }
                }
            };

            if ($legacyTicketElement) {
                $updateFieldLayout($legacyTicketElement);
                $customFieldContent[] = $legacyTicketElement->getFieldValues();
            }

            if ($legacyTicketTypeElement) {
                $updateFieldLayout($legacyTicketTypeElement);
                $customFieldContent[] = $legacyTicketTypeElement->getFieldValues();
            }

            // Field content is combined from legacy ticket and ticket type. This handles duplicates as well.
            $customFieldContent = array_reduce($customFieldContent, function($carry, $item) {
                foreach ($item as $key => $value) {
                    if (!isset($carry[$key]) || $carry[$key] === null) {
                        $carry[$key] = $value;
                    }
                }

                return $carry;
            }, []);

            $ticketType->setFieldValues($customFieldContent);

            if (!Craft::$app->getElements()->saveElement($ticketType)) {
                throw new Exception(Json::encode($ticketType->getErrors()));
            }

            $this->_updateTranslations($ticketType, $legacyTicket);

            // Maintain a reference to the legacy ticket on the ticket type
            $this->update('{{%events_ticket_types}}', [
                'legacyTicketId' => $legacyTicket['id'],
                'legacyTicketTypeId' => $legacyTicket['typeId'],
            ], ['id' => $ticketType->id]);

            $this->update('{{%events_purchased_tickets}}', ['ticketTypeId' => $ticketType->id], ['legacyTicketId' => (string)$legacyTicket['id']]);

            // Purchased tickets get their name and custom fields from their ticket type, and the trash is emptied after a
            // while. If anyone bought a removed ticket, leave its ticket type in place, as it's disabled.
            if ($isRemoved && !(new Query())->from('{{%events_purchased_tickets}}')->where(['legacyTicketId' => (string)$legacyTicket['id']])->exists()) {
                if (!Craft::$app->getElements()->deleteElement($ticketType)) {
                    throw new Exception("Unable to delete ticket type $ticketType->id, for a ticket that was removed in Events 2.");
                }
            }
        }


        //
        // Setup Tickets
        //

        // Generate tickets for every event, whatever its status or site, so each event's purchased tickets are relinked
        // below. `Event::find()` alone only returns events live on the current site. Events in the trash stay out.
        foreach (Event::find()->status(null)->site('*')->unique()->all() as $event) {
            foreach ($event->getSessions() as $session) {
                foreach ($event->getTicketTypes() as $ticketType) {
                    $ticket = new Ticket([
                        'eventId' => $event->id,
                        'sessionId' => $session->id,
                        'typeId' => $ticketType->id,
                    ]);

                    if (!Craft::$app->getElements()->saveElement($ticket)) {
                        throw new Exception(Json::encode($ticket->getErrors()));
                    }

                    $legacyTicketId = (new Query())
                        ->select(['legacyTicketId'])
                        ->from('{{%events_ticket_types}}')
                        ->where(['id' => $ticketType->id])
                        ->scalar();

                    $legacyTicketTypeId = (new Query())
                        ->select(['typeId'])
                        ->from('{{%events_legacy_tickets}}')
                        ->where(['id' => $legacyTicketId])
                        ->scalar();

                    $this->update('{{%events_tickets}}', [
                        'legacyTicketId' => $legacyTicketId,
                        'legacyTicketTypeId' => $legacyTicketTypeId,
                    ], ['id' => $ticket->id]);

                    $this->update('{{%events_purchased_tickets}}', ['ticketId' => $ticket->id], ['legacyTicketId' => (string)$legacyTicketId]);

                    // Events 2 decremented a ticket's `quantity` on every completed order, so it holds the remaining
                    // stock. Events 3 subtracts the purchases linked to a ticket from its type's capacity, so add back
                    // the ones just linked that stay active (trashed and disabled ones aren't counted). This keeps the
                    // same seats available after the upgrade. A null quantity was unlimited and stays that way.
                    $legacyQuantity = $legacyTicketId ? (new Query())
                        ->select(['quantity'])
                        ->from('{{%events_legacy_tickets}}')
                        ->where(['id' => $legacyTicketId])
                        ->scalar() : null;

                    if ($legacyQuantity !== null && $legacyQuantity !== false) {
                        $linkedPurchases = (int)(new Query())
                            ->from(['pt' => '{{%events_purchased_tickets}}'])
                            ->innerJoin(['el' => Table::ELEMENTS], '[[el.id]] = [[pt.id]]')
                            ->where([
                                'pt.ticketId' => $ticket->id,
                                'el.dateDeleted' => null,
                                'el.enabled' => true,
                            ])
                            ->count('*');

                        $this->update('{{%events_ticket_types}}', ['capacity' => (int)$legacyQuantity + $linkedPurchases], ['id' => $ticketType->id]);
                    }
                }
            }

            $this->update('{{%events_events}}', ['ticketsCache' => $event->getTicketCacheKey()], ['id' => $event->id]);
        }

        //
        // Commerce
        //

        // Update all line items to reflect the newly-created ticket, not the legacy one
        $tickets = (new Query())
            ->from('{{%events_tickets}}')
            ->all();

        foreach ($tickets as $ticket) {
            if (!$ticket['legacyTicketId']) {
                continue;
            }

            $this->update('{{%commerce_lineitems}}', ['purchasableId' => $ticket['id']], ['purchasableId' => $ticket['legacyTicketId']]);
        }

        $this->_updatePromotions(array_column($tickets, 'id', 'legacyTicketId'));

        // Perform cleanups at the end, once all is done
        $this->dropColumn('{{%events_events}}', 'allDay');
        $this->dropColumn('{{%events_events}}', 'startDate');
        $this->dropColumn('{{%events_events}}', 'endDate');

        $this->dropColumn('{{%events_event_types}}', 'hasTitleField');
        $this->dropColumn('{{%events_event_types}}', 'titleLabel');
        $this->dropColumn('{{%events_event_types}}', 'titleFormat');
        $this->dropColumn('{{%events_event_types}}', 'hasTickets');

        // Keep for legacy
        // $this->dropColumn('{{%events_purchased_tickets}}', 'ticketSku');

        // Clear out data caches, some element titles don't play well otherwise
        Craft::$app->getCache()->flush();

        return true;
    }

    public function safeDown(): bool
    {
        echo "m240921_000000_events3 cannot be reverted.\n";

        return false;
    }

    private function getEventFieldLayout(?FieldLayout $fieldLayout = null): FieldLayout
    {
        if (!$fieldLayout) {
            $fieldLayout = new FieldLayout([
                'type' => Event::class,
            ]);

            // Populate the field layout
            $tab1 = new FieldLayoutTab(['name' => 'Content']);
            $tab1->setLayout($fieldLayout);

            $tab1->setElements([
                Craft::createObject([
                    'class' => LayoutFields\EventTitleField::class,
                ]),
                Craft::createObject([
                    'class' => LayoutFields\SessionsField::class,
                ]),
                Craft::createObject([
                    'class' => LayoutFields\TicketTypesField::class,
                ]),
                Craft::createObject([
                    'class' => LayoutFields\TicketsField::class,
                ]),
                Craft::createObject([
                    'class' => LayoutFields\PurchasedTicketsField::class,
                ]),
            ]);

            $fieldLayout->setTabs([$tab1]);
        } else {
            $firstTab = $fieldLayout->getTabs()[0];

            $firstTab->setElements(array_merge($firstTab->getElements(), [
                Craft::createObject([
                    'class' => LayoutFields\TicketsField::class,
                ]),
                Craft::createObject([
                    'class' => LayoutFields\PurchasedTicketsField::class,
                ]),
            ]));
        }

        return $fieldLayout;
    }

    private function getSessionFieldLayout(): FieldLayout
    {
        $fieldLayout = new FieldLayout([
            'type' => Session::class,
        ]);

        // Populate the field layout
        $tab1 = new FieldLayoutTab(['name' => 'Content']);
        $tab1->setLayout($fieldLayout);

        $tab1->setElements([
            Craft::createObject([
                'class' => LayoutFields\SessionStartDateTimeField::class,
            ]),
            Craft::createObject([
                'class' => LayoutFields\SessionEndDateTimeField::class,
            ]),
            Craft::createObject([
                'class' => LayoutFields\SessionAllDayField::class,
            ]),
            Craft::createObject([
                'class' => LayoutFields\SessionFrequencyField::class,
            ]),
            Craft::createObject([
                'class' => LayoutFields\PurchasedTicketsField::class,
            ]),
        ]);

        $fieldLayout->setTabs([$tab1]);

        return $fieldLayout;
    }

    /**
     * Renames a table and gives its foreign keys new names. MySQL needs those to be unique in the whole database, so if the
     * upgrade failed later on, Craft's backup couldn't create the old table again while this one still used them.
     */
    private function _renameTable(string $table, string $newName): void
    {
        if (!$this->db->getIsMysql()) {
            $this->renameTable($table, $newName);

            return;
        }

        $foreignKeys = $this->db->getSchema()->getTableForeignKeys($table, true);

        foreach ($foreignKeys as $foreignKey) {
            $this->dropForeignKey($foreignKey->name, $table);
        }

        $this->renameTable($table, $newName);

        // These were already in place, so there's no need for MySQL to check every row again
        $this->db->createCommand()->checkIntegrity(false)->execute();

        try {
            foreach ($foreignKeys as $foreignKey) {
                $this->addForeignKey(null, $newName, $foreignKey->columnNames, $foreignKey->foreignTableName, $foreignKey->foreignColumnNames, $foreignKey->onDelete, $foreignKey->onUpdate);
            }
        } finally {
            $this->db->createCommand()->checkIntegrity(true)->execute();
        }
    }

    private function getTicketTypeFieldLayout(): FieldLayout
    {
        $fieldLayout = new FieldLayout([
            'type' => TicketType::class,
        ]);

        // Populate the field layout
        $tab1 = new FieldLayoutTab(['name' => 'Content']);
        $tab1->setLayout($fieldLayout);

        $tab1->setElements([
            Craft::createObject([
                'class' => LayoutFields\TicketTypeTitleField::class,
            ]),
            Craft::createObject([
                'class' => LayoutFields\TicketTypeCapacityField::class,
            ]),
            Craft::createObject([
                'class' => LayoutFields\TicketTypePriceField::class,
            ]),
            Craft::createObject([
                'class' => LayoutFields\PurchasedTicketsField::class,
            ]),
        ]);

        $fieldLayout->setTabs([$tab1]);

        return $fieldLayout;
    }

    private function _mergeCustomFields(FieldLayout $fieldLayout, FieldLayout $legacyFieldLayout, bool $isFirst): void
    {
        $firstTab = $fieldLayout->getTabs()[0] ?? null;

        if (!$firstTab) {
            return;
        }

        $legacyElements = [];
        $newElements = [];

        foreach ($legacyFieldLayout->getCustomFieldElements() as $legacyElement) {
            $legacyElements[$legacyElement->getField()->handle] = $legacyElement;
        }

        // Only keep a field required if it was for every ticket type, or the ones that never had it couldn't be saved
        foreach ($fieldLayout->getCustomFieldElements() as $element) {
            $handle = $element->getField()->handle;
            $element->required = $element->required && ($legacyElements[$handle]->required ?? false);
            unset($legacyElements[$handle]);
        }

        // Clone the ones that aren't there yet, as other event types can use the same legacy field layout
        foreach ($legacyElements as $legacyElement) {
            $element = clone $legacyElement;
            $element->required = $element->required && $isFirst;
            $newElements[] = $element;
        }

        $firstTab->setElements(array_merge($firstTab->getElements(), $newElements));

        Craft::$app->getFields()->saveLayout($fieldLayout);
    }

    private function _dropAllForeignKeysOnTable(string $tableName): void
    {
        $schema = $this->db->getSchema();
        $schema->refresh();
        $table = $schema->getTableSchema($schema->getRawTableName($tableName));

        foreach ($table?->foreignKeys ?? [] as $foreignKey) {
            $columns = array_keys($foreignKey);
            array_shift($columns);
            $this->dropForeignKeyIfExists($tableName, $columns);
        }
    }

    /**
     * Saving a new ticket type copies its primary site content to the event's other sites. Replace the title and any
     * translatable fields there with what the legacy ticket and type had on each site.
     */
    private function _updateTranslations(TicketType $ticketType, array $legacyTicket): void
    {
        $siteTicketTypes = TicketType::find()
            ->id($ticketType->id)
            ->siteId(['not', $ticketType->siteId])
            ->status(null)
            ->all();

        foreach ($siteTicketTypes as $siteTicketType) {
            $legacyElements = array_filter([
                LegacyTicket::find()->id($legacyTicket['id'])->siteId($siteTicketType->siteId)->trashed(null)->one(),
                LegacyTicketType::find()->id($legacyTicket['typeId'])->siteId($siteTicketType->siteId)->trashed(null)->one(),
            ]);

            if (!$legacyElements) {
                continue;
            }

            $oldContent = [$siteTicketType->title, $siteTicketType->getSerializedFieldValues()];
            $siteTicketType->title = end($legacyElements)->title ?? $siteTicketType->title;

            foreach ($siteTicketType->getFieldLayout()?->getCustomFields() ?? [] as $field) {
                // Matrix entries belong to their ticket, and have their own rules for which sites they're on
                if ($field instanceof Matrix || !$field->getIsTranslatable($siteTicketType)) {
                    continue;
                }

                $value = null;

                foreach ($legacyElements as $legacyElement) {
                    if ($legacyElement->getFieldLayout()?->getFieldByHandle($field->handle)) {
                        $value ??= $legacyElement->getFieldValue($field->handle);
                    }
                }

                $siteTicketType->setFieldValue($field->handle, $value);
            }

            // Events 2 already had this content, so don't let validation stop the upgrade
            if ([$siteTicketType->title, $siteTicketType->getSerializedFieldValues()] !== $oldContent) {
                if (!Craft::$app->getElements()->saveElement($siteTicketType, false, false)) {
                    throw new Exception(Json::encode($siteTicketType->getErrors()));
                }
            }
        }
    }

    private function _dropAllIndexesOnTable(string $tableName): void
    {
        foreach ($this->db->getSchema()->findIndexes($tableName) as $indexName => $index) {
            $this->dropIndex($indexName, $tableName);
        }
    }

    /**
     * Moves Commerce discounts and sales that are limited to certain tickets to the new ones, by legacy ticket ID.
     */
    private function _updatePromotions(array $ticketIds): void
    {
        foreach (['{{%commerce_discount_purchasables}}', '{{%commerce_sale_purchasables}}'] as $table) {
            $purchasableIds = (new Query())->select(['purchasableId'])->distinct()->from($table)->column();

            foreach (array_intersect_key($ticketIds, array_flip($purchasableIds)) as $legacyTicketId => $ticketId) {
                $this->update($table, ['purchasableId' => $ticketId], ['purchasableId' => $legacyTicketId]);
            }
        }

        // Commerce also keeps a discount's IDs in a column
        $discounts = (new Query())
            ->select(['id', 'purchasableIds'])
            ->from('{{%commerce_discounts}}')
            ->where(['not', ['purchasableIds' => null]])
            ->pairs();

        foreach ($discounts as $discountId => $purchasableIds) {
            $oldIds = Json::decodeIfJson($purchasableIds) ?: [];
            $newIds = array_map(fn($id) => (int)($ticketIds[$id] ?? $id), $oldIds);

            if ($newIds != $oldIds) {
                $this->update('{{%commerce_discounts}}', ['purchasableIds' => Json::encode($newIds)], ['id' => $discountId]);
            }
        }
    }

    /**
     * Tax and shipping categories were set on each legacy ticket type, and are now set once for the whole event type. Keep the
     * one its tickets used. If they used different ones, only an admin can say which is right, so leave the store's default.
     */
    private function _updateCategories(array $eventType): void
    {
        foreach (['taxCategoryId' => 'tax', 'shippingCategoryId' => 'shipping'] as $column => $label) {
            $categoryIds = (new Query())
                ->select(["ticketTypes.$column"])
                ->distinct()
                ->from(['tickets' => '{{%events_legacy_tickets}}'])
                ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[tickets.id]]')
                ->innerJoin(['ticketTypes' => '{{%events_legacy_ticket_types}}'], '[[ticketTypes.id]] = [[tickets.typeId]]')
                ->innerJoin(['events' => '{{%events_events}}'], '[[events.id]] = [[tickets.eventId]]')
                ->where(['events.typeId' => $eventType['id'], 'elements.dateDeleted' => null])
                ->column();

            if (count($categoryIds) === 1) {
                $this->update('{{%events_event_types}}', [$column => $categoryIds[0]], ['id' => $eventType['id']]);
            } elseif ($categoryIds) {
                $message = "The tickets for the “{$eventType['name']}” event type used different $label categories in Events 2 (past and disabled events count too). Event types can only have one, so they now use the store’s default $label category. Check the event type’s settings before selling tickets.";

                echo "    > $message\n";
                Craft::warning($message, __METHOD__);
            }
        }
    }
}
