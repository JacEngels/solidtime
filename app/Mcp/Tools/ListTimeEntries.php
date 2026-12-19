<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_time_entries')]
#[Description('Lists time entries in a period, newest first. By default only the time entries of the user; set all_members to true to include the time entries of all members (requires permission).')]
#[IsReadOnly]
class ListTimeEntries extends SolidtimeTool
{
    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'start' => ['required', 'string'],
            'end' => ['required', 'string'],
            'all_members' => ['boolean'],
            'member_ids' => ['array'],
            'project_ids' => ['array'],
            'client_ids' => ['array'],
            'task_ids' => ['array'],
            'tag_ids' => ['array'],
            'billable' => ['boolean'],
            'limit' => ['integer', 'min:1', 'max:500'],
        ]);
        $organizationId = $this->organizationId($request);
        $allMembers = (bool) ($validated['all_members'] ?? false) || isset($validated['member_ids']);
        $query = [
            'start' => $this->parseDateTime($request, $validated['start']),
            'end' => $this->parseDateTime($request, $validated['end'], true),
            'member_id' => $allMembers ? null : $this->ownMemberId($organizationId),
            'member_ids' => $validated['member_ids'] ?? null,
            'project_ids' => $validated['project_ids'] ?? null,
            'client_ids' => $validated['client_ids'] ?? null,
            'task_ids' => $validated['task_ids'] ?? null,
            'tag_ids' => $validated['tag_ids'] ?? null,
            'billable' => isset($validated['billable']) ? ($validated['billable'] ? 'true' : 'false') : null,
            'limit' => $validated['limit'] ?? 100,
        ];
        $timeEntries = $this->api->get('organizations/'.$organizationId.'/time-entries', $query);
        if (! $timeEntries->successful()) {
            return $this->error($timeEntries);
        }
        $data = $timeEntries->json('data', []);
        $presented = $this->presentTimeEntries($request, $organizationId, $data);

        return $this->json([
            'time_entries' => $presented,
            'count' => count($presented),
            'total_hours' => round(array_sum(array_column($data, 'duration')) / 3600, 2),
            'limited' => count($presented) >= $query['limit'],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->organizationSchema($schema),
            'start' => $schema->string()->required()->description('Start of the period (ISO 8601 date or date time, in the timezone of the user if no offset is given), e.g. 2026-01-01.'),
            'end' => $schema->string()->required()->description('End of the period. A date without time includes the whole day.'),
            'all_members' => $schema->boolean()->description('Include the time entries of all members instead of only your own (requires permission).'),
            'member_ids' => $schema->array()->items($schema->string())->description('Only time entries of these members (requires permission).'),
            'project_ids' => $schema->array()->items($schema->string())->description('Only time entries of these projects.'),
            'client_ids' => $schema->array()->items($schema->string())->description('Only time entries of these clients.'),
            'task_ids' => $schema->array()->items($schema->string())->description('Only time entries of these tasks.'),
            'tag_ids' => $schema->array()->items($schema->string())->description('Only time entries with one of these tags.'),
            'billable' => $schema->boolean()->description('Only billable (true) or non-billable (false) time entries.'),
            'limit' => $schema->integer()->description('Maximum number of time entries (1-500, default 100).'),
        ];
    }
}
