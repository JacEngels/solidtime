<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Support\InternalApi;
use App\Mcp\Support\InternalApiResponse;
use App\Models\Client;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Throwable;

/**
 * Base class of the solidtime MCP tools.
 *
 * Tools call the REST API in-process (see InternalApi), so the permissions of the authenticated user apply.
 */
abstract class SolidtimeTool extends Tool
{
    public function __construct(
        protected readonly InternalApi $api,
    ) {}

    protected function user(Request $request): User
    {
        $user = $request->user();
        if (! $user instanceof User) {
            throw ValidationException::withMessages(['user' => 'Not authenticated.']);
        }

        return $user;
    }

    /**
     * Organization from the "organization_id" argument, otherwise the current organization of the user
     */
    protected function organizationId(Request $request): string
    {
        $organizationId = $request->get('organization_id');
        if (is_string($organizationId) && $organizationId !== '') {
            return $organizationId;
        }
        $currentOrganizationId = $this->user($request)->current_team_id;
        if ($currentOrganizationId !== null) {
            return $currentOrganizationId;
        }
        // Without current organization, the only organization of the user is used
        $memberships = $this->api->get('users/me/memberships')->json('data', []);
        if (count($memberships) === 1) {
            return $memberships[0]['organization']['id'];
        }

        throw ValidationException::withMessages(['organization_id' => 'No organization selected. Use list_organizations and pass organization_id.']);
    }

    /**
     * Member ID of the authenticated user in the organization
     */
    protected function ownMemberId(string $organizationId): string
    {
        $memberships = $this->api->get('users/me/memberships');
        foreach ($memberships->json('data', []) as $membership) {
            if (($membership['organization']['id'] ?? null) === $organizationId) {
                return $membership['id'];
            }
        }
        throw ValidationException::withMessages(['organization_id' => 'You are not a member of this organization.']);
    }

    /**
     * @return array<string, Type>
     */
    protected function organizationSchema(JsonSchema $schema): array
    {
        return [
            'organization_id' => $schema->string()
                ->description('ID of the organization. Defaults to the current organization of the user (see list_organizations).'),
        ];
    }

    /**
     * Parses a date or date time given by the client. Values without timezone are interpreted in the timezone of the user.
     * A date without time is the start of the day, or the end of the day if $endOfDay is true.
     *
     * @return string UTC timestamp in the API format (Y-m-d\TH:i:s\Z)
     */
    protected function parseDateTime(Request $request, string $value, bool $endOfDay = false): string
    {
        $timezone = $this->user($request)->timezone;
        try {
            $isDateOnly = preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1;
            $date = Carbon::parse($value, $timezone);
        } catch (Throwable) {
            throw ValidationException::withMessages(['date' => 'Invalid date "'.$value.'". Use ISO 8601, e.g. 2026-01-31 or 2026-01-31T09:30.']);
        }
        if ($isDateOnly) {
            $date = $endOfDay ? $date->endOfDay() : $date->startOfDay();
        }

        return $date->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * Formats a UTC timestamp of the API in the timezone of the user
     */
    protected function localDateTime(Request $request, ?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return Carbon::parse($value)->timezone($this->user($request)->timezone)->toIso8601String();
    }

    protected function error(InternalApiResponse $response): Response
    {
        return Response::error($response->errorMessage());
    }

    /**
     * Readable representation of time entries, with the names of projects, clients, tasks and tags
     *
     * @param  array<int, array<string, mixed>>  $timeEntries
     * @return array<int, array<string, mixed>>
     */
    protected function presentTimeEntries(Request $request, string $organizationId, array $timeEntries): array
    {
        $projectIds = array_values(array_unique(array_filter(array_column($timeEntries, 'project_id'))));
        $taskIds = array_values(array_unique(array_filter(array_column($timeEntries, 'task_id'))));
        $tagIds = array_values(array_unique(array_merge([], ...array_column($timeEntries, 'tags'))));

        $projects = Project::query()->where('organization_id', $organizationId)->whereIn('id', $projectIds)->get(['id', 'name', 'client_id'])->keyBy('id');
        $clientIds = $projects->pluck('client_id')->filter()->unique()->values()->all();
        $clients = Client::query()->where('organization_id', $organizationId)->whereIn('id', $clientIds)->pluck('name', 'id');
        $tasks = Task::query()->where('organization_id', $organizationId)->whereIn('id', $taskIds)->pluck('name', 'id');
        $tags = Tag::query()->where('organization_id', $organizationId)->whereIn('id', $tagIds)->pluck('name', 'id');

        return array_map(function (array $timeEntry) use ($request, $projects, $clients, $tasks, $tags): array {
            $project = $timeEntry['project_id'] !== null ? $projects->get($timeEntry['project_id']) : null;

            return [
                'id' => $timeEntry['id'],
                'description' => $timeEntry['description'],
                'start' => $this->localDateTime($request, $timeEntry['start']),
                'end' => $this->localDateTime($request, $timeEntry['end']),
                'running' => $timeEntry['end'] === null,
                'duration_hours' => round(((int) $timeEntry['duration']) / 3600, 2),
                'project' => $project !== null ? ['id' => $project->id, 'name' => $project->name] : null,
                'client' => $project?->client_id !== null ? ['id' => $project->client_id, 'name' => $clients->get($project->client_id)] : null,
                'task' => $timeEntry['task_id'] !== null ? ['id' => $timeEntry['task_id'], 'name' => $tasks->get($timeEntry['task_id'])] : null,
                'tags' => array_map(fn (string $tagId): array => ['id' => $tagId, 'name' => $tags->get($tagId)], $timeEntry['tags'] ?? []),
                'billable' => $timeEntry['billable'],
                'user_id' => $timeEntry['user_id'],
            ];
        }, $timeEntries);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function json(array $data): Response
    {
        return Response::json($data);
    }
}
