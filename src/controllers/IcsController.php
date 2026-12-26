<?php
namespace verbb\events\controllers;

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;

use Craft;
use craft\web\Controller;

use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;

class IcsController extends Controller
{
    // Properties
    // =========================================================================

    protected array|bool|int $allowAnonymous = true;


    // Public Methods
    // =========================================================================

    public function actionIndex(): void
    {
        $sitesService = Craft::$app->getSites();
        $urlSite = $sitesService->getCurrentSite();
        $this->_setLinkSite();
        $element = $this->_findElement();

        // An event that isn't live on the link's site might still be on the one its URL resolves to
        if (!$element && $sitesService->getCurrentSite()->id !== $urlSite->id) {
            $sitesService->setCurrentSite($urlSite);
            $element = $this->_findElement();
        }

        if (!$element) {
            throw new NotFoundHttpException('No calendar event found.');
        }

        $exportString = Events::$plugin->getIcs()->getCalendar([$element]);

        header('Content-type: text/calendar; charset=utf-8');
        header('Expires: 0');
        header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
        header('Pragma: public');
        header('Content-Length: ' . strlen($exportString));
        header('Content-Disposition: attachment; filename=' . time() . '.ics');

        echo $exportString;

        exit();
    }

    public function actionEventType(): void
    {
        $this->_setLinkSite();

        $typeId = $this->request->getParam('typeId');
        $events = Event::find()->typeId($typeId)->endDate(null)->all();

        $exportString = Events::$plugin->getIcs()->getCalendar($events);

        header('Content-type: text/calendar; charset=utf-8');
        header('Expires: 0');
        header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
        header('Pragma: public');
        header('Content-Length: ' . strlen($exportString));
        header('Content-Disposition: attachment; filename=' . time() . '.ics');

        echo $exportString;

        exit();
    }


    // Private Methods
    // =========================================================================

    /**
     * Uses the site the link was made on. Sites that share a host also share action URLs, which resolve to the primary
     * site. Links made before they carried a site keep using the site their URL resolves to. The param isn't `site`, as
     * Craft adds that to links made in the control panel, with the site that's selected there.
     */
    private function _setLinkSite(): void
    {
        $siteHandle = $this->request->getParam('eventSite');

        if (is_string($siteHandle) && ($site = Craft::$app->getSites()->getSiteByHandle($siteHandle))) {
            Craft::$app->getSites()->setCurrentSite($site);
        }
    }

    private function _findElement(): Event|Session|null
    {
        $sessionId = $this->_positiveIntegerParam('sessionId');

        if ($sessionId !== null) {
            return Session::find()
                ->id($sessionId)
                ->endDate(null)
                ->hasEvent(Event::find())
                ->one();
        }

        $eventId = $this->_positiveIntegerParam('eventId');

        if ($eventId === null) {
            throw new BadRequestHttpException('Missing required parameter: sessionId or eventId.');
        }

        return Event::find()->id($eventId)->endDate(null)->one();
    }

    private function _positiveIntegerParam(string $name): ?int
    {
        $value = $this->request->getParam($name);

        if ($value === null || $value === '') {
            return null;
        }

        if (!is_int($value) && !is_string($value)) {
            throw new BadRequestHttpException("Invalid $name.");
        }

        $value = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => [
                'min_range' => 1,
            ],
        ]);

        if ($value === false) {
            throw new BadRequestHttpException("Invalid $name.");
        }

        return $value;
    }

}
