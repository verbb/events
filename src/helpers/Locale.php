<?php
namespace verbb\events\helpers;

use Craft;
use craft\i18n\Locale as CraftLocale;

class Locale
{
    // Static Methods
    // =========================================================================

    public static function switchAppLanguage(string $toLanguage, CraftLocale|string|null $formattingLocale = null): void
    {
        Craft::$app->language = $toLanguage;

        $locale = Craft::$app->getI18n()->getLocaleById($toLanguage);

        Craft::$app->set('locale', $locale);

        if ($formattingLocale !== null) {
            // Use a locale object as it is, so switching back keeps its formatter and anything set on it
            $locale = $formattingLocale instanceof CraftLocale ? $formattingLocale : Craft::$app->getI18n()->getLocaleById($formattingLocale);
        }

        Craft::$app->set('formattingLocale', $locale);

        // Craft keeps the first formatter it creates, so set its definition again to get one for the current formatting locale
        Craft::$app->set('formatter', Craft::$app->getComponents()['formatter']);
    }
}
