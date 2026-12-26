<?php

use craft\commerce\elements\Order;
use craft\commerce\Plugin as Commerce;
use craft\events\InvalidateElementCachesEvent;
use craft\helpers\StringHelper;
use craft\services\Elements;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;
use verbb\events\Events;
use verbb\events\helpers\TicketCapacity;

// Cached templates and GraphQL results have to be cleared by the changes that affect them, and only by those: a sale changes
// what's available, a ticket update changes which tickets an event has, and a session changes an event's dates.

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
$cache = $app->getCache();
$elements = $app->getElements();

// Runs a callback as `{% cache %}` and GraphQL result caching do, and keeps a value with the tags it collected.
$cacheFor = static function(callable $callback) use ($cache, $elements): string {
    $elements->startCollectingCacheInfo();
    $callback();
    [$dependency] = $elements->stopCollectingCacheInfo();
    $key = 'availability-cache-tags-' . StringHelper::UUID();
    $cache->set($key, true, 3600, $dependency);
    return $key;
};
$cached = static fn(string $key): bool => $cache->get($key) === true;
$render = static fn(string $template, array $variables) => static fn() => $app->getView()->renderString($template, $variables);

// Caches are cleared after the transaction, so this can't run in one that's rolled back. Delete the fixtures instead.
$fixtures = [];
$makeEvent = static function(string $title, array $sessionStarts, array $ticketTypes) use (&$fixtures, $type, $siteId, $save): Event {
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => $title, 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $fixtures[] = $event;
    foreach ($sessionStarts as $start) {
        $save(new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime($start), 'endDate' => new DateTime("$start +2 hours")]));
    }
    foreach ($ticketTypes as $ticketType) {
        $save(new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => $ticketType, 'price' => 10, 'capacity' => 5]));
    }
    return Event::find()->id($event->id)->siteId($siteId)->one();
};

try {
    $event = $makeEvent('Availability', ['+3 months'], ['General', 'Child']);
    $event->updateTickets();
    $other = $makeEvent('Something else', ['+4 months'], ['General']);
    $other->updateTickets();
    [$ticket, $sibling] = Ticket::find()->eventId($event->id)->siteId($siteId)->all();
    $otherTicket = Ticket::find()->eventId($other->id)->siteId($siteId)->one();

    // What a site might cache that shows availability
    $page = '{% set event = craft.events.events.id(id).one() %}{{ event.title }} {{ event.getIsAvailable() ? "On sale" : "Sold out" }}';
    $list = '{% for event in craft.events.events.with(["tickets"]).all() %}{{ event.title }} {{ event.getIsAvailable() }}{% endfor %}';
    $showing = static fn(): array => [
        'event page' => $cacheFor($render($page, ['id' => $event->id])),
        'event list' => $cacheFor($render($list, [])),
        'session' => $cacheFor($render('{% set session = craft.events.sessions.eventId(id).one() %}{{ session.getIsAvailable() }}', ['id' => $event->id])),
        'ticket' => $cacheFor($render('{{ craft.events.tickets.id(id).one().stock }}', ['id' => $ticket->id])),
        'other tickets of the event' => $cacheFor($render('{% for ticket in craft.events.tickets.eventId(id).all() %}{{ ticket.stock }}{% endfor %}', ['id' => $event->id])),
    ];
    $unrelated = static fn(): array => [
        'another event’s page' => $cacheFor($render($page, ['id' => $other->id])),
        'another event’s tickets' => $cacheFor($render('{% for ticket in craft.events.tickets.eventId(id).all() %}{{ ticket.stock }}{% endfor %}', ['id' => $other->id])),
        'a list of event IDs' => $cacheFor(static fn() => Event::find()->ids()),
    ];
    $expect = static function(string $change, callable $callback, bool $clears = true) use ($showing, $unrelated, $cached, $check): void {
        $shown = $showing();
        $kept = $unrelated();
        $callback();
        foreach ($shown as $name => $key) {
            $check($cached($key) === !$clears, "$change must " . ($clears ? 'clear' : 'keep') . " the cached $name.");
        }
        foreach ($kept as $name => $key) {
            $check($cached($key), "$change must keep $name cached.");
        }
    };

    // How often the event's caches are cleared
    $clears = 0;
    $elements->on(Elements::EVENT_INVALIDATE_CACHES, static function(InvalidateElementCachesEvent $clearEvent) use (&$clears, $event): void {
        $clears += (int)($clearEvent->element instanceof PurchasedTicket && in_array("element::$event->id", $clearEvent->tags, true));
    });

    // An order, through the same allocation as checkout
    $order = new Order(['number' => Commerce::getInstance()->getCarts()->generateCartNumber(), 'email' => 'buyer@example.test']);
    $save($order);
    $fixtures[] = $order;
    $order->setLineItems([Commerce::getInstance()->getLineItems()->create($order, ['purchasableId' => $ticket->id, 'qty' => 1])]);
    $save($order);

    // Another visitor's page load between the ticket being saved and the sale being committed caches the old availability.
    $during = null;
    $handler = static function() use (&$during, $cacheFor, $render, $page, $event): void {
        $during = $cacheFor($render($page, ['id' => $event->id]));
    };
    yii\base\Event::on(PurchasedTicket::class, PurchasedTicket::EVENT_AFTER_PROPAGATE, $handler);
    $expect('A sale', static fn() => $check(TicketCapacity::allocateOrder($order), 'The order must get its ticket.'));
    yii\base\Event::off(PurchasedTicket::class, PurchasedTicket::EVENT_AFTER_PROPAGATE, $handler);
    $check($clears === 1, "One ticket sold must clear them once, not $clears times.");
    $check($during !== null && !$cached($during), 'A page cached before the sale is committed must be cleared too.');

    $purchased = static fn(): PurchasedTicket => PurchasedTicket::find()->orderId($order->id)->status(null)->one();
    $service = Events::$plugin->getPurchasedTickets();
    $expect('Checking in', static fn() => $check($service->checkInPurchasedTicket($purchased()), 'It must be checked in.'), false);
    $expect('Cancelling', static fn() => $check($service->cancelPurchasedTicket($purchased()), 'It must be cancelled.'));
    $expect('Restoring', static fn() => $check($service->restorePurchasedTicket($purchased()), 'It must be restored.'));
    $expect('Disabling a purchased ticket', static function() use ($purchased, $save): void {
        $purchasedTicket = $purchased();
        $purchasedTicket->enabled = false;
        $save($purchasedTicket);
    });
    $expect('Enabling it', static function() use ($purchased, $save): void {
        $purchasedTicket = $purchased();
        $purchasedTicket->enabled = true;
        $save($purchasedTicket);
    });
    $expect('Saving it without changes', static fn() => $save($purchased()), false);

    // Moving it frees a seat on the old event and takes one on the new event.
    $oldPage = $cacheFor($render($page, ['id' => $event->id]));
    $newPage = $cacheFor($render($page, ['id' => $other->id]));
    $purchasedTicket = $purchased();
    $purchasedTicket->ticketId = $otherTicket->id;
    $purchasedTicket->ticketTypeId = $otherTicket->typeId;
    $purchasedTicket->sessionId = $otherTicket->sessionId;
    $purchasedTicket->eventId = $otherTicket->eventId;
    $save($purchasedTicket);
    $check(!$cached($oldPage) && !$cached($newPage), 'Moving a purchased ticket must clear both events’ pages.');
    $purchasedTicket = $purchased();
    $purchasedTicket->ticketId = $sibling->id;
    $purchasedTicket->ticketTypeId = $sibling->typeId;
    $purchasedTicket->sessionId = $sibling->sessionId;
    $purchasedTicket->eventId = $sibling->eventId;
    $save($purchasedTicket);

    $purchasedTicket = $purchased();
    $expect('Deleting it', static fn() => $elements->deleteElement($purchasedTicket));
    $trashed = PurchasedTicket::find()->id($purchasedTicket->id)->trashed(true)->status(null)->one();
    $expect('Restoring it from the trash', static fn() => $check($elements->restoreElement($trashed), 'It must be restored.'));
    $elements->deleteElement($purchased());
    $trashed = PurchasedTicket::find()->id($purchasedTicket->id)->trashed(true)->status(null)->one();
    $expect('Emptying the trash', static fn() => $elements->deleteElement($trashed, true), false);

    // GraphQL collects tags from queries alone. An event with no tickets yet has nothing else to be found by.
    $graphql = static fn() => $elements->eagerLoadElements(Event::class, Event::find()->typeId($type->id)->all(), ['tickets']);
    $new = $makeEvent('No tickets yet', ['+5 months'], ['General']);
    $key = $cacheFor($graphql);
    $new->updateTickets();
    $check(Ticket::find()->eventId($new->id)->count() == 1, 'The update must create the ticket.');
    $check(!$cached($key), 'Applying ticket updates must clear lists that eager-load tickets.');

    // An update can also fail partway, such as when a ticket can't be saved, after creating some of the tickets.
    $partial = $makeEvent('Partly updated', ['+5 months'], ['General', 'Child']);
    $key = $cacheFor($graphql);
    $ticketsSaved = 0;
    $handler = static function() use (&$ticketsSaved): void {
        if (++$ticketsSaved === 2) {
            throw new RuntimeException('This ticket can’t be saved.');
        }
    };
    yii\base\Event::on(Ticket::class, Ticket::EVENT_BEFORE_SAVE, $handler);
    $error = null;
    try {
        $partial->updateTickets();
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }
    yii\base\Event::off(Ticket::class, Ticket::EVENT_BEFORE_SAVE, $handler);
    $check($error !== null && Ticket::find()->eventId($partial->id)->count() == 1, 'The update must fail after creating one ticket.');
    $check(!$cached($key), 'A ticket update that fails must clear lists that eager-load tickets too.');

    // Lists that filter and sort by date
    $lists = static fn(): array => array_map($cacheFor, [
        static fn() => Event::find()->startDate('>= ' . (new DateTime())->format('Y-m-d'))->orderBy('startDate')->all(),
        static fn() => Event::find()->typeId($type->id)->orderBy('startDate')->all(),
    ]);
    $expectLists = static function(string $change, callable $callback, bool $clears = true) use ($lists, $cached, $check): void {
        $keys = $lists();
        $callback();
        $check(array_filter($keys, $cached) === ($clears ? [] : $keys), "$change must " . ($clears ? 'clear' : 'keep') . ' cached event lists.');
    };
    $session = static fn(): Session => Session::find()->eventId($new->id)->siteId($siteId)->status(null)->orderBy(['elements.id' => SORT_DESC])->one();
    $expectLists('Moving a session', static function() use ($session, $save): void {
        $moved = $session();
        $moved->startDate = new DateTime('+6 months');
        $moved->endDate = new DateTime('+6 months +2 hours');
        $save($moved);
    });
    $expectLists('Adding a session', static fn() => $save(new Session(['primaryOwner' => $new, 'owner' => $new, 'siteId' => $siteId, 'startDate' => new DateTime('+7 months'), 'endDate' => new DateTime('+7 months +2 hours')])));
    $added = $session();
    $expectLists('Deleting a session', static fn() => $elements->deleteElement($added));
    $added = Session::find()->id($added->id)->siteId($siteId)->trashed(true)->status(null)->one();
    $expectLists('Restoring a session', static fn() => $check($elements->restoreElement($added), 'The session must be restored.'));

    // A session that only exists in a draft doesn't change the live event's dates.
    $draft = $app->getDrafts()->createDraft(Event::find()->id($new->id)->siteId($siteId)->one(), craft\elements\User::find()->admin()->one()->id);
    $expectLists('Adding a session to a draft', static fn() => $save(new Session(['primaryOwner' => $draft, 'owner' => $draft, 'siteId' => $siteId, 'startDate' => new DateTime('+8 months'), 'endDate' => new DateTime('+8 months +2 hours')])), false);
} finally {
    foreach (array_reverse($fixtures) as $fixture) {
        $elements->deleteElement($fixture, true);
    }
}

echo "Passed $checks availability cache tag checks on PHP " . PHP_VERSION . ".\n";
