<?php

use craft\elements\User;
use craft\helpers\ElementHelper;
use craft\web\View;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// The ticket picker on a purchased ticket opens on tickets for current and upcoming sessions, with past tickets still
// under “All tickets”. Other ticket queries are unchanged.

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
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ACCEPT'] = 'application/json';
$_SERVER['REQUEST_URI'] = '/' . (getenv('VERBB_TEST_CP_TRIGGER') ?: 'admin') . '/actions/element-indexes/get-elements';

require $appPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';

$checks = 0;
$check = static function(bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$check($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'The connected database must match the explicitly named disposable database.');

$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$sorted = static function(array $values): array {
    sort($values);

    return $values;
};
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0];
$siteId = $app->getSites()->getPrimarySite()->id;
$settings = Events::$plugin->getSettings();
$originalSetting = $settings->stopSalesWhenSessionsEnd;
$originalTimeZone = $app->getTimeZone();
$today = new DateTime('today', new DateTimeZone($originalTimeZone));
$transaction = $app->db->beginTransaction();

try {
    $app->getUser()->setIdentity(User::find()->admin()->one());
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Ticket picker', 'postDate' => new DateTime('-30 days')]);
    $save($event);

    // Whether each session has ended
    $cases = [
        'ended' => [true, ['startDate' => new DateTime('-1 day -2 hours'), 'endDate' => new DateTime('-1 day')]],
        'just ended' => [true, ['startDate' => new DateTime('-2 hours'), 'endDate' => new DateTime('-1 minute')]],
        'in progress' => [false, ['startDate' => new DateTime('-1 hour'), 'endDate' => new DateTime('+1 hour')]],
        'upcoming' => [false, ['startDate' => new DateTime('+30 days'), 'endDate' => new DateTime('+30 days +2 hours')]],
        'no end date' => [false, ['startDate' => new DateTime('-2 days'), 'endDate' => new DateTime('-1 day')]],
        // All-day sessions end with their last day, whatever time is saved
        'all day today' => [false, ['startDate' => clone $today, 'endDate' => clone $today, 'allDay' => true]],
        'all day today, 00:00 to 00:01' => [false, ['startDate' => clone $today, 'endDate' => (clone $today)->setTime(0, 1), 'allDay' => true]],
        'all day yesterday' => [true, ['startDate' => (clone $today)->modify('-1 day'), 'endDate' => (clone $today)->modify('-1 day'), 'allDay' => true]],
        'all day yesterday to 23:59' => [true, ['startDate' => (clone $today)->modify('-1 day'), 'endDate' => (clone $today)->modify('-1 day')->setTime(23, 59, 59), 'allDay' => true]],
    ];
    $sessionIds = [];

    foreach ($cases as $case => [, $attributes]) {
        $session = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId] + $attributes);
        $save($session);
        $sessionIds[$case] = $session->id;
    }

    // Sessions need an end date to be saved, so clear it as older or imported data could have
    $app->db->createCommand()->update('{{%events_sessions}}', ['endDate' => null], ['id' => $sessionIds['no end date']])->execute();

    $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Adult', 'price' => 10, 'capacity' => 20]));
    $event->updateTickets();

    $ticketIds = [];

    foreach ($sessionIds as $case => $sessionId) {
        $ticketIds[$case] = Ticket::find()->sessionId($sessionId)->status(null)->one()->id;
    }

    $past = $sorted(array_values(array_intersect_key($ticketIds, array_filter($cases, static fn($case) => $case[0]))));
    $current = $sorted(array_values(array_diff($ticketIds, $past)));
    $all = $sorted(array_values($ticketIds));
    $named = static fn(array $ids): string => json_encode(array_values(array_intersect(array_flip($ticketIds), array_map(static fn($id) => array_search($id, $ticketIds, true), $ids))));

    // The tickets a picker lists for a source, through the element index controller as the modal requests them. The
    // modal posts the source's criteria itself, as the element index's sidebar outputs them.
    $listed = static function(string $source) use ($app, $event, $sorted): array {
        $criteria = ElementHelper::findSource(Ticket::class, $source, 'modal')['criteria'] ?? [];
        $app->controller = null;
        $app->request->setIsCpRequest(true);
        $app->request->setQueryParams([]);
        $app->request->setBodyParams([
            'elementType' => Ticket::class, 'source' => $source, 'context' => 'modal',
            'baseCriteria' => $criteria + ['eventId' => $event->id], 'criteria' => ['status' => null],
            'viewState' => ['mode' => 'table', 'static' => true],
            $app->request->csrfParam => $app->request->getCsrfToken(),
        ]);

        try {
            $response = $app->runAction('element-indexes/get-elements');
        } finally {
            $app->request->setIsCpRequest(false);
        }

        preg_match_all('/data-id="(\d+)"/', $response->data['html'] ?? '', $matches);

        return $sorted(array_values(array_unique(array_map('intval', $matches[1]))));
    };

    $check($listed('current') === $current, 'The current source lists only tickets for sessions that haven’t ended: ' . $named($listed('current')));
    $check($listed('*') === $all, 'All tickets still lists past tickets: ' . $named($listed('*')));

    // Existing queries are unchanged, and the param's two values split them.
    $ids = static fn(?bool $ended): array => $sorted(array_map('intval', Ticket::find()->eventId($event->id)->status(null)->sessionEnded($ended)->ids()));
    $check($sorted(array_map('intval', Ticket::find()->eventId($event->id)->status(null)->ids())) === $all, 'A query without the param returns every ticket.');
    $check($ids(null) === $all && $ids(false) === $current && $ids(true) === $past, 'The param narrows tickets by whether their session has ended.');

    // It agrees with the check that stops sales, including for a control panel user in another time zone.
    $settings->stopSalesWhenSessionsEnd = true;

    foreach ([$originalTimeZone, 'Pacific/Kiritimati', 'Pacific/Pago_Pago'] as $timeZone) {
        $app->setTimeZone($timeZone);
        $check($ids(false) === $current && $ids(true) === $past, "Sessions end at the same time for a user in $timeZone.");

        foreach (Ticket::find()->eventId($event->id)->status(null)->all() as $ticket) {
            $check($ticket->getIsAvailable() === in_array($ticket->id, $current, true), "The query agrees with availability in $timeZone: " . array_search($ticket->id, $ticketIds, true));
        }
    }

    $app->setTimeZone($originalTimeZone);

    // Other ticket pickers, such as Commerce discounts, still open on the first source.
    $keys = array_column($app->getElementSources()->getSources(Ticket::class, 'modal'), 'key');
    $check($keys === ['*', 'current'], 'All tickets is still the first source: ' . json_encode($keys));

    // The edit page opens its picker on the current source, and still shows a past ticket that's already selected.
    $render = static function(PurchasedTicket $purchasedTicket) use ($app): string {
        $view = $app->getView();
        $view->startJsBuffer();
        $html = $view->renderTemplate('events/purchased-tickets/_edit', ['purchasedTicket' => $purchasedTicket, 'fieldLayout' => null, 'title' => 'Ticket'], View::TEMPLATE_MODE_CP);

        return $html . $view->clearJsBuffer(false);
    };
    $settingsFor = static function(string $html, string $name): array {
        preg_match_all('/new Craft\.BaseElementSelectInput\((\{.*?\})\);/s', $html, $matches);

        foreach ($matches[1] as $json) {
            $config = json_decode($json, true);

            if (($config['name'] ?? null) === $name) {
                return $config;
            }
        }

        return [];
    };

    $pastTicket = Ticket::find()->id($ticketIds['ended'])->status(null)->one();
    $purchased = new PurchasedTicket(['eventId' => $event->id, 'sessionId' => $pastTicket->sessionId, 'ticketTypeId' => $pastTicket->typeId, 'ticketId' => $pastTicket->id, 'checkedIn' => false]);
    $save($purchased);

    foreach (['new' => new PurchasedTicket(), 'existing' => $purchased] as $label => $purchasedTicket) {
        $html = $render($purchasedTicket);
        $picker = $settingsFor($html, 'ticketId');
        $check(($picker['modalSettings']['defaultSource'] ?? null) === 'current', "The $label purchased ticket’s picker opens on current tickets: " . json_encode($picker['modalSettings'] ?? null));
        $check(($picker['sources'] ?? null) === null, "The $label purchased ticket’s picker keeps every source.");
    }

    $check(preg_match('/id="ticketId".*?data-id="' . $pastTicket->id . '"/s', $html) === 1, 'A past ticket that’s already selected is still shown.');
} finally {
    $settings->stopSalesWhenSessionsEnd = $originalSetting;
    $app->setTimeZone($originalTimeZone);

    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}

echo "Passed $checks purchased ticket picker checks on PHP " . PHP_VERSION . ".\n";
