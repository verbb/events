<?php

use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;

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
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$check($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);

// The unfolded SUMMARY value of each VEVENT.
$summaries = static function(string $ics): array {
    $ics = str_replace(["\r\n ", "\r\n\t"], '', $ics);
    preg_match_all('/^SUMMARY:(.*)$/m', $ics, $matches);

    return array_map(static fn(string $value) => rtrim($value, "\r"), $matches[1]);
};
// Read an RFC 5545 TEXT value back, as a strict client does.
$unescape = static fn(string $value): string => preg_replace_callback('/\\\\(.)/', static fn(array $match) => match ($match[1]) {
    'n', 'N' => "\n",
    default => $match[1],
}, $value);
$titles = [
    'AC\DC Tribute Night; Doors 7pm, Show 8pm' => 'AC\\\\DC Tribute Night\; Doors 7pm\, Show 8pm',
    'Workshop C:\new folder' => 'Workshop C:\\\\new folder',
    'Already \, escaped \; text \\\\' => 'Already \\\\\, escaped \\\\\; text \\\\\\\\',
    'Plain title' => 'Plain title',
];
$transaction = $app->db->beginTransaction();

try {
    foreach ($titles as $title => $expected) {
        $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-1 day')]);
        $save($event);
        $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('2027-03-10 10:00'), 'endDate' => new DateTime('2027-03-10 12:00')]);
        $save($session);
        $event = Event::find()->id($event->id)->siteId($siteId)->one();
        $session = Session::find()->id($session->id)->siteId($siteId)->one();
        $check($event->title === $title, 'The title is stored as given: ' . $event->title);

        foreach (['event' => $event, 'session' => $session] as $label => $element) {
            $values = $summaries(Events::$plugin->getIcs()->getCalendar([$element]));
            $check($values === [$expected], "The $label SUMMARY for “{$title}” must be escaped text: " . json_encode($values));
            $check($unescape($values[0]) === $title, "The $label SUMMARY for “{$title}” must read back as the title.");
        }
    }
} finally {
    $transaction->rollBack();
}

echo "Passed $checks ICS summary checks on PHP " . PHP_VERSION . ".\n";
