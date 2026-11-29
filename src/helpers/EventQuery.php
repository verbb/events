<?php
namespace verbb\events\helpers;

use verbb\events\elements\Ticket;

use Craft;
use craft\controllers\ElementIndexesController;

use yii\base\ActionEvent;
use yii\base\Event;

class EventQuery
{
    // Static Methods
    // =========================================================================

    public static function registerRequestHandlers(): void
    {
        Event::on(ElementIndexesController::class, ElementIndexesController::EVENT_BEFORE_ACTION, [self::class, 'cleanseRequestCriteria']);
    }

    public static function cleanseRequestCriteria(ActionEvent $event): void
    {
        $request = Craft::$app->getRequest();
        $elementType = $request->getParam('elementType');

        // Only ticket queries configure a nested event query from `hasEvent`
        if (!is_string($elementType) || !is_a($elementType, Ticket::class, true)) {
            return;
        }

        $params = $request->getBodyParams();

        if (!is_array($params['criteria'] ?? null) || !is_array($params['criteria']['hasEvent'] ?? null)) {
            return;
        }

        // Craft only strips raw query keys from the top level of submitted criteria, so strip the same keys from the
        // nested event criteria. They're listed here because `ElementHelper::cleanseQueryCriteria()` needs Craft 4.17.4.
        // Trusted PHP/Twig `hasEvent` configuration is left intact.
        foreach (self::_rawQueryKeys() as $key) {
            unset($params['criteria']['hasEvent'][$key]);
        }

        if (isset($params['criteria']['hasEvent']['search']) && !is_string($params['criteria']['hasEvent']['search'])) {
            unset($params['criteria']['hasEvent']['search']);
        }

        $request->setBodyParams($params);
    }

    private static function _rawQueryKeys(): array
    {
        return [
            'where',
            'orderBy',
            'indexBy',
            'select',
            'selectOption',
            'from',
            'groupBy',
            'join',
            'having',
            'union',
            'withQueries',
            'params',
        ];
    }
}
