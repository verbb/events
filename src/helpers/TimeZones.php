<?php
namespace verbb\events\helpers;

use Craft;
use craft\helpers\App;

final class TimeZones
{
    // Static Methods
    // =========================================================================

    /**
     * Returns the system time zone, set under Settings → General or by the `timezone` config setting. Craft switches
     * control panel requests to the signed-in user's preferred time zone, so `Craft::$app->getTimeZone()` can't be
     * relied on for dates that belong to the site, such as session titles, recurring occurrences and all-day dates.
     */
    public static function system(): string
    {
        return App::parseEnv(Craft::$app->getConfig()->getGeneral()->timezone ?? Craft::$app->getProjectConfig()->get('system.timeZone')) ?: Craft::$app->getTimeZone();
    }
}
