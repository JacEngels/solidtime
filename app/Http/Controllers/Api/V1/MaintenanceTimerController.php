<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Api\OverlappingTimeEntryApiException;
use App\Exceptions\Api\TimeEntryIncompleteApiException;
use App\Exceptions\Api\TimeEntryStillRunningApiException;
use App\Http\Requests\V1\MaintenanceTimer\MaintenanceTimerStartRequest;
use App\Http\Resources\V1\TimeEntry\TimeEntryResource;
use App\Jobs\RecalculateSpentTimeForProject;
use App\Models\Organization;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Service\ColorService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Timer for website maintenance, used by the browser extension in the WordPress admin bar. The time is always booked
 * on the project "Onderhoud: {domain}", which is created (public, without client) when it does not exist yet. Members
 * that can not create projects themselves can still start such a timer.
 */
class MaintenanceTimerController extends Controller
{
    public const string PROJECT_PREFIX = 'Onderhoud: ';

    /**
     * Timers can only be stopped with a description, and the extension has no field to enter one.
     */
    public const string DEFAULT_DESCRIPTION = 'Onderhoud';

    /**
     * Get the running timer for the browser extension
     *
     * Returns the running time entry of the authenticated user (or null) with the name and color of its project, also
     * for members that can not view projects themselves.
     *
     * @operationId getMaintenanceTimer
     *
     * @throws AuthorizationException
     */
    public function show(Organization $organization): JsonResponse
    {
        $this->checkPermission($organization, 'time-entries:view:own');
        $member = $this->member($organization);

        $timeEntry = TimeEntry::query()
            ->where('user_id', $member->user_id)
            ->whereNull('end')
            ->with('project')
            ->orderByDesc('start')
            ->first();

        return response()->json([
            'data' => $timeEntry !== null ? (new TimeEntryResource($timeEntry))->resolve() : null,
            'project' => $this->projectSummary($timeEntry?->project),
        ]);
    }

    /**
     * Stop the running timer for the browser extension
     *
     * Stops the running time entry of the authenticated user. Does nothing when no timer is running.
     * Fails when the timer has no project or description yet.
     *
     * @operationId stopMaintenanceTimer
     *
     * @throws AuthorizationException|TimeEntryIncompleteApiException
     */
    public function stop(Organization $organization): JsonResponse
    {
        $this->checkPermission($organization, 'time-entries:update:own');
        $member = $this->member($organization);

        $lock = Cache::lock('time-entries:running:'.$member->user_id, 10);
        $lock->block(5);
        try {
            $this->stopRunning($member->user_id, Carbon::now()->startOfSecond());
        } finally {
            $lock->release();
        }

        return response()->json(['data' => null, 'project' => null]);
    }

    /**
     * Start a maintenance timer for a website
     *
     * Starts a time entry for the authenticated member on the project "Onderhoud: {domain}" (created when missing).
     * With `stop_running`, a running time entry of the user is stopped first,
     * which fails when it has no project or description yet.
     *
     * @operationId startMaintenanceTimer
     *
     * @throws AuthorizationException|TimeEntryStillRunningApiException|TimeEntryIncompleteApiException|OverlappingTimeEntryApiException
     */
    public function start(Organization $organization, MaintenanceTimerStartRequest $request, ColorService $colorService): TimeEntryResource
    {
        $this->checkPermission($organization, 'time-entries:create:own');
        $member = $this->member($organization);
        $domain = $request->getDomain();

        $lock = Cache::lock('time-entries:running:'.$member->user_id, 10);
        $lock->block(5);

        try {
            $timeEntry = DB::transaction(function () use ($organization, $member, $domain, $request, $colorService): TimeEntry {
                $now = Carbon::now()->startOfSecond();

                $running = TimeEntry::query()->where('user_id', $member->user_id)->whereNull('end')->exists();
                if ($running) {
                    if (! $request->getStopRunning()) {
                        throw new TimeEntryStillRunningApiException;
                    }
                    $this->stopRunning($member->user_id, $now);
                }

                if ($organization->prevent_overlapping_time_entries && TimeEntry::query()
                    ->where('organization_id', $organization->getKey())
                    ->where('member_id', $member->getKey())
                    ->where('start', '<=', $now)
                    ->where('end', '>', $now)
                    ->exists()) {
                    throw new OverlappingTimeEntryApiException;
                }

                $project = $this->findOrCreateProject($organization, $domain, $colorService);

                $timeEntry = new TimeEntry;
                $timeEntry->start = $now;
                $timeEntry->end = null;
                $timeEntry->description = self::DEFAULT_DESCRIPTION;
                $timeEntry->billable = $project->is_billable && $this->canUseBillableRates($organization);
                $timeEntry->tags = [];
                $timeEntry->member()->associate($member);
                $timeEntry->user_id = $member->user_id;
                $timeEntry->project()->associate($project);
                $timeEntry->client()->associate($project->client);
                $timeEntry->organization()->associate($organization);
                $timeEntry->setComputedAttributeValue('billable_rate');
                $timeEntry->save();

                RecalculateSpentTimeForProject::dispatch($project);

                return $timeEntry;
            });
        } finally {
            $lock->release();
        }

        return (new TimeEntryResource($timeEntry))->additional([
            'project' => $this->projectSummary($timeEntry->project),
        ]);
    }

    /**
     * @throws TimeEntryIncompleteApiException
     */
    private function stopRunning(string $userId, Carbon $now): void
    {
        $running = TimeEntry::query()->where('user_id', $userId)->whereNull('end')->with('project')->get();
        if ($running->contains(fn (TimeEntry $entry): bool => ! $entry->canBeStopped())) {
            throw new TimeEntryIncompleteApiException;
        }
        foreach ($running as $entry) {
            $entry->end = $now->copy()->max($entry->start);
            $entry->save();
            if ($entry->project !== null) {
                RecalculateSpentTimeForProject::dispatch($entry->project);
            }
        }
    }

    /**
     * @return array{id: string, name: string, color: string}|null
     */
    private function projectSummary(?Project $project): ?array
    {
        if ($project === null) {
            return null;
        }

        return [
            'id' => $project->getKey(),
            'name' => $project->name,
            'color' => $project->color,
        ];
    }

    private function findOrCreateProject(Organization $organization, string $domain, ColorService $colorService): Project
    {
        $name = self::PROJECT_PREFIX.$domain;

        // Any project with that name counts (also when a client was assigned to it later), active ones first
        $project = Project::query()
            ->whereBelongsTo($organization, 'organization')
            ->where('name', $name)
            ->orderByRaw('archived_at is not null')
            ->orderBy('created_at')
            ->first();
        if ($project !== null) {
            return $project;
        }

        $project = new Project;
        $project->name = $name;
        $project->color = $colorService->getRandomColor($name);
        $project->is_billable = false;
        $project->is_public = true;
        $project->organization()->associate($organization);
        $project->save();

        return $project;
    }
}
