<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Api\OverlappingTimeEntryApiException;
use App\Exceptions\Api\TimeEntryStillRunningApiException;
use App\Http\Requests\V1\MaintenanceTimer\MaintenanceTimerStartRequest;
use App\Http\Resources\V1\TimeEntry\TimeEntryResource;
use App\Jobs\RecalculateSpentTimeForProject;
use App\Models\Organization;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Service\ColorService;
use Illuminate\Auth\Access\AuthorizationException;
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
     * Start a maintenance timer for a website
     *
     * Starts a time entry for the authenticated member on the project "Onderhoud: {domain}" (created when missing).
     * With `stop_running`, a running time entry of the user is stopped first.
     *
     * @operationId startMaintenanceTimer
     *
     * @throws AuthorizationException|TimeEntryStillRunningApiException|OverlappingTimeEntryApiException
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

                $running = TimeEntry::query()->where('user_id', $member->user_id)->whereNull('end')->get();
                if ($running->isNotEmpty()) {
                    if (! $request->getStopRunning()) {
                        throw new TimeEntryStillRunningApiException;
                    }
                    foreach ($running as $entry) {
                        $entry->end = $now->copy()->max($entry->start);
                        $entry->save();
                        if ($entry->project !== null) {
                            RecalculateSpentTimeForProject::dispatch($entry->project);
                        }
                    }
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
                $timeEntry->description = '';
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

        /** @var Project $project */
        $project = $timeEntry->project;

        return (new TimeEntryResource($timeEntry))->additional([
            'project' => [
                'id' => $project->getKey(),
                'name' => $project->name,
                'color' => $project->color,
            ],
        ]);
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
