<?php
namespace verbb\events\controllers;

use verbb\events\elements\Session;
use verbb\events\helpers\ElementIndexPermissions;

use Craft;
use craft\elements\db\ElementQueryInterface;

use yii\web\Response;

class ElementIndexesController extends \craft\controllers\ElementIndexesController
{
    // Public Methods
    // =========================================================================

    public function actionPerformAction(): ?Response
    {
        $response = parent::actionPerformAction();

        // Without a response, Craft loads the page the form was posted from, with the action's error. When recurring
        // sessions are deleted from a session's edit page, that session can be gone while another couldn't be deleted,
        // so go to its event instead.
        if ($response === null && $this->elementType === Session::class) {
            $sessionId = $this->request->getBodyParam('sessionId');

            if ($sessionId && !Craft::$app->getElements()->getElementById((int)$sessionId, Session::class, '*')) {
                return $this->redirectToPostedUrl();
            }
        }

        return $response;
    }


    // Protected Methods
    // =========================================================================

    protected function elementQuery(): ElementQueryInterface
    {
        $query = parent::elementQuery();
        ElementIndexPermissions::restrictQuery($query);

        if (isset($this->unfilteredElementQuery)) {
            ElementIndexPermissions::restrictQuery($this->unfilteredElementQuery);
        }

        return $query;
    }
}
