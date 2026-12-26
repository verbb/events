<?php
namespace verbb\events\helpers;

use verbb\events\Events;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Ticket;

use Craft;
use craft\i18n\Locale;
use craft\web\View;

final class TicketFormats
{
    // Static Methods
    // =========================================================================

    /**
     * Renders an event type's Ticket Title, Ticket SKU or Purchased Ticket Title Format for a ticket.
     *
     * Craft switches control panel requests to the signed-in user's preferred language, formatting locale and time zone,
     * including when they run the queue. SKUs and ticket descriptions are stored, and purchased tickets are told apart by
     * their titles, so render these for the site instead. Tickets are rendered whenever they're loaded, so this only
     * switches what differs, and reuses the site's locale.
     */
    public static function render(string $format, Ticket|PurchasedTicket $element, array $variables = []): string
    {
        $app = Craft::$app;
        $request = $app->getRequest();
        $render = static fn(): string => Events::$plugin->getTemplates()->renderSandboxedObjectTemplate($format, $element, $variables);

        if (!$request->getIsCpRequest() && !(self::$_forStorage && $request->getIsConsoleRequest())) {
            return $render();
        }

        // Emails and PDFs have their own language, and are rendered as site templates. Commerce can load an order's tickets
        // after switching the language, but before it renders the template.
        if (!self::$_forStorage && ($app->language !== self::$requestLanguage || $app->getView()->getTemplateMode() === View::TEMPLATE_MODE_SITE)) {
            $language = $app->language;
        } else {
            // The site the event's own text comes from
            $sites = $app->getSites();
            $language = ($sites->getSiteById((int)$element->getEvent()?->siteId, true) ?? $sites->getCurrentSite())->language;
        }

        $locale = self::$_locales[$language] ??= $app->getI18n()->getLocaleById($language);
        $formatter = $app->getFormatter();
        $timeZone = TimeZones::system();

        if ($app->language === $language && $formatter->locale === $locale->getFormatter()->locale && $formatter->timeZone === $timeZone && $app->getTimeZone() === $timeZone) {
            return $render();
        }

        $original = [$app->language, $app->getLocale(), $app->getFormattingLocale(), $app->getTimeZone(), $formatter->timeZone];
        // Craft keeps the first formatter it creates, so set its definition again to get one for the current locale
        $definition = $app->getComponents()['formatter'];
        $switch = static function(string $language, Locale $locale, Locale $formattingLocale, string $timeZone, string $formatterTimeZone) use ($app, $definition): void {
            $app->language = $language;
            $app->set('locale', $locale);
            $app->set('formattingLocale', $formattingLocale);
            $app->setTimeZone($timeZone);
            $app->set('formatter', $definition);
            $app->getFormatter()->timeZone = $formatterTimeZone;
        };

        try {
            $switch($language, $locale, $locale, $timeZone, $timeZone);

            return $render();
        } finally {
            $switch(...$original);
        }
    }

    /**
     * Runs a callback that stores what these formats render to, such as saving or indexing a ticket.
     *
     * Craft runs console commands and queue workers in its source language, whatever the site uses. Only stored values are
     * switched there, as anything else a worker renders, such as an order email, has its own language.
     */
    public static function forStorage(callable $callback): mixed
    {
        $original = self::$_forStorage;
        self::$_forStorage = true;

        try {
            return $callback();
        } finally {
            self::$_forStorage = $original;
        }
    }


    // Properties
    // =========================================================================

    /**
     * The language Craft gave a control panel request, before anything switched it. It's set when the plugin loads, as
     * Craft's `getTargetLanguage()` reads the session, which is closed by the time a control panel tab runs the queue.
     */
    public static ?string $requestLanguage = null;

    private static array $_locales = [];
    private static bool $_forStorage = false;
}
