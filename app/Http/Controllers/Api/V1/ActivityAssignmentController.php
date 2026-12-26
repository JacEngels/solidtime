<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\ActivityAssignmentType;
use App\Http\Requests\V1\ActivityAssignment\ActivityAssignmentIndexRequest;
use App\Http\Requests\V1\ActivityAssignment\ActivityAssignmentReplaceRequest;
use App\Http\Resources\V1\Activity\ActivityAssignmentResource;
use App\Models\Activity\Activity;
use App\Models\Activity\ActivityAssignment;
use App\Models\Activity\ActivityLine;
use App\Models\Organization;
use App\Models\Project;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Assignment of the activity of the authenticated user to projects of an organization. Like activity, assignments are
 * personal: other members, also owners and admins, can't see them.
 */
class ActivityAssignmentController extends Controller
{
    /**
     * Get the assignments of the activity of the authenticated user in a period (at most 31 days)
     *
     * @operationId getMyActivityAssignments
     *
     * @throws AuthorizationException
     */
    public function index(Organization $organization, ActivityAssignmentIndexRequest $request): AnonymousResourceCollection
    {
        $this->checkPermission($organization, 'time-entries:create:own');

        $activities = Activity::query()
            ->whereBelongsTo($this->user(), 'user')
            ->where('start', '<', $request->getEnd())
            ->where('end', '>', $request->getStart())
            ->select('id');
        $assignments = ActivityAssignment::query()
            ->whereBelongsTo($this->user(), 'user')
            ->where('organization_id', $organization->getKey())
            ->whereIn('activity_id', $activities)
            ->orderBy('activity_id')
            ->orderByRaw('start nulls first')
            ->get();

        return ActivityAssignmentResource::collection($assignments);
    }

    /**
     * Replace the assignments of activities of the authenticated user
     *
     * All current assignments of the activities in activity_ids are removed and the given ones are stored. An activity
     * without a new assignment becomes unassigned again.
     *
     * @operationId replaceMyActivityAssignments
     *
     * @return array{data: array{assignments: int}}
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function replace(Organization $organization, ActivityAssignmentReplaceRequest $request): array
    {
        $this->checkPermission($organization, 'time-entries:create:own');
        $user = $this->user();
        $activityIds = $request->getActivityIds();
        $assignments = $request->getAssignments();

        $ownActivities = Activity::query()->whereBelongsTo($user, 'user')->whereIn('id', $activityIds)->count();
        if ($ownActivities !== count($activityIds)) {
            throw ValidationException::withMessages(['activity_ids' => 'Some activities do not exist.']);
        }
        $this->checkTargets($organization, $assignments);

        $now = Carbon::now();
        $rows = array_map(fn (array $assignment): array => [
            'id' => (string) Str::uuid(),
            'user_id' => $user->getKey(),
            'organization_id' => $organization->getKey(),
            'activity_id' => $assignment['activity_id'],
            'start' => isset($assignment['start']) ? Carbon::parse($assignment['start'])->utc()->format('Y-m-d H:i:s') : null,
            'end' => isset($assignment['end']) ? Carbon::parse($assignment['end'])->utc()->format('Y-m-d H:i:s') : null,
            'type' => $assignment['type'],
            'project_id' => $assignment['project_id'] ?? null,
            'activity_line_id' => $assignment['activity_line_id'] ?? null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $assignments);

        DB::transaction(function () use ($user, $organization, $activityIds, $rows): void {
            // Two requests for the same activities must not both insert after each other's delete
            Activity::query()->whereIn('id', $activityIds)->orderBy('id')->lockForUpdate()->pluck('id');
            ActivityAssignment::query()
                ->whereBelongsTo($user, 'user')
                ->where('organization_id', $organization->getKey())
                ->whereIn('activity_id', $activityIds)
                ->delete();
            foreach (array_chunk($rows, 500) as $chunk) {
                ActivityAssignment::query()->insert($chunk);
            }
        });

        return [
            'data' => [
                'assignments' => count($rows),
            ],
        ];
    }

    /**
     * Projects must be projects the user may book time on, lines must be own lines of the same project
     *
     * @param  array<int, array{type: string, project_id?: string|null, activity_line_id?: string|null}>  $assignments
     *
     * @throws ValidationException
     */
    private function checkTargets(Organization $organization, array $assignments): void
    {
        $projectIds = [];
        $lines = [];
        foreach ($assignments as $assignment) {
            if ($assignment['type'] !== ActivityAssignmentType::Project->value) {
                continue;
            }
            $projectId = (string) ($assignment['project_id'] ?? '');
            $projectIds[$projectId] = true;
            if (isset($assignment['activity_line_id'])) {
                $lines[$assignment['activity_line_id'].'|'.$projectId] = true;
            }
        }

        $projects = Project::query()
            ->whereBelongsTo($organization, 'organization')
            ->whereIn('id', array_keys($projectIds));
        if (! $this->hasPermission($organization, 'time-entries:create:all') && ! $this->hasPermission($organization, 'projects:view:all')) {
            $projects->visibleByEmployee($this->user());
        }
        if ($projects->count() !== count($projectIds)) {
            throw ValidationException::withMessages(['assignments' => 'The project does not exist.']);
        }

        $ownLines = ActivityLine::query()
            ->whereBelongsTo($this->user(), 'user')
            ->whereBelongsTo($organization, 'organization')
            ->whereIn('id', array_map(fn (string $key): string => Str::before($key, '|'), array_keys($lines)))
            ->get(['id', 'project_id'])
            ->map(fn (ActivityLine $line): string => $line->id.'|'.$line->project_id)
            ->all();
        if (array_diff(array_keys($lines), $ownLines) !== []) {
            throw ValidationException::withMessages(['assignments' => 'The line does not exist.']);
        }
    }
}
