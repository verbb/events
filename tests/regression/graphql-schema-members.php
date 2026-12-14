<?php

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Lightswitch;
use craft\models\FieldLayoutTab;
use craft\helpers\StringHelper;
use craft\models\GqlSchema;
use verbb\events\Events;
use verbb\events\elements\Event;
use verbb\events\elements\PurchasedTicket;
use verbb\events\elements\Session;
use verbb\events\elements\Ticket;
use verbb\events\elements\TicketType;

// Fields and arguments the Events GraphQL schema advertises must work. Event `allDay` and `capacity`, and purchased
// ticket `firstName`, `lastName` and `email` are arguments with no filter behind them. They stay in the schema so
// queries that declare them as optional variables keep validating. Also renders the
// attendee list example from `docs/getting-elements/purchased-ticket-queries.md`. Needs a disposable application
// with an event type. Fixtures roll back, and the in-memory schema is never saved.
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
$_SERVER['REQUEST_URI'] = '/actions/graphql/api';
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
$type = Events::$plugin->getEventTypes()->getAllEventTypes()[0];
$siteId = (int)array_key_first($type->getSiteSettings());
$app->sites->setCurrentSite($siteId);
$app->user->setIdentity(null);
$app->request->setIsCpRequest(false);
$app->mailer->useFileTransport = true;
$app->projectConfig->writeYamlAutomatically = false;
$save = static function($element) use ($app): void {
    if (!$app->elements->saveElement($element)) {
        throw new RuntimeException('Fixture save failed: ' . json_encode($element->getErrors()));
    }
};
$schema = new GqlSchema(['name' => 'Schema members', 'uid' => StringHelper::UUID(), 'isPublic' => true, 'scope' => [
    'sites.' . $app->sites->getSiteById($siteId)->uid . ':read',
    'eventsEventTypes.' . $type->uid . ':read',
    'eventsPurchasedTickets.' . $type->uid . ':read',
]]);
$app->gql->flushCaches();
$app->gql->setActiveSchema($schema);
$run = static fn(string $query, array $variables = []): array => $app->gql->executeQuery($app->gql->getActiveSchema(), $query, $variables, null, true);
$execute = static function(string $query, array $variables = []) use ($run, $check): array {
    $result = $run($query, $variables);
    $check(empty($result['errors']), 'GraphQL execution failed: ' . json_encode($result['errors'] ?? []));
    return $result['data'];
};
$ids = static fn(array $rows): array => array_map(static fn($row) => (int)$row['id'], $rows);
$previousCache = $app->config->general->enableGraphQlCaching;
$app->config->general->enableGraphQlCaching = false;

$transaction = $app->db->beginTransaction();
try {
    // Arguments must stay in the schema, so existing queries keep validating.
    $arguments = static function(string $field) use ($execute): array {
        $data = $execute('{ __schema { queryType { fields { name args { name } } } } }');
        foreach ($data['__schema']['queryType']['fields'] as $definition) {
            if ($definition['name'] === $field) {
                return array_column($definition['args'], 'name');
            }
        }
        throw new RuntimeException("Missing query $field.");
    };
    foreach (['eventsEvents', 'eventsEventCount'] as $field) {
        $check(array_diff(['allDay', 'capacity'], $arguments($field)) === [], "$field must keep its existing arguments.");
    }
    foreach (['eventsPurchasedTickets', 'eventsPurchasedTicketCount'] as $field) {
        $check(array_diff(['firstName', 'lastName', 'email', 'userId'], $arguments($field)) === [], "$field must keep its existing arguments.");
    }

    // An event with an all-day session, a timed session and two ticket types.
    $event = new Event(['typeId' => $type->id, 'siteId' => $siteId, 'title' => 'Schema members fixture', 'postDate' => new DateTime('-1 day')]);
    $save($event);
    $allDay = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'allDay' => true, 'startDate' => new DateTime('+6 months'), 'endDate' => new DateTime('+6 months +1 day')]);
    $save($allDay);
    $timed = new Session(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'startDate' => new DateTime('+7 months'), 'endDate' => new DateTime('+7 months +2 hours')]);
    $save($timed);
    $standard = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'Standard', 'price' => 0, 'capacity' => 10]);
    $save($standard);
    $vip = new TicketType(['primaryOwner' => $event, 'owner' => $event, 'siteId' => $siteId, 'title' => 'VIP', 'price' => 0, 'capacity' => 5]);
    $save($vip);
    $event->updateTickets();
    $vipTicketIds = Ticket::find()->eventId($event->id)->typeId($vip->id)->orderBy(['id' => SORT_ASC])->ids();
    $check(count($vipTicketIds) === 2, 'Each ticket type must have a ticket per session.');
    $vars = ['event' => [$event->id]];

    // Fields the schema has always listed must resolve without an error.
    $data = $execute('query($event:[QueryArgument]) {
        eventsEvents(id:$event) { id allDay }
        eventsTickets(eventId:$event) { id quantity }
    }', $vars);
    $check($ids($data['eventsEvents']) === [$event->id] && $data['eventsEvents'][0]['allDay'] === null, 'Event `allDay` must resolve to null.');
    $check(count($data['eventsTickets']) === 4 && array_unique(array_column($data['eventsTickets'], 'quantity')) === [null], 'Ticket `quantity` must resolve to null.');

    // Optional variables for arguments with no filter behind them are ignored when they aren’t supplied.
    $data = $execute('query($event:[QueryArgument], $allDay:Boolean, $capacity:Int, $email:String) {
        eventsEvents(id:$event, allDay:$allDay, capacity:$capacity) { id }
        eventsPurchasedTickets(eventId:$event, firstName:$email, lastName:$email, email:$email) { id }
    }', $vars);
    $check($ids($data['eventsEvents']) === [$event->id] && $data['eventsPurchasedTickets'] === [], 'Optional variables that aren’t supplied must be ignored.');

    // Arguments with a query equivalent work.
    $data = $execute('query($event:[QueryArgument], $type:[QueryArgument]) {
        tickets:eventsTickets(eventId:$event, ticketTypeId:$type) { id }
        count:eventsTicketCount(eventId:$event, ticketTypeId:$type)
        allDay:eventsSessions(eventId:$event, allDay:true) { id }
        timed:eventsSessions(eventId:$event, allDay:false) { id }
    }', $vars + ['type' => [$vip->id]]);
    $check($ids($data['tickets']) == $vipTicketIds, '`ticketTypeId` must filter tickets by ticket type.');
    $check((int)$data['count'] === 2, '`ticketTypeId` must filter the ticket count.');
    $check($ids($data['allDay']) === [$allDay->id], '`allDay: true` must return only all-day sessions.');
    $check($ids($data['timed']) === [$timed->id], '`allDay: false` must return only timed sessions.');

    // Purchased tickets from two customers.
    $customer = new User(['username' => 'schema-members-' . StringHelper::randomString(6), 'email' => 'schema-members-' . StringHelper::randomString(6) . '@example.test', 'firstName' => 'Ada', 'lastName' => 'Lovelace']);
    $save($customer);
    $ticket = Ticket::find()->eventId($event->id)->typeId($standard->id)->orderBy(['id' => SORT_ASC])->one();
    $order = static function(?User $customer, string $email, int $qty) use ($save, $siteId, $ticket): Order {
        $order = new Order(['number' => StringHelper::randomString(32), 'orderSiteId' => $siteId, 'storeId' => Commerce::getInstance()->getStores()->getCurrentStore()->id]);
        if ($customer) {
            $order->setCustomer($customer);
        } else {
            $order->setEmail($email);
        }
        $save($order);
        $line = Commerce::getInstance()->getLineItems()->create($order, ['purchasableId' => $ticket->id, 'qty' => $qty]);
        $line->refresh();
        $order->addLineItem($line);
        $save($order);
        if (!$order->markAsComplete()) {
            throw new RuntimeException('Fixture order did not complete.');
        }
        return $order;
    };
    $named = $order($customer, $customer->email, 2);
    $guestEmail = 'guest-' . StringHelper::randomString(6) . '@example.test';
    $guest = $order(null, $guestEmail, 1);
    $namedIds = PurchasedTicket::find()->orderId($named->id)->orderBy(['id' => SORT_ASC])->ids();
    $guestIds = PurchasedTicket::find()->orderId($guest->id)->ids();
    $check(count($namedIds) === 2 && count($guestIds) === 1, 'Completed orders must issue purchased tickets.');

    $data = $execute('query($event:[QueryArgument], $user:[QueryArgument]) {
        all:eventsPurchasedTickets(eventId:$event, orderBy:"id") { id firstName lastName email }
        mine:eventsPurchasedTickets(eventId:$event, userId:$user, orderBy:"id") { id }
        count:eventsPurchasedTicketCount(eventId:$event, userId:$user)
    }', $vars + ['user' => [$customer->id]]);
    $rows = array_column($data['all'], null, 'id');
    $check(count($rows) === 3, 'All three purchased tickets must be listed.');
    foreach ($namedIds as $id) {
        $check($rows[$id]['firstName'] === 'Ada' && $rows[$id]['lastName'] === 'Lovelace' && $rows[$id]['email'] === $customer->email, 'Purchased ticket name and email fields must return the customer’s details.');
    }
    $check($rows[$guestIds[0]]['firstName'] === null && $rows[$guestIds[0]]['email'] === $guestEmail, 'A guest purchase must return the order email and no name.');
    $check($ids($data['mine']) == $namedIds && (int)$data['count'] === 2, '`userId` must filter purchased tickets by customer.');

    // The documented Twig attendee list, verbatim apart from its comments, under strict variables.
    $twig = <<<'TWIG'
{% set purchasedTickets = craft.events.purchasedTickets()
    .event(event)
    .reservationStatus('active')
    .all() %}
{% for purchasedTicket in purchasedTickets %}
    <p>{{ purchasedTicket.firstName }} {{ purchasedTicket.lastName }}, {{ purchasedTicket.ticketType.title }}</p>
{% endfor %}
TWIG;
    $view = $app->getView();
    $strict = $view->getTwig()->isStrictVariables();
    $view->getTwig()->enableStrictVariables();
    try {
        $html = $view->renderString($twig, ['event' => $event], $view::TEMPLATE_MODE_SITE);
    } finally {
        $strict ? $view->getTwig()->enableStrictVariables() : $view->getTwig()->disableStrictVariables();
    }
    $check(substr_count($html, '<p>Ada Lovelace, Standard</p>') === 2 && substr_count($html, '<p> , Standard</p>') === 1, 'The documented attendee list must render: ' . $html);

    // A custom field named like a retired field replaces its definition, and must still return its own value.
    $field = new Lightswitch(['name' => 'All day (custom)', 'handle' => 'allDay']);
    $check($app->fields->saveField($field), 'The custom field fixture must save: ' . json_encode($field->getErrors()));
    $layout = $type->getFieldLayout();
    $tabs = $layout->getTabs();
    $tab = $tabs[0] ?? new FieldLayoutTab(['name' => 'Content', 'layout' => $layout]);
    $tab->setElements(array_merge($tab->getElements(), [new CustomField($field)]));
    $layout->setTabs([$tab, ...array_slice($tabs, 1)]);
    $type->setFieldLayout($layout);
    $check(Events::$plugin->getEventTypes()->saveEventType($type), 'The event type must save with the custom field: ' . json_encode($type->getErrors()));
    $event = Event::find()->id($event->id)->one();
    $event->setFieldValue('allDay', true);
    $save($event);
    $app->gql->flushCaches();
    $app->gql->setActiveSchema($schema);
    $data = $execute('query($event:[QueryArgument]) { eventsEvents(id:$event) { id allDay } }', $vars);
    $check($data['eventsEvents'][0]['allDay'] === true, 'A custom `allDay` field must resolve to its value, not the retired field’s null.');
} finally {
    $transaction->rollBack();
    $app->config->general->enableGraphQlCaching = $previousCache;
}
echo "Passed $checks GraphQL schema member checks on PHP " . PHP_VERSION . ".\n";
