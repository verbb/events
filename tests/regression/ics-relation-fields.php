<?php

use craft\base\Model;
use craft\elements\Address;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fields\data\ColorData;
use craft\fields\data\JsonData;
use craft\fields\data\MultiOptionsFieldData;
use craft\fields\data\OptionData;
use craft\fields\PlainText;
use craft\fields\Users;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use Twig\Markup;

// The ICS Location and Description fields can be any event field. Relation (and Addresses) fields hold element queries,
// which must export the related elements' text rather than the query's class name.

$appPath = getenv('VERBB_TEST_APP');
$database = getenv('VERBB_TEST_DISPOSABLE_DATABASE');

if (!$appPath || !$database) {
    throw new RuntimeException('Set VERBB_TEST_APP and VERBB_TEST_DISPOSABLE_DATABASE to a disposable, populated Craft installation.');
}

$_SERVER['SCRIPT_FILENAME'] = $appPath . '/web/index.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_PORT'] = 80;
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';

require $appPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';

$checks = 0;
$check = static function(bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'An explicitly named disposable database is required.');
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
// Project config changes stay in memory: this script never ends a request, and the database rows roll back.
$app->projectConfig->writeYamlAutomatically = false;
$ics = Events::$plugin->getIcs();
$property = static function(string $ics, string $name): ?string {
    // Unfold continuation lines first.
    $ics = preg_replace('/\r?\n[ \t]/', '', $ics);

    return preg_match('/^' . $name . '[:;](.*)$/m', $ics, $match) ? trim($match[1]) : null;
};
$transaction = $app->db->beginTransaction();

try {
    $host = new Users(['name' => 'ICS host', 'handle' => 'icsHost' . StringHelper::randomString(6)]);
    $check($app->fields->saveField($host), 'Save the relation fixture field.');
    $notes = new PlainText(['name' => 'ICS notes', 'handle' => 'icsNotes' . StringHelper::randomString(6)]);
    $check($app->fields->saveField($notes), 'Save the text fixture field.');
    $layout = new FieldLayout(['type' => Event::class]);
    $layout->setTabs([new FieldLayoutTab(['layout' => $layout, 'name' => 'Content', 'elements' => [new CustomField($host), new CustomField($notes)]])]);
    $check($app->fields->saveLayout($layout), 'Save the fixture layout.');
    $type->fieldLayoutId = $layout->id;
    $type->getBehavior('eventFieldLayout')->setFieldLayout($layout);
    $app->db->createCommand()->update('{{%events_event_types}}', ['fieldLayoutId' => $layout->id], ['id' => $type->id])->execute();
    $check(array_key_exists($host->handle, $type->getEventFieldHandles()), 'The ICS field settings offer the relation field.');
    $type->icsLocationFieldHandle = $host->handle;
    $type->icsDescriptionFieldHandle = $notes->handle;

    $user = User::find()->status(null)->one();
    $check($user !== null, 'A user is required.');
    $event = new Event(['title' => 'ICS fixture', 'typeId' => $type->id, 'siteId' => $siteId, 'postDate' => new DateTime('-1 day')]);
    $event->setFieldValue($host->handle, [$user->id]);
    $event->setFieldValue($notes->handle, 'Bring ID');
    $save($event);
    $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+1 day'), 'endDate' => new DateTime('+1 day +1 hour')]);
    $save($session);
    $event = Event::find()->id($event->id)->siteId($siteId)->one();
    $session = Session::find()->id($session->id)->siteId($siteId)->one();

    $output = $ics->getCalendar([$session]);
    $check(!str_contains($output, 'ElementQuery'), 'The calendar doesn’t export a class name: ' . $property($output, 'LOCATION'));
    $check($property($output, 'LOCATION') === str_replace([',', ';'], ['\\,', '\\;'], (string)$user), 'LOCATION holds the related user: ' . $property($output, 'LOCATION'));
    $check($property($output, 'DESCRIPTION') === 'Bring ID', 'A text field still exports as written.');

    // An event with nothing related exports no LOCATION, rather than a class name.
    $empty = new Event(['title' => 'ICS fixture empty', 'typeId' => $type->id, 'siteId' => $siteId, 'postDate' => new DateTime('-1 day')]);
    $save($empty);
    $emptySession = new Session(['primaryOwner' => $empty, 'owner' => $empty, 'siteId' => $siteId, 'startDate' => new DateTime('+1 day'), 'endDate' => new DateTime('+1 day +1 hour')]);
    $save($emptySession);
    $output = $ics->getCalendar([Session::find()->id($emptySession->id)->siteId($siteId)->one()]);
    $check($property($output, 'LOCATION') === null, 'An empty relation field exports no LOCATION: ' . $property($output, 'LOCATION'));

    // Eager-loaded relations hold a collection, which must export the same text.
    $eager = Event::find()->id($event->id)->siteId($siteId)->with([$host->handle])->one();
    $text = (new ReflectionMethod($ics, '_getFieldText'))->invoke($ics, $eager->{$host->handle});
    $check($text === (string)$user, 'An eager-loaded relation exports the related user: ' . $text);

    // Addresses fields hold Address elements, which export their address lines.
    $text = (new ReflectionMethod($ics, '_getFieldText'))->invoke($ics, [new Address(['organization' => 'Town Hall', 'addressLine1' => '1 Main St', 'locality' => 'Springfield', 'countryCode' => 'AU'])]);
    $check($text === 'Town Hall, 1 Main St, Springfield, AU', 'An address exports its address lines: ' . $text);

    // CKEditor field data (`craft\htmlfield\HtmlFieldData`, a `Twig\Markup`) is also iterable from CKEditor 4.1, by
    // content chunk: the HTML around each nested entry, and the entry. It must export its rendered HTML, as it did
    // before. CKEditor isn't installed here, so a stand-in of the same shape is used.
    $richText = new class('<p>Intro</p><div class="entry">Speaker</div><p>Outro</p>', 'UTF-8') extends Markup implements IteratorAggregate {
        public function getIterator(): Generator
        {
            yield new Markup('<p>Intro</p>', 'UTF-8');
            yield new Markup('<div class="entry">Speaker</div>', 'UTF-8');
            yield new Markup('<p>Outro</p>', 'UTF-8');
        }
    };
    $text = (new ReflectionMethod($ics, '_getFieldText'))->invoke($ics, $richText);
    $check($text === '<p>Intro</p><div class="entry">Speaker</div><p>Outro</p>', 'Rich text with a nested entry exports its rendered HTML: ' . $text);

    // Craft models are iterable by property. One that prints as text, such as a map field's address, exports that text.
    $map = new class extends Model implements Stringable {
        public ?float $lat = -37.81;
        public array $raw = ['place_id' => 'ChIJxyz'];
        public ?string $city = 'Springfield';

        public function __toString(): string
        {
            return '1 Main St, Springfield VIC 3000';
        }
    };
    $text = (new ReflectionMethod($ics, '_getFieldText'))->invoke($ics, $map);
    $check($text === '1 Main St, Springfield VIC 3000', 'A map address exports its address, not its properties: ' . $text);
    $text = (new ReflectionMethod($ics, '_getFieldText'))->invoke($ics, new ColorData('#ff0000'));
    $check($text === '#ff0000', 'A colour exports its hex value: ' . $text);
    $text = (new ReflectionMethod($ics, '_getFieldText'))->invoke($ics, [$map, $map]);
    $check($text === '1 Main St, Springfield VIC 3000, 1 Main St, Springfield VIC 3000', 'A list of addresses exports each one: ' . $text);

    // Values that are lists still export their items, including those that could also be printed.
    $text = (new ReflectionMethod($ics, '_getFieldText'))->invoke($ics, new MultiOptionsFieldData([new OptionData('Stalls', 'stalls', true), new OptionData('Balcony', 'balcony', true)]));
    $check($text === 'stalls, balcony', 'A multi-select field exports each option: ' . $text);
    $text = (new ReflectionMethod($ics, '_getFieldText'))->invoke($ics, new JsonData(['Town Hall', 'Springfield']));
    $check($text === 'Town Hall, Springfield', 'JSON data exports its values: ' . $text);

    foreach ([['Town Hall', 'Town Hall'], [42, '42'], [true, '1'], [null, ''], [['name' => 'Town Hall', 'rooms' => ['A', 'B']], 'Town Hall, A, B']] as [$value, $expected]) {
        try {
            $text = (new ReflectionMethod($ics, '_getFieldText'))->invoke($ics, new JsonData($value));
        } catch (Throwable $e) {
            $text = $e::class;
        }

        $check($text === $expected, 'JSON data holding ' . json_encode($value) . " exports “{$expected}”, got “{$text}”.");
    }

    $text = (new ReflectionMethod($ics, '_getFieldText'))->invoke($ics, collect(['Town Hall', 'Springfield']));
    $check($text === 'Town Hall, Springfield', 'A collection exports its items: ' . $text);
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks ICS field value checks on PHP " . PHP_VERSION . ".\n";
