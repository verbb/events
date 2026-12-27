<?php
namespace verbb\events;

use verbb\events\base\PluginTrait;
use verbb\events\elements\Event as EventElement;
use verbb\events\elements\LegacyTicket;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\gql\interfaces\EventInterface;
use verbb\events\gql\interfaces\PurchasedTicketInterface;
use verbb\events\gql\interfaces\SessionInterface;
use verbb\events\gql\interfaces\TicketTypeInterface;
use verbb\events\gql\interfaces\TicketInterface;
use verbb\events\gql\queries\EventQuery;
use verbb\events\gql\queries\PurchasedTicketQuery;
use verbb\events\gql\queries\SessionQuery;
use verbb\events\gql\queries\TicketTypeQuery;
use verbb\events\gql\queries\TicketQuery;
use verbb\events\helpers\ProjectConfigData;
use verbb\events\helpers\TicketFormats;
use verbb\events\helpers\ElementIndexPermissions;
use verbb\events\helpers\GqlRelations;
use verbb\events\helpers\NestedElementPermissions;
use verbb\events\helpers\TicketTypePermissions;
use verbb\events\helpers\TicketCapacity;
use verbb\events\helpers\TicketLineItems;
use verbb\events\helpers\TicketPurchasableStoreSync;
use verbb\events\helpers\EventQuery as EventQueryHelper;
use verbb\events\fields\Events as EventsField;
use verbb\events\fieldlayoutelements as LayoutFields;
use verbb\events\integrations\mcp\McpSupport;
use verbb\events\integrations\feedme\Event as FeedMeEvent;
use verbb\events\integrations\seomatic\Event as SeomaticEvent;
use verbb\events\integrations\seomatic\EventLegacy as SeomaticLegacyEvent;
use verbb\events\models\Settings;
use verbb\events\services\EventTypes;
use verbb\events\variables\EventsVariable;

use Craft;
use craft\base\Plugin;
use craft\console\Application as ConsoleApplication;
use craft\console\Controller as ConsoleController;
use craft\console\controllers\ResaveController;
use craft\controllers\ElementIndexesController;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\events\DefineConsoleActionsEvent;
use craft\events\DefineFieldLayoutFieldsEvent;
use craft\events\ElementEvent;
use craft\events\PluginEvent;
use craft\events\RebuildConfigEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterGqlQueriesEvent;
use craft\events\RegisterGqlSchemaComponentsEvent;
use craft\enums\CmsEdition;
use craft\events\RegisterGqlTypesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\helpers\UrlHelper;
use craft\models\FieldLayout;
use craft\services\Elements;
use craft\services\Fields;
use craft\services\Gc;
use craft\services\Gql;
use craft\services\Plugins;
use craft\services\ProjectConfig;
use craft\services\Sites;
use craft\services\UserPermissions;
use craft\web\UrlManager;
use craft\web\twig\variables\CraftVariable;

use craft\commerce\controllers\OrdersController;
use craft\commerce\elements\Order;
use craft\commerce\events\ModifyPurchasablesTableQueryEvent;
use craft\commerce\events\PurchasableAvailableEvent;
use craft\commerce\events\OrderStatusEvent;
use craft\commerce\events\ProcessPaymentEvent;
use craft\commerce\events\StoreEvent;
use craft\commerce\services\Emails;
use craft\commerce\services\OrderHistories;
use craft\commerce\services\Payments;
use craft\commerce\services\Purchasables;
use craft\commerce\services\Stores;

use yii\base\ActionEvent;
use yii\base\Event;
use yii\queue\Queue;

use fostercommerce\klaviyoconnect\services\Track;
use fostercommerce\klaviyoconnect\models\EventProperties;

use craft\feedme\events\RegisterFeedMeElementsEvent;
use craft\feedme\services\Elements as FeedMeElements;

use nystudio107\seomatic\services\SeoElements;

use Exception;
use Throwable;

class Events extends Plugin
{
    // Properties
    // =========================================================================

    public bool $hasCpSection = true;
    public bool $hasCpSettings = true;
    public string $schemaVersion = '1.2.7';
    public string $minVersionRequired = '1.4.20';


    // Traits
    // =========================================================================

    use PluginTrait;


    // Public Methods
    // =========================================================================

    public function init(): void
    {
        parent::init();

        self::$plugin = $this;

        EventQueryHelper::registerRequestHandlers();
        TicketTypePermissions::registerRequestHandlers();

        $this->_registerFieldTypes();
        $this->_registerEventHandlers();
        $this->_registerProjectConfigEventHandlers();
        $this->_registerVariables();
        $this->_registerElementTypes();
        $this->_registerPurchasableTypes();
        $this->_registerFieldLayoutElements();
        $this->_registerGraphQl();
        $this->_registerGarbageCollection();

        McpSupport::register();

        if (Craft::$app->getRequest()->getIsCpRequest()) {
            // Craft has set this to the signed-in user's language. Order emails and PDFs can switch it later.
            TicketFormats::$requestLanguage = Craft::$app->language;

            ElementIndexPermissions::registerRequestHandlers();
            $this->_registerCpRoutes();
            $this->_registerElementIndexPermissions();
            $this->_registerTemplateHooks();
        }

        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            $this->_registerResaveCommand();
        }

        if (Craft::$app->edition !== CmsEdition::Solo) {
            $this->_registerPermissions();
        }
    }

    public function getPluginName(): string
    {
        return Craft::t('events', $this->getSettings()->pluginName);
    }

    public function getSettingsResponse(): mixed
    {
        return Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('events/settings'));
    }

    public function getCpNavItem(): ?array
    {
        $nav = parent::getCpNavItem();

        $nav['label'] = $this->getPluginName();

        $nav['subnav']['events'] = [
            'label' => Craft::t('events', 'Events'),
            'url' => 'events/events',
        ];

        if (Craft::$app->getUser()->checkPermission('events-viewPurchasedTickets')) {
            $nav['subnav']['purchasedTickets'] = [
                'label' => Craft::t('events', 'Purchased Tickets'),
                'url' => 'events/purchased-tickets',
            ];
        }

        if (Craft::$app->getUser()->getIsAdmin() && Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            $nav['subnav']['eventTypes'] = [
                'label' => Craft::t('events', 'Event Types'),
                'url' => 'events/event-types',
            ];

            $nav['subnav']['settings'] = [
                'label' => Craft::t('events', 'Settings'),
                'url' => 'events/settings',
            ];
        }

        return $nav;
    }


    // Protected Methods
    // =========================================================================

    protected function createSettingsModel(): Settings
    {
        return new Settings();
    }


    // Private Methods
    // =========================================================================

    private function _registerCpRoutes(): void
    {
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, function(RegisterUrlRulesEvent $event) {
            $event->rules['events'] = 'events/events/landing';
            $event->rules['events/events'] = 'events/events/index';
            $event->rules['events/events/<eventTypeHandle:{handle}>'] = 'events/events/index';
            $event->rules['events/events/<eventType:{handle}>/new'] = 'events/events/create';
            $event->rules['events/events/<eventTypeHandle:{handle}>/<elementId:\d+><slug:(?:-[^\/]*)?>'] = 'elements/edit';
            $event->rules['events/events/<eventTypeHandle:{handle}>/<elementId:\d+><slug:(?:-[^\/]*)?>/revisions'] = 'elements/revisions';

            $event->rules['events/events/<eventId:\d+>/ticket-update-status'] = 'events/events/ticket-update-status';

            $event->rules['events/sessions/<elementId:\d+>'] = 'elements/edit';
            $event->rules['events/ticket-types/<elementId:\d+>'] = 'elements/edit';

            $event->rules['events/purchased-tickets'] = 'events/purchased-tickets';
            $event->rules['events/purchased-tickets/<purchasedTicketId:\d+>'] = 'events/purchased-tickets/edit';

            $event->rules['events/event-types/new'] = 'events/event-types/edit';
            $event->rules['events/event-types/<eventTypeId:\d+>'] = 'events/event-types/edit';

            $event->rules['events/settings'] = 'events/settings/index';
            $event->rules['events/settings/<settingsNavItem:{handle}>'] = 'events/settings/index';
        });
    }

    private function _registerTemplateHooks(): void
    {
        // Purchased tickets are only issued when an order completes, so editing a completed order's ticket line items in
        // Commerce's order editor doesn't add or cancel any. Warn staff in the sidebar, which is in view while they edit
        // line items (Commerce has no hook inside its line items).
        Craft::$app->getView()->hook('cp.commerce.order.edit.details', static function(array &$context): string {
            $order = $context['order'] ?? null;

            if (!$order instanceof Order || !$order->isCompleted || !$order->id) {
                return '';
            }

            $hasTickets = PurchasedTicket::find()->orderId($order->id)->status(null)->exists()
                || array_filter($order->getLineItems(), static fn($lineItem) => TicketLineItems::getTicket($lineItem) !== null);

            if (!$hasTickets) {
                return '';
            }

            return Craft::$app->getView()->renderTemplate('events/purchased-tickets/_order-notice', [
                'order' => $order,
                'canViewPurchasedTickets' => Craft::$app->getUser()->checkPermission('events-viewPurchasedTickets'),
            ]);
        });
    }

    private function _registerElementTypes(): void
    {
        Event::on(Elements::class, Elements::EVENT_REGISTER_ELEMENT_TYPES, function(RegisterComponentTypesEvent $event): void {
            $event->types[] = EventElement::class;
            $event->types[] = PurchasedTicket::class;
            $event->types[] = Session::class;
            $event->types[] = Ticket::class;
            $event->types[] = TicketType::class;
        });
    }

    private function _registerElementIndexPermissions(): void
    {
        Event::on(ElementIndexesController::class, ElementIndexesController::EVENT_BEFORE_ACTION, function(ActionEvent $event): void {
            if (Craft::$app->getUser()->getIsGuest()) {
                return;
            }

            $elementType = $event->sender->request->getParam('elementType');

            if (is_string($elementType) && is_a($elementType, PurchasedTicket::class, true)) {
                $event->sender->requirePermission('events-viewPurchasedTickets');
            }
        });
    }

    private function _registerFieldTypes(): void
    {
        Event::on(Fields::class, Fields::EVENT_REGISTER_FIELD_TYPES, function(RegisterComponentTypesEvent $event): void {
            $event->types[] = EventsField::class;
        });
    }

    private function _registerPurchasableTypes(): void
    {
        Event::on(Purchasables::class, Purchasables::EVENT_REGISTER_PURCHASABLE_ELEMENT_TYPES, function(RegisterComponentTypesEvent $event): void {
            $event->types[] = Ticket::class;
        });
    }

    private function _registerPermissions(): void
    {
        Event::on(UserPermissions::class, UserPermissions::EVENT_REGISTER_PERMISSIONS, function(RegisterUserPermissionsEvent $event): void {
            $eventTypes = $this->getEventTypes()->getAllEventTypes();

            $eventTypePermissions = [];

            // Say what else these need on the versions of Craft that ask for it
            $requiresOwner = NestedElementPermissions::requiresOwner();
            $sessionsInfo = $requiresOwner ? Craft::t('events', 'Creating, editing and deleting sessions of existing events also needs “Edit events”.') : null;
            $ticketTypesInfo = $requiresOwner ? Craft::t('events', 'Creating, editing and deleting ticket types of existing events also needs “Edit events”.') : null;

            foreach ($eventTypes as $eventType) {
                $suffix = ':' . $eventType->uid;

                $eventTypePermissions['events-viewEvents' . $suffix] = [
                    'label' => Craft::t('events', 'View “{type}” events', ['type' => $eventType->name]),
                    'nested' => [
                        "events-createEvents$suffix" => [
                            'label' => Craft::t('events', 'Create events'),
                        ],
                        "events-editEvents$suffix" => [
                            'label' => Craft::t('events', 'Edit events'),
                        ],
                        "events-deleteEvents$suffix" => [
                            'label' => Craft::t('events', 'Delete events'),
                        ],
                        "events-viewSessions$suffix" => [
                            'label' => Craft::t('events', 'View sessions'),
                            'info' => $sessionsInfo,
                            'nested' => [
                                "events-createSessions$suffix" => [
                                    'label' => Craft::t('events', 'Create sessions'),
                                ],
                                "events-editSessions$suffix" => [
                                    'label' => Craft::t('events', 'Edit sessions'),
                                ],
                                "events-deleteSessions$suffix" => [
                                    'label' => Craft::t('events', 'Delete sessions'),
                                ],
                            ],
                        ],
                        "events-viewTicketTypes$suffix" => [
                            'label' => Craft::t('events', 'View ticket types'),
                            'info' => $ticketTypesInfo,
                            'nested' => [
                                "events-createTicketTypes$suffix" => [
                                    'label' => Craft::t('events', 'Create ticket types'),
                                ],
                                "events-editTicketTypes$suffix" => [
                                    'label' => Craft::t('events', 'Edit ticket types'),
                                ],
                                "events-deleteTicketTypes$suffix" => [
                                    'label' => Craft::t('events', 'Delete ticket types'),
                                ],
                            ],
                        ],
                    ],
                ];
            }

            $event->permissions[] = [
                'heading' => Craft::t('events', 'Events'),
                'permissions' => $eventTypePermissions + [
                    'events-viewPurchasedTickets' => [
                        'label' => Craft::t('events', 'View purchased tickets'),
                        'nested' => [
                            'events-editPurchasedTickets' => [
                                'label' => Craft::t('events', 'Edit purchased tickets'),
                            ],
                            'events-deletePurchasedTickets' => [
                                'label' => Craft::t('events', 'Delete purchased tickets'),
                            ],
                        ],
                    ],
                    'events-checkInTickets' => ['label' => Craft::t('events', 'Check in purchased tickets')],
                ],
            ];
        });
    }

    private function _registerVariables(): void
    {
        Event::on(CraftVariable::class, CraftVariable::EVENT_INIT, function(Event $event) {
            $event->sender->set('events', EventsVariable::class);
        });
    }

    private function _registerProjectConfigEventHandlers(): void
    {
        $projectConfigService = Craft::$app->getProjectConfig();

        $eventTypeService = $this->getEventTypes();
        $projectConfigService->onAdd(EventTypes::CONFIG_EVENTTYPES_KEY . '.{uid}', [$eventTypeService, 'handleChangedEventType'])
            ->onUpdate(EventTypes::CONFIG_EVENTTYPES_KEY . '.{uid}', [$eventTypeService, 'handleChangedEventType'])
            ->onRemove(EventTypes::CONFIG_EVENTTYPES_KEY . '.{uid}', [$eventTypeService, 'handleDeletedEventType']);
        Event::on(Sites::class, Sites::EVENT_AFTER_DELETE_SITE, [$eventTypeService, 'pruneDeletedSite']);

        Event::on(ProjectConfig::class, ProjectConfig::EVENT_REBUILD, function(RebuildConfigEvent $event) {
            $event->config['events'] = ProjectConfigData::rebuildProjectConfig();
        });
    }

    private function _registerEventHandlers(): void
    {
        Event::on(Sites::class, Sites::EVENT_AFTER_SAVE_SITE, [$this->getEventTypes(), 'afterSaveSiteHandler']);
        Event::on(Sites::class, Sites::EVENT_AFTER_SAVE_SITE, [$this->getEvents(), 'afterSaveSiteHandler']);

        // Purchase counts are memoised for availability checks. Drop them whenever the data behind them may have
        // changed: an Events element write, or a new queue job in a long-running worker.
        $clearCounts = fn() => $this->getPurchasedTickets()->clearCountCaches();

        foreach ([Elements::EVENT_AFTER_SAVE_ELEMENT, Elements::EVENT_AFTER_DELETE_ELEMENT, Elements::EVENT_AFTER_RESTORE_ELEMENT] as $eventName) {
            Event::on(Elements::class, $eventName, static function(ElementEvent $event) use ($clearCounts): void {
                if ($event->element instanceof PurchasedTicket || $event->element instanceof Ticket || $event->element instanceof TicketType || $event->element instanceof Session || $event->element instanceof EventElement) {
                    $clearCounts();
                }
            });
        }

        Event::on(Queue::class, Queue::EVENT_BEFORE_EXEC, $clearCounts);
        Event::on(Queue::class, Queue::EVENT_AFTER_ERROR, [$this->getEventTicketUpdates(), 'onJobError']);

        // Exclude legacy ticket elements from the order editor purchasable picker, and tickets whose
        // event/session/type is missing, trashed, disabled, or not enabled for the order site.
        $pickerSiteId = null;

        Event::on(OrdersController::class, OrdersController::EVENT_MODIFY_PURCHASABLES_TABLE_QUERY, static function(ModifyPurchasablesTableQueryEvent $event) use (&$pickerSiteId): void {
            $event->query->andWhere(['not', ['elements.type' => LegacyTicket::class]]);

            $siteId = Craft::$app->getRequest()->getQueryParam('siteId');

            if (!$siteId) {
                return;
            }

            $pickerSiteId = (int)$siteId;

            // Commerce only lists purchasables that are on the order's site. Tickets aren't localized, so they're only ever on
            // the primary one, and the check below is what decides which sites they're sold on.
            foreach ($event->query->join ?? [] as $i => $join) {
                if (is_array($join[1]) && isset($join[1]['es'])) {
                    $event->query->join[$i][2] = [
                        'or',
                        ['and', ['not', ['elements.type' => Ticket::class]], $join[2] ?? []],
                        [
                            'and',
                            '[[es.elementId]] = [[purchasables.id]]',
                            ['elements.type' => Ticket::class, 'es.siteId' => Craft::$app->getSites()->getPrimarySite()->id],
                        ],
                    ];
                }
            }

            $eventsTickets = '{{%events_tickets}}';
            $validParentsQuery = (new Query())
                ->from(['et' => $eventsTickets])
                ->innerJoin(['evt' => CraftTable::ELEMENTS], [
                    'and',
                    '[[evt.id]] = [[et.eventId]]',
                    ['evt.dateDeleted' => null],
                    ['evt.enabled' => true],
                ])
                ->innerJoin(['evtEs' => CraftTable::ELEMENTS_SITES], [
                    'and',
                    '[[evtEs.elementId]] = [[evt.id]]',
                    ['evtEs.siteId' => $siteId],
                    ['evtEs.enabled' => true],
                ])
                ->innerJoin(['sess' => CraftTable::ELEMENTS], [
                    'and',
                    '[[sess.id]] = [[et.sessionId]]',
                    ['sess.dateDeleted' => null],
                    ['sess.enabled' => true],
                ])
                ->innerJoin(['sessEs' => CraftTable::ELEMENTS_SITES], [
                    'and',
                    '[[sessEs.elementId]] = [[sess.id]]',
                    ['sessEs.siteId' => $siteId],
                    ['sessEs.enabled' => true],
                ])
                ->innerJoin(['tty' => CraftTable::ELEMENTS], [
                    'and',
                    '[[tty.id]] = [[et.typeId]]',
                    ['tty.dateDeleted' => null],
                    ['tty.enabled' => true],
                ])
                ->innerJoin(['ttyEs' => CraftTable::ELEMENTS_SITES], [
                    'and',
                    '[[ttyEs.elementId]] = [[tty.id]]',
                    ['ttyEs.siteId' => $siteId],
                    ['ttyEs.enabled' => true],
                ])
                ->where('[[et.id]] = [[purchasables.id]]');

            $event->query->andWhere([
                'or',
                ['not', ['elements.type' => Ticket::class]],
                ['exists', $validParentsQuery],
            ]);
        });

        // Tickets are sold on the current site, which is the primary one in the control panel. An order can be for another site
        // that the event is on, so go by that one. Commerce doesn't give the picker's order, and its Add button skips tickets
        // that aren't available. This goes first, so that another plugin's handler can still make a ticket unavailable.
        Event::on(Purchasables::class, Purchasables::EVENT_PURCHASABLE_AVAILABLE, static function(PurchasableAvailableEvent $event) use (&$pickerSiteId): void {
            if (!Craft::$app->getRequest()->getIsCpRequest()) {
                return;
            }

            $siteId = $event->order ? $event->order->orderSiteId : $pickerSiteId;

            if (!$event->isAvailable && $siteId && $event->purchasable instanceof Ticket && $siteId !== Craft::$app->getSites()->getCurrentSite()->id) {
                $event->isAvailable = $event->purchasable->getIsAvailableForSite($siteId);
            }
        }, null, false);

        // Tickets are given a row for each store when they're saved, so add them for a new store.
        Event::on(Stores::class, Stores::EVENT_AFTER_SAVE_STORE, static function(StoreEvent $event): void {
            if (!$event->isNew) {
                return;
            }

            try {
                TicketPurchasableStoreSync::syncAllTicketsToNewStore($event->store->id);
            } catch (Throwable $e) {
                // Commerce is still saving the store, so an error here would leave it without its order status and project
                // config.
                self::error('Unable to add existing tickets to the new store {id}, so its catalog pricing skips them: {message}', [
                    'id' => $event->store->id,
                    'message' => $e->getMessage(),
                ]);
            }
        });

        // Validate shared capacity before synchronous or redirect payment begins.
        Event::on(Payments::class, Payments::EVENT_BEFORE_PROCESS_PAYMENT, static function(ProcessPaymentEvent $event): void {
            foreach (TicketCapacity::getOrderErrors($event->order) as $error) {
                $event->order->addError('lineItems', $error);
                $event->isValid = false;
            }
        });

        // Potentially add the PDF to an email
        Event::on(Emails::class, Emails::EVENT_BEFORE_SEND_MAIL, [$this->getTickets(), 'onBeforeSendEmail']);
        Event::on(Emails::class, Emails::EVENT_AFTER_SEND_MAIL, [$this->getTickets(), 'onAfterSendEmail']);

        // Cancel purchased tickets when an order moves to a configured status.
        Event::on(OrderHistories::class, OrderHistories::EVENT_ORDER_STATUS_CHANGE, [$this->getPurchasedTickets(), 'onOrderStatusChange']);

        // Cancel purchased tickets when an order is refunded.
        Event::on(Payments::class, Payments::EVENT_AFTER_REFUND_TRANSACTION, [$this->getPurchasedTickets(), 'onAfterRefundTransaction']);

        // Cancel purchased tickets when a completed order is deleted.
        Event::on(Order::class, Order::EVENT_BEFORE_DELETE, [$this->getPurchasedTickets(), 'onBeforeDeleteOrder']);
        Event::on(Order::class, Order::EVENT_AFTER_DELETE, [$this->getPurchasedTickets(), 'onAfterDeleteOrder']);

        // Update the search indexes of purchased tickets when their order's reference changes.
        Event::on(Order::class, Order::EVENT_BEFORE_SAVE, [$this->getPurchasedTickets(), 'onBeforeSaveOrder']);
        Event::on(Order::class, Order::EVENT_AFTER_SAVE, [$this->getPurchasedTickets(), 'onAfterSaveOrder']);

        // Ensure Commerce is installed
        Event::on(Plugins::class, Plugins::EVENT_BEFORE_INSTALL_PLUGIN, function(PluginEvent $event) {
            if ($event->plugin === $this && !Craft::$app->plugins->isPluginInstalled('commerce')) {
                throw new Exception('Events required Commerce to be installed.');
            }
        });

        if (class_exists(Track::class)) {
            Event::on(Track::class, Track::ADD_LINE_ITEM_CUSTOM_PROPERTIES, [$this->getKlaviyoConnect(), 'addLineItemCustomProperties']);
        }

        // Support Feed Me
        if (class_exists(FeedMeElements::class)) {
            Event::on(FeedMeElements::class, FeedMeElements::EVENT_REGISTER_FEED_ME_ELEMENTS, function(RegisterFeedMeElementsEvent $event) {
                $event->elements[] = FeedMeEvent::class;
            });
        }

        // Support SEOmatic
        if (class_exists(SeoElements::class)) {
            Event::on(SeoElements::class, SeoElements::EVENT_REGISTER_SEO_ELEMENT_TYPES, function(RegisterComponentTypesEvent $event) {
                $version = \Composer\InstalledVersions::getVersion('nystudio107/craft-seomatic');

                if (version_compare($version, '5.1.6', '>=')) {
                    $event->types[] = SeomaticEvent::class;
                } else {
                    $event->types[] = SeomaticLegacyEvent::class;
                }
            });
        }
    }

    private function _registerResaveCommand(): void
    {
        if (!Craft::$app instanceof ConsoleApplication) {
            return;
        }

        Event::on(ResaveController::class, ConsoleController::EVENT_DEFINE_ACTIONS, function(DefineConsoleActionsEvent $event) {
            $event->actions['events-events'] = [
                'action' => function(): int {
                    $controller = Craft::$app->controller;

                    return $controller->resaveElements(EventElement::class);
                },
                'options' => [],
                'helpSummary' => 'Re-saves Events events.',
            ];

            $event->actions['events-sessions'] = [
                'action' => function(): int {
                    $controller = Craft::$app->controller;

                    return $controller->resaveElements(Session::class);
                },
                'options' => [],
                'helpSummary' => 'Re-saves Events sessions.',
            ];

            $event->actions['events-ticket-types'] = [
                'action' => function(): int {
                    $controller = Craft::$app->controller;

                    return $controller->resaveElements(TicketType::class);
                },
                'options' => [],
                'helpSummary' => 'Re-saves Events ticket types.',
            ];

            $event->actions['events-tickets'] = [
                'action' => function(): int {
                    $controller = Craft::$app->controller;

                    // Skip tickets whose event is in the trash or gone. They're kept so a restored event gets them
                    // back, but `Ticket::init()` disables them while the event is missing, and saving would store that.
                    return $controller->resaveElements(Ticket::class, [
                        'hasEvent' => ['status' => null, 'site' => '*'],
                    ]);
                },
                'options' => [],
                'helpSummary' => 'Re-saves Events tickets.',
            ];

            $event->actions['events-purchased-tickets'] = [
                'action' => function(): int {
                    $controller = Craft::$app->controller;

                    return $controller->resaveElements(PurchasedTicket::class);
                },
                'options' => [],
                'helpSummary' => 'Re-saves Events purchased tickets.',
            ];
        });
    }

    private function _registerGarbageCollection(): void
    {
        Event::on(Gc::class, Gc::EVENT_RUN, function() {
            $retentionDays = $this->getSettings()->purchasedTicketTrashRetentionDays;

            if ($retentionDays <= 0) {
                return;
            }

            $this->getPurchasedTickets()->purgeTrashedPurchasedTickets([
                'olderThanDays' => $retentionDays,
            ]);
        });
    }

    private function _registerGraphQl(): void
    {
        // Relation fields share their visibility checks for the length of one query execution.
        Event::on(Gql::class, Gql::EVENT_BEFORE_EXECUTE_GQL_QUERY, static fn() => GqlRelations::beginQuery());
        Event::on(Gql::class, Gql::EVENT_AFTER_EXECUTE_GQL_QUERY, static fn() => GqlRelations::endQuery());

        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_TYPES, function(RegisterGqlTypesEvent $event) {
            $event->types[] = EventInterface::class;
            $event->types[] = SessionInterface::class;
            $event->types[] = TicketTypeInterface::class;
            $event->types[] = TicketInterface::class;
            $event->types[] = PurchasedTicketInterface::class;
        });

        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_QUERIES, function(RegisterGqlQueriesEvent $event) {
            $event->queries = array_merge(
                $event->queries,
                EventQuery::getQueries(),
                SessionQuery::getQueries(),
                TicketTypeQuery::getQueries(),
                TicketQuery::getQueries(),
                PurchasedTicketQuery::getQueries()
            );
        });

        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_SCHEMA_COMPONENTS, function(RegisterGqlSchemaComponentsEvent $event) {
            $eventTypes = Events::$plugin->getEventTypes()->getAllEventTypes();

            if (!empty($eventTypes)) {
                $eventLabel = Craft::t('events', 'Events');
                $purchasedTicketLabel = Craft::t('events', 'Purchased Tickets');

                foreach ($eventTypes as $eventType) {
                    $eventSuffix = 'eventsEventTypes.' . $eventType->uid;
                    $purchasedTicketSuffix = 'eventsPurchasedTickets.' . $eventType->uid;

                    $event->queries[$eventLabel][$eventSuffix . ':read'] = ['label' => Craft::t('events', 'View “{eventType}” events', ['eventType' => Craft::t('site', $eventType->name)])];
                    $event->queries[$purchasedTicketLabel][$purchasedTicketSuffix . ':read'] = ['label' => Craft::t('events', 'View “{eventType}” purchased tickets', ['eventType' => Craft::t('site', $eventType->name)])];
                    $event->queries[$purchasedTicketLabel][$purchasedTicketSuffix . ':checkIn'] = ['label' => Craft::t('events', 'View “{eventType}” purchased ticket check-in identifiers and titles', ['eventType' => Craft::t('site', $eventType->name)])];
                }
            }
        });
    }

    private function _registerFieldLayoutElements(): void
    {
        Event::on(FieldLayout::class, FieldLayout::EVENT_DEFINE_NATIVE_FIELDS, static function(DefineFieldLayoutFieldsEvent $event) {
            if ($event->sender->type === EventElement::class) {
                $event->fields[] = LayoutFields\EventTitleField::class;
                $event->fields[] = LayoutFields\SessionsField::class;
                $event->fields[] = LayoutFields\TicketTypesField::class;
                $event->fields[] = LayoutFields\TicketsField::class;
                $event->fields[] = LayoutFields\PurchasedTicketsField::class;
            }

            if ($event->sender->type === Session::class) {
                $event->fields[] = LayoutFields\SessionStartDateTimeField::class;
                $event->fields[] = LayoutFields\SessionEndDateTimeField::class;
                $event->fields[] = LayoutFields\SessionAllDayField::class;
                $event->fields[] = LayoutFields\SessionFrequencyField::class;
                $event->fields[] = LayoutFields\PurchasedTicketsField::class;
            }

            if ($event->sender->type === TicketType::class) {
                $event->fields[] = LayoutFields\TicketTypeTitleField::class;
                $event->fields[] = LayoutFields\TicketTypeCapacityField::class;
                $event->fields[] = LayoutFields\TicketTypePriceField::class;
                $event->fields[] = LayoutFields\TicketTypeAllowedQtyField::class;
                $event->fields[] = LayoutFields\TicketTypePromotableField::class;
                $event->fields[] = LayoutFields\TicketTypeSeatsPerTicketField::class;
                $event->fields[] = LayoutFields\PurchasedTicketsField::class;
            }
        });
    }

}
