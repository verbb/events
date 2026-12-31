<?php
namespace verbb\events\controllers;

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\TicketType;
use verbb\events\helpers\TicketSkuFormat;
use verbb\events\models\EventType;
use verbb\events\models\EventTypeSite;

use Craft;
use craft\web\Controller;

use yii\web\HttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

use DateTime;
use DateTimeZone;

class EventTypesController extends Controller
{
    // Public Methods
    // =========================================================================

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requireCpRequest();
        $this->requireAdmin();

        return true;
    }

    public function actionEdit(?int $eventTypeId = null, ?EventType $eventType = null): Response
    {
        $variables = [
            'eventTypeId' => $eventTypeId,
            'eventType' => $eventType,
            'brandNewEventType' => false,
        ];

        if (empty($variables['eventType'])) {
            if (!empty($variables['eventTypeId'])) {
                $variables['eventType'] = Events::$plugin->getEventTypes()->getEventTypeById($eventTypeId);

                if (!$variables['eventType']) {
                    throw new NotFoundHttpException();
                }
            } else {
                $variables['eventType'] = new EventType();
                $variables['brandNewEventType'] = true;
            }
        }

        if (!empty($variables['eventTypeId'])) {
            $variables['title'] = $variables['eventType']->name;
        } else {
            $variables['title'] = Craft::t('events', 'Create a Event Type');
        }

        return $this->renderTemplate('events/event-types/_edit', $variables);
    }

    public function actionSave(): ?Response
    {
        $currentUser = Craft::$app->getUser()->getIdentity();

        $this->requirePostRequest();

        $eventType = new EventType();

        $eventType->id = $this->request->getBodyParam('eventTypeId');
        $eventType->name = $this->request->getBodyParam('name');
        $eventType->handle = $this->request->getBodyParam('handle');
        $eventType->enableVersioning = $this->request->getBodyParam('enableVersioning', $eventType->enableVersioning);
        $eventType->sessionTitleFormat = $this->request->getBodyParam('sessionTitleFormat', $eventType->sessionTitleFormat);
        $eventType->ticketTitleFormat = $this->request->getBodyParam('ticketTitleFormat', $eventType->ticketTitleFormat);
        $eventType->ticketSkuFormat = $this->request->getBodyParam('ticketSkuFormat', $eventType->ticketSkuFormat);
        $eventType->purchasedTicketTitleFormat = $this->request->getBodyParam('purchasedTicketTitleFormat', $eventType->purchasedTicketTitleFormat);
        $eventType->icsTimezone = $this->request->getBodyParam('icsTimezone', $eventType->icsTimezone);
        $eventType->icsDescriptionFieldHandle = $this->request->getBodyParam('icsDescriptionFieldHandle', $eventType->icsDescriptionFieldHandle);
        $eventType->icsLocationFieldHandle = $this->request->getBodyParam('icsLocationFieldHandle', $eventType->icsLocationFieldHandle);
        $eventType->taxCategoryId = $this->request->getBodyParam('taxCategoryId', $eventType->taxCategoryId);
        $eventType->shippingCategoryId = $this->request->getBodyParam('shippingCategoryId', $eventType->shippingCategoryId);

        // Site-specific settings
        $allSiteSettings = [];

        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $postedSettings = $this->request->getBodyParam('sites.' . $site->handle);

            // Skip disabled sites if this is a multi-site install
            if (Craft::$app->getIsMultiSite() && empty($postedSettings['enabled'])) {
                continue;
            }

            $siteSettings = new EventTypeSite();
            $siteSettings->siteId = $site->id;
            $siteSettings->hasUrls = !empty($postedSettings['uriFormat']);
            $siteSettings->enabledByDefault = (bool)$postedSettings['enabledByDefault'];

            if ($siteSettings->hasUrls) {
                $siteSettings->uriFormat = $postedSettings['uriFormat'];
                $siteSettings->template = $postedSettings['template'];
            } else {
                $siteSettings->uriFormat = null;
                $siteSettings->template = null;
            }

            $allSiteSettings[$site->id] = $siteSettings;
        }

        $eventType->setSiteSettings($allSiteSettings);

        // Set the event type field layout
        $fieldLayout = Craft::$app->getFields()->assembleLayoutFromPost();
        $fieldLayout->type = Event::class;
        $behavior = $eventType->getBehavior('eventFieldLayout');
        $behavior->setFieldLayout($fieldLayout);

        // Set the session field layout
        $sessionFieldLayout = Craft::$app->getFields()->assembleLayoutFromPost('sessionLayout');
        $sessionFieldLayout->type = Session::class;
        $behavior = $eventType->getBehavior('sessionFieldLayout');
        $behavior->setFieldLayout($sessionFieldLayout);

        // Set the ticket field layout
        $ticketFieldLayout = Craft::$app->getFields()->assembleLayoutFromPost('ticketLayout');
        $ticketFieldLayout->type = TicketType::class;
        $behavior = $eventType->getBehavior('ticketFieldLayout');
        $behavior->setFieldLayout($ticketFieldLayout);

        // Save it
        if (Events::$plugin->getEventTypes()->saveEventType($eventType)) {
            $this->setSuccessFlash(Craft::t('events', 'Event type saved.'));

            // Warn rather than refuse, as event types with such a format already exist and their tickets keep their SKUs
            if (TicketSkuFormat::isSameForEverySession($eventType)) {
                Craft::$app->getSession()->setNotice(Craft::t('events', 'This Ticket SKU Format gives the tickets for every session of an event the same SKU. Include something that differs between sessions, such as {example}.', [
                    'example' => '{sessionId}',
                ]), [
                    'icon' => 'alert',
                ]);
            }

            // If this isn't returned, Craft renders the page for this request too, which uses up the messages
            return $this->redirectToPostedUrl($eventType);
        }

        $this->setFailFlash(Craft::t('events', 'Couldn’t save event type.'));

        // Send the eventType back to the template
        Craft::$app->getUrlManager()->setRouteParams([
            'eventType' => $eventType,
        ]);

        return null;
    }

    public function actionDelete(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $eventTypeId = (int)Craft::$app->getRequest()->getRequiredParam('id');
        $eventType = Events::$plugin->getEventTypes()->getEventTypeById($eventTypeId);

        if (!$eventType) {
            throw new NotFoundHttpException();
        }

        // Deleting an event type permanently removes its events' details, which its purchased tickets rely on
        if (Events::$plugin->getEventTypes()->hasPurchasedTickets($eventTypeId)) {
            return $this->asFailure(Craft::t('events', 'Couldn’t delete “{name}”. Event types with purchased tickets can’t be deleted.', [
                'name' => Craft::t('site', $eventType->name),
            ]));
        }

        Events::$plugin->getEventTypes()->deleteEventTypeById($eventTypeId);

        return $this->asSuccess();
    }

}
