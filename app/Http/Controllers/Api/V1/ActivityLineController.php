<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\ActivityEntryMode;
use App\Http\Requests\V1\ActivityLine\ActivityLineIndexRequest;
use App\Http\Requests\V1\ActivityLine\ActivityLineStoreRequest;
use App\Http\Requests\V1\ActivityLine\ActivityLineUpdateRequest;
use App\Http\Resources\V1\Activity\ActivityLineResource;
use App\Models\Activity\ActivityLine;
use App\Models\Organization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

/**
 * Lines of the authenticated user: the work on a project on one day, with its description and time entries. Lines are
 * personal; other members only see the time entries.
 */
class ActivityLineController extends Controller
{
    /**
     * Get the lines of the authenticated user on a day
     *
     * @operationId getMyActivityLines
     *
     * @throws AuthorizationException
     */
    public function index(Organization $organization, ActivityLineIndexRequest $request): AnonymousResourceCollection
    {
        $this->checkPermission($organization, 'time-entries:create:own');

        $lines = ActivityLine::query()
            ->with('timeEntries:id')
            ->whereBelongsTo($this->user(), 'user')
            ->whereBelongsTo($organization, 'organization')
            ->where('date', $request->getDate())
            ->orderByDesc('is_default')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        return ActivityLineResource::collection($lines);
    }

    /**
     * Create a line
     *
     * A project (and task) has one default line per day: storing it again updates the existing one.
     *
     * @operationId createMyActivityLine
     *
     * @throws AuthorizationException
     */
    public function store(Organization $organization, ActivityLineStoreRequest $request): ActivityLineResource
    {
        $this->checkPermission($organization, 'time-entries:create:own');

        $attributes = [
            'user_id' => $this->user()->getKey(),
            'organization_id' => $organization->getKey(),
            'project_id' => $request->validated('project_id'),
            'task_id' => $request->validated('task_id'),
            'date' => $request->validated('date'),
            'is_default' => $request->boolean('is_default'),
        ];
        $line = $attributes['is_default']
            ? ActivityLine::query()->createOrFirst($attributes)
            : (new ActivityLine)->forceFill($attributes);
        $this->fill($line, $request);
        $line->save();

        return new ActivityLineResource($line->load('timeEntries:id'));
    }

    /**
     * Update a line
     *
     * Only the given fields are changed.
     *
     * @operationId updateMyActivityLine
     *
     * @throws AuthorizationException
     */
    public function update(Organization $organization, string $activityLine, ActivityLineUpdateRequest $request): ActivityLineResource
    {
        $this->checkPermission($organization, 'time-entries:create:own');
        $line = $this->findOwnLine($organization, $activityLine);

        DB::transaction(function () use ($line, $request): void {
            $this->fill($line, $request);
            if ($request->has('logged_seconds')) {
                $loggedSeconds = $request->validated('logged_seconds');
                $line->logged_seconds = $loggedSeconds === null ? null : (int) $loggedSeconds;
            }
            $line->save();
            if ($request->has('time_entry_ids')) {
                /** @var array<int, string> $timeEntryIds */
                $timeEntryIds = $request->validated('time_entry_ids');
                // A time entry belongs to one line, so it moves when it was linked to another one
                DB::table('activity_line_time_entries')
                    ->whereIn('time_entry_id', $timeEntryIds)
                    ->where('activity_line_id', '!=', $line->getKey())
                    ->delete();
                $line->timeEntries()->sync($timeEntryIds);
            }
        });

        return new ActivityLineResource($line->load('timeEntries:id'));
    }

    /**
     * Delete a line
     *
     * Its activity goes to the default line of the project. Time entries are kept.
     *
     * @operationId deleteMyActivityLine
     *
     * @throws AuthorizationException
     */
    public function destroy(Organization $organization, string $activityLine): JsonResponse
    {
        $this->checkPermission($organization, 'time-entries:create:own');
        $this->findOwnLine($organization, $activityLine)->delete();

        return response()->json(null, 204);
    }

    private function fill(ActivityLine $line, ActivityLineStoreRequest|ActivityLineUpdateRequest $request): void
    {
        if ($request->has('description')) {
            $line->description = $request->validated('description');
        }
        if ($request->has('entry_mode')) {
            $entryMode = $request->validated('entry_mode');
            $line->entry_mode = $entryMode === null ? null : ActivityEntryMode::from($entryMode);
        }
    }

    /**
     * Lines of other users are reported as not found, so their existence isn't revealed
     */
    private function findOwnLine(Organization $organization, string $id): ActivityLine
    {
        $line = ActivityLine::query()
            ->whereBelongsTo($this->user(), 'user')
            ->whereBelongsTo($organization, 'organization')
            ->whereKey($id)
            ->first();
        if ($line === null) {
            throw new ModelNotFoundException;
        }

        return $line;
    }
}
