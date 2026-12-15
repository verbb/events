<?php

use craft\db\Query;
use craft\db\Table;
use craft\helpers\Db;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// Ticket queries follow session then ticket type order by default, but an explicit `orderBy`, `inReverse` or
// `fixedOrder` wins, as documented. Needs a disposable application with an event type. Fixtures roll back.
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
$_SERVER['HTTP_ACCEPT'] = 'application/json';

require $appPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';

$checks = 0;
$failures = [];
$check = static function(bool $condition, string $message) use (&$checks, &$failures): void {
    $checks++;
    if (!$condition) {
        $failures[] = $message;
    }
};
$require = static function(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$require($app->db->createCommand($app->db->getIsPgsql() ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar() === $database, 'An explicitly named disposable database is required.');
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0] ?? null;
$require($type !== null, 'An event type is required.');
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$ints = static fn(array $ids): array => array_map('intval', $ids);
$list = static fn(array $ids): string => implode(',', $ids);

$transaction = $app->db->beginTransaction();

try {
    // Two sessions and two ticket types, with the sessions reordered so the default order isn’t ID order.
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Ticket query order', 'postDate' => new DateTime('-1 day')]);
    $save($event);

    foreach ([1, 2] as $month) {
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime("+$month month"), 'endDate' => new DateTime("+$month month +2 hours")]));
    }

    foreach (['A', 'B'] as $title) {
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => $title, 'price' => 0, 'capacity' => 10]));
    }

    $event->updateTickets();

    foreach ([Session::class] as $class) {
        $ids = $ints($class::find()->ownerId($event->id)->status(null)->ids());
        foreach (array_reverse($ids) as $sortOrder => $id) {
            Db::update(Table::ELEMENTS_OWNERS, ['sortOrder' => $sortOrder + 1], ['elementId' => $id, 'ownerId' => $event->id]);
        }
    }

    $query = static fn() => Ticket::find()->eventId($event->id)->status(null);
    $default = $ints($query()->ids());
    $ascending = $default;
    sort($ascending);
    $descending = array_reverse($ascending);
    $require(count($default) === 4 && $default !== $ascending && $default !== $descending, 'The fixture’s default order must differ from ID order: ' . $list($default));

    // The default order is unchanged: by session, then ticket type, following the event.
    $byOwnerOrder = static fn(array $ids): array => array_map('intval', (new Query())->select('elementId')->from(Table::ELEMENTS_OWNERS)->where(['elementId' => $ids, 'ownerId' => $event->id])->orderBy(['sortOrder' => SORT_ASC, 'elementId' => SORT_ASC])->column());
    $sessionIds = $byOwnerOrder(Session::find()->ownerId($event->id)->status(null)->ids());
    $typeIds = $byOwnerOrder(TicketType::find()->ownerId($event->id)->status(null)->ids());
    $expected = [];
    foreach ($sessionIds as $sessionId) {
        foreach ($typeIds as $typeId) {
            $expected[] = (int)Ticket::find()->eventId($event->id)->sessionId($sessionId)->typeId($typeId)->status(null)->ids()[0];
        }
    }
    $check($default === $expected, 'Tickets default to session then ticket type order: ' . $list($default) . ' vs ' . $list($expected));
    $check($ints(array_map(static fn($ticket) => $ticket->id, $query()->all())) === $default, 'Elements follow the default order too.');
    $check((int)$query()->one()?->id === $default[0], 'one() returns the first ticket in the default order.');

    // An explicit order wins.
    $check($ints($query()->orderBy('elements.id desc')->ids()) === $descending, 'orderBy(elements.id desc) must win: ' . $list($ints($query()->orderBy('elements.id desc')->ids())));
    $check($ints($query()->orderBy(['elements.id' => SORT_ASC])->ids()) === $ascending, 'orderBy([elements.id => SORT_ASC]) must win.');
    $check($ints(array_map(static fn($ticket) => $ticket->id, $query()->orderBy('elements.id desc')->all())) === $descending, 'all() must follow an explicit orderBy.');
    $check((int)$query()->orderBy('elements.id desc')->one()?->id === $descending[0], 'one() must take the first ticket of an explicit orderBy.');
    $check($ints($query()->orderBy('elements.id desc')->limit(2)->offset(1)->ids()) === array_slice($descending, 1, 2), 'limit and offset must slice an explicit orderBy.');
    $check($ints($query()->orderBy('elements.dateCreated desc, elements.id desc')->ids()) === $descending, 'Documented-style dateCreated ordering must win.');

    // inReverse reverses the default order, and an explicit one.
    $check($ints($query()->inReverse()->ids()) === array_reverse($default), 'inReverse() must reverse the default order: ' . $list($ints($query()->inReverse()->ids())));
    $check((int)$query()->inReverse()->one()?->id === end($default), 'inReverse()->one() must return the last ticket in the default order.');
    $check($ints($query()->orderBy('elements.id asc')->inReverse()->ids()) === $descending, 'inReverse() must reverse an explicit orderBy.');

    // fixedOrder follows the IDs given.
    $fixed = [$ascending[2], $ascending[0], $ascending[3], $ascending[1]];
    $check($ints($query()->id($fixed)->fixedOrder()->ids()) === $fixed, 'fixedOrder() must follow the given IDs: ' . $list($ints($query()->id($fixed)->fixedOrder()->ids())));
    $check($ints($query()->id($fixed)->fixedOrder()->inReverse()->ids()) === array_reverse($fixed), 'fixedOrder()->inReverse() must reverse the given IDs.');

    // Twig and eager loading.
    $output = $app->view->renderString('{{ craft.events.tickets().eventId(id).status(null).orderBy("elements.id desc").ids()|join(",") }}', ['id' => $event->id]);
    $check($output === $list($descending), 'Twig orderBy must win: ' . $output);
    $eager = Event::find()->id($event->id)->status(null)->with([['tickets', ['orderBy' => 'elements.id desc']]])->one();
    $check($ints(array_map(static fn($ticket) => $ticket->id, $eager->getTickets(true)->all())) === $descending, 'Eager-loading criteria orderBy must win.');
    $eager = Event::find()->id($event->id)->status(null)->with(['tickets'])->one();
    $check($ints(array_map(static fn($ticket) => $ticket->id, array_values($eager->getTickets(true)->all()))) === $default, 'Eager loading without an order keeps the default order.');

    // The control panel's ticket indexes (the event page's Tickets panel and selection modals) sort by their default
    // sort when nothing else is chosen, as Craft's element index script does, so that must be session order.
    $sortOption = null;
    foreach (Ticket::sortOptions() as $option) {
        if (is_array($option) && ($option['attribute'] ?? null) === 'sessionOrder') {
            $sortOption = $option;
        }
    }
    $check($sortOption !== null, 'Tickets have a session order sort option.');
    $firstSort = 'sessionOrder';
    foreach (['index', 'modal'] as $context) {
        $source = array_values(array_filter($app->getElementSources()->getSources(Ticket::class, $context), static fn($source) => ($source['key'] ?? null) === '*'))[0] ?? [];
        $check(($source['defaultSort'] ?? null) === ['sessionOrder', 'asc'], "The $context source defaults to session order: " . json_encode($source['defaultSort'] ?? null));
    }
    $panelHtml = (new verbb\events\fieldlayoutelements\TicketsField())->formHtml(Event::find()->id($event->id)->status(null)->one());
    $check(str_contains(html_entity_decode((string)$panelHtml), '"sessionOrder","asc"'), 'The event page’s Tickets panel defaults to session order.');
    $indexIds = static function(string $context, array $viewState) use ($app, $event, $ints): array {
        $app->controller = null;
        $app->request->setIsCpRequest(true);
        $app->request->setQueryParams([]);
        $app->request->setBodyParams([
            'elementType' => Ticket::class, 'source' => '*', 'context' => $context,
            'baseCriteria' => ['eventId' => $event->id], 'criteria' => ['status' => null],
            'viewState' => $viewState + ['mode' => 'table', 'static' => true],
            $app->request->csrfParam => $app->request->getCsrfToken(),
        ]);

        try {
            $response = $app->runAction('element-indexes/get-elements');
        } finally {
            $app->request->setIsCpRequest(false);
        }

        preg_match_all('/data-id="(\d+)"/', $response->data['html'] ?? '', $matches);

        return $ints(array_values(array_unique($matches[1])));
    };
    $app->user->setIdentity(craft\elements\User::find()->id((int)(getenv('VERBB_TEST_CP_USER_ID') ?: 1))->status(null)->one());
    foreach (['embedded-index', 'modal'] as $context) {
        $check($indexIds($context, ['order' => $firstSort, 'sort' => 'asc']) === $default, "The $context ticket index keeps session order by default: " . $list($indexIds($context, ['order' => $firstSort, 'sort' => 'asc'])));
    }
    $check($indexIds('index', ['order' => $firstSort, 'sort' => 'desc']) === array_reverse($default), 'Descending session order reverses it.');
    $byTitle = $ints(Ticket::find()->eventId($event->id)->status(null)->orderBy(['elements_sites.title' => SORT_ASC, 'elements.id' => SORT_ASC])->ids());
    $check($indexIds('index', ['order' => 'title', 'sort' => 'asc']) === $byTitle, 'Choosing Title still sorts by title.');
} finally {
    $transaction->rollBack();
}

foreach ($failures as $failure) {
    echo "FAIL $failure\n";
}

if ($failures) {
    echo count($failures) . " of $checks ticket query order checks failed on PHP " . PHP_VERSION . ".\n";
    exit(1);
}

echo "Passed $checks ticket query order checks on PHP " . PHP_VERSION . ".\n";
