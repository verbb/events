<?php
namespace verbb\events\integrations\mcp;

use verbb\events\Events;

use Craft;
use craft\mcp\McpActor;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;

/**
 * Events tools for Craft’s MCP server (Craft 5.12+) that work with or without Craft Commerce. Events and
 * sessions themselves are read and written through the `elements_*` tools via EventMcpAdapter and SessionMcpAdapter.
 */
class EventMcpTools
{
    // Public Methods
    // =========================================================================

    public function __construct(
        private McpActor $_actor,
    ) {
    }

    #[McpTool(
        name: 'events_event_types_list',
        description: 'Lists the Events event types whose events the user can view, with the IDs and handles the elements_* tools take for events and sessions, and which of its permissions the user has. On Craft 5.12.8 and later, creating, editing and deleting sessions of an existing event needs editEvents as well.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function listEventTypes(): array
    {
        $user = $this->_actor->user();
        $isMultiSite = Craft::$app->getIsMultiSite();
        $eventTypes = [];

        foreach (Events::$plugin->getEventTypes()->getAllEventTypes() as $eventType) {
            $can = fn(string $permission) => $user->can("events-$permission:$eventType->uid");

            if (!$can('viewEvents')) {
                continue;
            }

            $siteIds = [];

            foreach (array_keys($eventType->getSiteSettings()) as $siteId) {
                $site = Craft::$app->getSites()->getSiteById((int)$siteId);

                // Craft only exposes site permissions on multi-site installs.
                if ($site && (!$isMultiSite || $user->can("editSite:$site->uid"))) {
                    $siteIds[] = (int)$siteId;
                }
            }

            $eventTypes[] = [
                'id' => $eventType->id,
                'handle' => $eventType->handle,
                'name' => $eventType->name,
                'siteIds' => $siteIds,
                'permissions' => [
                    'createEvents' => $can('createEvents'),
                    'editEvents' => $can('editEvents'),
                    'deleteEvents' => $can('deleteEvents'),
                    'viewSessions' => $can('viewSessions'),
                    'createSessions' => $can('createSessions'),
                    'editSessions' => $can('editSessions'),
                    'deleteSessions' => $can('deleteSessions'),
                    'viewTicketTypes' => $can('viewTicketTypes'),
                ],
            ];
        }

        return [
            'eventTypes' => $eventTypes,
            'ticketing' => McpSupport::commerceAvailable(),
        ];
    }
}
