<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Models\Client;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('time_report')]
#[Description('Summarizes tracked hours (and amounts, if the user can see billable rates) in a period, grouped by e.g. client, project, task, user, day, week or month, with an optional second level. By default only the time of the user; set all_members to true for everyone (requires permission).')]
#[IsReadOnly]
class TimeReport extends SolidtimeTool
{
    private const array GROUPS = ['day', 'week', 'month', 'year', 'user', 'project', 'task', 'client', 'billable', 'description', 'tag'];

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'start' => ['required', 'string'],
            'end' => ['required', 'string'],
            'group' => ['string', 'in:'.implode(',', self::GROUPS)],
            'sub_group' => ['string', 'in:'.implode(',', self::GROUPS)],
            'all_members' => ['boolean'],
            'member_ids' => ['array'],
            'project_ids' => ['array'],
            'client_ids' => ['array'],
            'task_ids' => ['array'],
            'tag_ids' => ['array'],
            'billable' => ['boolean'],
        ]);
        $organizationId = $this->organizationId($request);
        $allMembers = (bool) ($validated['all_members'] ?? false) || isset($validated['member_ids']);
        $group = $validated['group'] ?? 'project';
        $subGroup = $validated['sub_group'] ?? null;
        $response = $this->api->get('organizations/'.$organizationId.'/time-entries/aggregate', [
            'start' => $this->parseDateTime($request, $validated['start']),
            'end' => $this->parseDateTime($request, $validated['end'], true),
            'group' => $group,
            'sub_group' => $subGroup,
            'member_id' => $allMembers ? null : $this->ownMemberId($organizationId),
            'member_ids' => $validated['member_ids'] ?? null,
            'project_ids' => $validated['project_ids'] ?? null,
            'client_ids' => $validated['client_ids'] ?? null,
            'task_ids' => $validated['task_ids'] ?? null,
            'tag_ids' => $validated['tag_ids'] ?? null,
            'billable' => isset($validated['billable']) ? ($validated['billable'] ? 'true' : 'false') : null,
        ]);
        if (! $response->successful()) {
            return $this->error($response);
        }
        /** @var array{seconds: int, cost: int|null, grouped_data: array<int, array<string, mixed>>|null} $data */
        $data = $response->json('data');
        $names = $this->names($organizationId, $group, $subGroup, $data['grouped_data'] ?? []);

        return $this->json([
            'group' => $group,
            'sub_group' => $subGroup,
            'total_hours' => round($data['seconds'] / 3600, 2),
            'total_amount' => $data['cost'] !== null ? round($data['cost'] / 100, 2) : null,
            'groups' => $this->present($data['grouped_data'] ?? [], $group, $subGroup, $names),
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $groups
     * @param  array<string, array<string, string>>  $names
     * @return array<int, array<string, mixed>>
     */
    private function present(array $groups, string $type, ?string $subType, array $names): array
    {
        return array_map(function (array $group) use ($type, $subType, $names): array {
            $key = $group['key'];
            $result = [
                'key' => $key,
                'name' => $key === null ? 'None' : ($names[$type][$key] ?? $key),
                'hours' => round(((int) $group['seconds']) / 3600, 2),
                'amount' => $group['cost'] !== null ? round($group['cost'] / 100, 2) : null,
            ];
            if ($subType !== null && $group['grouped_data'] !== null) {
                $result['groups'] = $this->present($group['grouped_data'], $subType, null, $names);
            }

            return $result;
        }, $groups);
    }

    /**
     * Names of the entities that are used as group keys
     *
     * @param  array<int, array<string, mixed>>  $groups
     * @return array<string, array<string, string>>
     */
    private function names(string $organizationId, string $group, ?string $subGroup, array $groups): array
    {
        $keys = [$group => [], $subGroup ?? '' => []];
        foreach ($groups as $group1) {
            $keys[$group][] = $group1['key'];
            foreach ($group1['grouped_data'] ?? [] as $group2) {
                $keys[$subGroup ?? ''][] = $group2['key'];
            }
        }
        $names = [];
        foreach ($keys as $type => $ids) {
            $ids = array_values(array_filter(array_unique($ids)));
            $names[$type] = match ($type) {
                'project' => Project::query()->where('organization_id', $organizationId)->whereIn('id', $ids)->pluck('name', 'id')->all(),
                'client' => Client::query()->where('organization_id', $organizationId)->whereIn('id', $ids)->pluck('name', 'id')->all(),
                'task' => Task::query()->where('organization_id', $organizationId)->whereIn('id', $ids)->pluck('name', 'id')->all(),
                'tag' => Tag::query()->where('organization_id', $organizationId)->whereIn('id', $ids)->pluck('name', 'id')->all(),
                'user' => User::query()->whereHas('organizations', fn (Builder $query) => $query->whereKey($organizationId))->whereIn('id', $ids)->pluck('name', 'id')->all(),
                default => [],
            };
        }

        return $names;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->organizationSchema($schema),
            'start' => $schema->string()->required()->description('Start of the period (ISO 8601 date or date time), e.g. 2026-01-01.'),
            'end' => $schema->string()->required()->description('End of the period. A date without time includes the whole day.'),
            'group' => $schema->string()->enum(self::GROUPS)->description('First grouping, default project.'),
            'sub_group' => $schema->string()->enum(self::GROUPS)->description('Optional second grouping, e.g. task.'),
            'all_members' => $schema->boolean()->description('Include the time of all members instead of only your own (requires permission).'),
            'member_ids' => $schema->array()->items($schema->string())->description('Only these members (requires permission).'),
            'project_ids' => $schema->array()->items($schema->string())->description('Only these projects.'),
            'client_ids' => $schema->array()->items($schema->string())->description('Only these clients.'),
            'task_ids' => $schema->array()->items($schema->string())->description('Only these tasks.'),
            'tag_ids' => $schema->array()->items($schema->string())->description('Only time entries with one of these tags.'),
            'billable' => $schema->boolean()->description('Only billable (true) or non-billable (false) time.'),
        ];
    }
}
