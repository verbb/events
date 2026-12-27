<?php
// Run with VERBB_TEST_VENDOR pointing to a Craft 4 vendor directory. No site or database is used.
$vendor = getenv('VERBB_TEST_VENDOR');

if (!$vendor || !is_file($vendor . '/autoload.php')) {
    throw new RuntimeException('Set VERBB_TEST_VENDOR.');
}

require $vendor . '/autoload.php';
require_once $vendor . '/yiisoft/yii2/Yii.php';
require_once $vendor . '/craftcms/cms/src/Craft.php';
require_once __DIR__ . '/../../src/helpers/Locale.php';

use craft\i18n\Formatter;
use craft\i18n\Locale as CraftLocale;
use verbb\events\helpers\Locale;
use yii\di\ServiceLocator;

class FixtureI18n
{
    public function getLocaleById(string $id): CraftLocale
    {
        return new CraftLocale($id);
    }

    public function translate(string $category, string $message): string
    {
        return $message;
    }
}

class FixtureApp extends ServiceLocator
{
    public string $charset = 'UTF-8';
    public string $language = 'en-US';
    public string $timeZone = 'UTC';

    public function getI18n(): FixtureI18n
    {
        return new FixtureI18n();
    }

    public function getFormatter(): Formatter
    {
        return $this->get('formatter');
    }
}

$failures = 0;

function check(string $name, mixed $expected, mixed $actual): void
{
    global $failures;
    $failures += $expected === $actual ? 0 : 1;
    echo $name . ': ' . ($expected === $actual ? 'PASS' : 'FAIL ' . json_encode($actual, JSON_UNESCAPED_SLASHES)) . "\n";
}

// The same component definitions as Craft's `src/config/app.php`
function start(array $components = []): void
{
    Craft::$app = new FixtureApp(['components' => $components + [
        'formatter' => fn() => Craft::$app->get('formattingLocale')->getFormatter(),
        'formattingLocale' => fn() => Craft::$app->get('locale'),
        'locale' => fn() => new CraftLocale(Craft::$app->language),
    ]]);
}

function formatted(): string
{
    $formatter = Craft::$app->getFormatter();

    return $formatter->asDate(new DateTime('2026-03-09', new DateTimeZone('UTC')), 'short') . ' ' . $formatter->asDecimal(1234.5, 2);
}

$english = '3/9/2026 1,234.50';
$german = '09.03.2026 1.234,50';

// Nothing has been formatted before the switch
start();
$original = Craft::$app->formattingLocale;
Locale::switchAppLanguage('de');
check('Switch: uses the new language', $german, formatted());
Locale::switchAppLanguage('en-US', $original);
check('Switch back: uses the original language', $english, formatted());

// Something has already formatted a date, and changed a setting on the formatter
start();
check('Before: uses the original language', $english, formatted());
$formatter = Craft::$app->getFormatter();
$formatter->nullDisplay = 'None';
$original = Craft::$app->formattingLocale;
Locale::switchAppLanguage('de');
check('Switch after formatting: uses the new language', $german, formatted());
Locale::switchAppLanguage('en-US', $original);
check('Switch back after formatting: uses the original language', $english, formatted());
check('Switch back after formatting: keeps the original formatter', true, Craft::$app->getFormatter() === $formatter);

// The formatting locale can be different to the language, and can be an ID
Locale::switchAppLanguage('en-US', 'de');
check('Formatting locale ID: uses its formats', $german, formatted());
check('Formatting locale ID: keeps the language', 'en-US', Craft::$app->language);

// A formatter set in `config/app.php` still decides its own locale
start(['formatter' => ['class' => Formatter::class, 'locale' => 'nl']]);
Locale::switchAppLanguage('de');
check('Custom formatter: keeps its own locale', 'nl', Craft::$app->getFormatter()->locale);

exit($failures ? 1 : 0);
