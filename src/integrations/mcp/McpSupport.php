<?php
namespace verbb\events\integrations\mcp;

use verbb\events\elements\TicketType;
use verbb\events\elements\db\EventQuery;
use verbb\events\elements\db\PurchasedTicketQuery;
use verbb\events\elements\db\SessionQuery;
use verbb\events\elements\db\TicketQuery;
use verbb\events\elements\db\TicketTypeQuery;
use verbb\events\helpers\ElementIndexPermissions;

use Craft;
use craft\controllers\McpController;
use craft\console\controllers\McpController as ConsoleMcpController;
use craft\elements\db\ElementQuery;
use craft\events\AuthorizationCheckEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\mcp\elements\ElementAdapterRegistry;
use craft\services\Elements;
use craft\services\Mcp;

use yii\base\Event;

/**
 * Registers Events with Craft’s MCP server (Craft 5.12+) and keeps MCP requests within Events’ permissions.
 */
class McpSupport
{
    // Static Methods
    // =========================================================================

    public static function register(): void
    {
        // Craft's MCP server arrived in 5.12, after Events' minimum Craft version.
        if (!class_exists(ElementAdapterRegistry::class)) {
            return;
        }

        // Ticketing needs Commerce. Decide when Craft collects capabilities, after every plugin has loaded.
        Event::on(ElementAdapterRegistry::class, ElementAdapterRegistry::EVENT_REGISTER_ADAPTERS, function(RegisterComponentTypesEvent $event) {
            $event->types[] = EventMcpAdapter::class;
            $event->types[] = SessionMcpAdapter::class;

            if (self::commerceAvailable()) {
                $event->types[] = TicketTypeMcpAdapter::class;
            }
        });

        Event::on(Mcp::class, Mcp::EVENT_REGISTER_CAPABILITY_TYPES, function(RegisterComponentTypesEvent $event) {
            $event->types[] = EventMcpTools::class;

            if (self::commerceAvailable()) {
                $event->types[] = TicketMcpTools::class;
            }
        });

        Event::on(ElementQuery::class, ElementQuery::EVENT_AFTER_PREPARE, [self::class, 'applyQueryBoundary']);

        // Ticket types are read-only through MCP, including Craft's generic restore tool, which no adapter can refuse.
        foreach ([Elements::EVENT_AUTHORIZE_SAVE, Elements::EVENT_AUTHORIZE_DELETE] as $eventName) {
            Event::on(Elements::class, $eventName, function(AuthorizationCheckEvent $event) {
                if ($event->element instanceof TicketType && self::isMcpRequest()) {
                    $event->authorized = false;
                }
            });
        }
    }

    public static function isMcpRequest(): bool
    {
        $controller = Craft::$app->controller;

        return $controller instanceof McpController || $controller instanceof ConsoleMcpController;
    }

    public static function commerceAvailable(): bool
    {
        return Craft::$app->getPlugins()->isPluginEnabled('commerce');
    }

    /**
     * Limits Events queries made for MCP clients to what the acting user can view, so paging reports honest counts.
     *
     * Element adapters mark their list queries with `restrictElementIndex()`, which applies wherever the query runs.
     * Craft’s search tool reaches every element type and filters results only after paging, so on MCP requests,
     * Events queries with a search term are restricted too.
     */
    public static function applyQueryBoundary(Event $event): void
    {
        $query = $event->sender;

        if ($query instanceof EventQuery || $query instanceof SessionQuery || $query instanceof TicketTypeQuery || $query instanceof TicketQuery) {
            if (self::_isMcpSearch($query)) {
                ElementIndexPermissions::restrictQuery($query);
            }

            // Control panel requests apply the scope through ElementIndexPermissions already.
            if (!Craft::$app->getRequest()->getIsCpRequest()) {
                $query->applyElementIndexScope();
            }

            return;
        }

        if ($query instanceof PurchasedTicketQuery && self::_isMcpSearch($query) && !Craft::$app->getUser()->checkPermission('events-viewPurchasedTickets')) {
            $query->subQuery->andWhere('0 = 1');
        }
    }


    // Private Methods
    // =========================================================================

    private static function _isMcpSearch(ElementQuery $query): bool
    {
        return $query->search !== null && $query->search !== '' && self::isMcpRequest();
    }
}
