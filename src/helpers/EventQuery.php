<?php
namespace verbb\events\helpers;

use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\integrations\mcp\McpSupport;

use craft\controllers\ElementIndexesController;
use craft\controllers\ElementSearchController;
use craft\helpers\Component;
use craft\helpers\Db;
use craft\helpers\ElementHelper;

use yii\base\ActionEvent;
use yii\base\Event;
use yii\db\Schema;

class EventQuery
{
    // Static Methods
    // =========================================================================

    public static function registerRequestHandlers(): void
    {
        foreach ([ElementIndexesController::class, ElementSearchController::class] as $controllerClass) {
            Event::on($controllerClass, $controllerClass::EVENT_BEFORE_ACTION, [self::class, 'cleanseRequestCriteria']);
        }
    }

    public static function cleanseRequestCriteria(ActionEvent $event): void
    {
        $request = $event->sender->request;
        $isSearch = $event->sender instanceof ElementSearchController;
        $elementType = $isSearch ? $request->getBodyParam('elementType') : $request->getParam('elementType');

        if (!is_string($elementType) || (!is_a($elementType, Ticket::class, true) && !is_a($elementType, TicketType::class, true) && !is_a($elementType, Session::class, true))) {
            return;
        }

        $params = $request->getBodyParams();

        // Clean only submitted criteria, leaving trusted PHP/Twig query configuration intact.
        foreach ($isSearch ? ['criteria'] : ['baseCriteria', 'criteria'] as $key) {
            if (is_array($params[$key] ?? null) && is_array($params[$key]['hasEvent'] ?? null)) {
                $params[$key]['hasEvent'] = ElementHelper::cleanseQueryCriteria($params[$key]['hasEvent']);
            }
        }

        $request->setBodyParams($params);
    }

    /**
     * Returns criteria for the event query of a `hasEvent` param. An MCP client chooses its own, so those are cleaned
     * like submitted criteria. Anything else comes from trusted PHP and Twig, which can use raw query parts.
     */
    public static function getEventCriteria(array $criteria): array
    {
        return McpSupport::isMcpRequest() ? Component::cleanseConfig(ElementHelper::cleanseQueryCriteria($criteria)) : $criteria;
    }

    /**
     * Parses a param for a number column where blank and 0 mean different things. With no column type, Craft also looks for
     * an empty string on MySQL, which is equal to 0 there. `Db::parseNumericParam()` doesn't, but throws an exception for
     * values such as `50+` that have always worked. A date column isn't compared with an empty string, and is otherwise
     * treated the same as having no column type.
     */
    public static function parseNumberParam(string $column, mixed $value): ?array
    {
        return Db::parseParam($column, $value, columnType: Schema::TYPE_DATETIME);
    }
}
