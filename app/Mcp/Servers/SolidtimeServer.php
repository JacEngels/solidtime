<?php

declare(strict_types=1);

namespace App\Mcp\Servers;

use App\Mcp\Tools\CreateTimeEntry;
use App\Mcp\Tools\DeleteTimeEntry;
use App\Mcp\Tools\GetActiveTimer;
use App\Mcp\Tools\ListClients;
use App\Mcp\Tools\ListOrganizations;
use App\Mcp\Tools\ListProjects;
use App\Mcp\Tools\ListTags;
use App\Mcp\Tools\ListTasks;
use App\Mcp\Tools\ListTimeEntries;
use App\Mcp\Tools\StartTimer;
use App\Mcp\Tools\StopTimer;
use App\Mcp\Tools\TimeReport;
use App\Mcp\Tools\UpdateTimeEntry;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('solidtime')]
#[Version('1.0.0')]
#[Instructions(<<<'TEXT'
Time tracking in solidtime: track time with timers or time entries on projects (which belong to clients) and tasks, and summarize the tracked hours.
- All tools act as the signed in user with their permissions. Tools use the current organization of the user unless organization_id is given (see list_organizations).
- Look up IDs with list_projects, list_clients, list_tasks and list_tags before creating or filtering time entries.
- Dates and times without an offset are in the timezone of the user; returned times are in the timezone of the user as well.
- Use time_report for totals (e.g. hours per client or project this month) and list_time_entries for individual entries.
- Confirm with the user before deleting time entries.
TEXT)]
class SolidtimeServer extends Server
{
    protected array $tools = [
        ListOrganizations::class,
        ListProjects::class,
        ListClients::class,
        ListTasks::class,
        ListTags::class,
        ListTimeEntries::class,
        TimeReport::class,
        GetActiveTimer::class,
        StartTimer::class,
        StopTimer::class,
        CreateTimeEntry::class,
        UpdateTimeEntry::class,
        DeleteTimeEntry::class,
    ];

    protected array $resources = [];

    protected array $prompts = [];
}
