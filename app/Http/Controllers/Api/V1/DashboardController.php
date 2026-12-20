<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\V1\Dashboard\DashboardEntriesRequest;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Tag;
use App\Models\TimeEntry;
use App\Service\BillableRateService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

/**
 * Data for the management dashboards (week, project and month), which aggregate in the browser.
 */
class DashboardController extends Controller
{
    /**
     * Get time entries for the dashboards
     *
     * All time entries of the organization in a period, or of one project, with the names of the member, project,
     * client and tags. `value` is the worth of the time entry in cents: the duration times the hourly rate. Unlike the
     * billable amount it is also filled for time entries that are not billable, with the rate that would apply (project
     * member, project, member, organization). `value` is null for members that can not see billable rates.
     *
     * @operationId getDashboardEntries
     *
     * @throws AuthorizationException
     */
    public function entries(Organization $organization, DashboardEntriesRequest $request, BillableRateService $billableRateService): JsonResponse
    {
        $this->checkPermission($organization, 'time-entries:view:all');
        $showValue = $billableRateService->canSeeBillableRates($organization, $this->member($organization));

        $query = TimeEntry::query()
            ->whereBelongsTo($organization, 'organization')
            ->with(['member.user:id,name', 'project:id,name,color,client_id,billable_rate', 'project.client:id,name'])
            ->orderBy('start');
        if ($request->getStart() !== null) {
            $query->where('start', '>=', $request->getStart());
        }
        if ($request->getEnd() !== null) {
            $query->where('start', '<', $request->getEnd());
        }
        if ($request->input('project_id') !== null) {
            $query->where('project_id', $request->input('project_id'));
        }
        if ($request->input('client_id') !== null) {
            $query->where('client_id', $request->input('client_id'));
        }
        $timeEntries = $query->get();

        $tagNames = Tag::query()
            ->whereBelongsTo($organization, 'organization')
            ->whereIn('id', $timeEntries->pluck('tags')->flatten()->unique()->values())
            ->pluck('name', 'id');
        $projectMemberRates = $showValue ? $this->projectMemberRates($timeEntries->pluck('project_id')->filter()->unique()->values()->all()) : [];
        $now = Carbon::now();

        $data = $timeEntries->map(function (TimeEntry $timeEntry) use ($tagNames, $showValue, $projectMemberRates, $organization, $now): array {
            $end = $timeEntry->end ?? $now;
            $duration = max(0, (int) $timeEntry->start->diffInSeconds($end));
            /** @var Member|null $member */
            $member = $timeEntry->member;
            /** @var Project|null $project */
            $project = $timeEntry->project;

            $rate = null;
            if ($showValue) {
                // Billable time entries keep the rate they were booked with, the others get the rate that would apply
                $rate = $timeEntry->billable && $timeEntry->billable_rate !== null
                    ? $timeEntry->billable_rate
                    : $projectMemberRates[$timeEntry->project_id.'|'.$timeEntry->member_id]
                        ?? $project->billable_rate
                        ?? $member->billable_rate
                        ?? $organization->billable_rate;
            }

            return [
                'id' => $timeEntry->getKey(),
                'start' => $timeEntry->start->toIso8601ZuluString(),
                'end' => $timeEntry->end?->toIso8601ZuluString(),
                'duration' => $duration,
                'member_id' => $timeEntry->member_id,
                'user_name' => $member?->user->name ?? '',
                'project_id' => $timeEntry->project_id,
                'project_name' => $project?->name,
                'project_color' => $project?->color,
                'client_id' => $project?->client_id,
                'client_name' => $project?->client?->name,
                'tags' => collect($timeEntry->tags ?? [])->map(fn (string $id): ?string => $tagNames->get($id))->filter()->values()->all(),
                'billable' => $timeEntry->billable,
                'description' => $timeEntry->description,
                'value' => $rate !== null ? (int) round($rate * $duration / 3600) : null,
            ];
        });

        return response()->json(['data' => $data->values()]);
    }

    /**
     * @param  array<int, string>  $projectIds
     * @return array<string, int> Hourly rates of project members, keyed by "{project_id}|{member_id}"
     */
    private function projectMemberRates(array $projectIds): array
    {
        return ProjectMember::query()
            ->whereIn('project_id', $projectIds)
            ->whereNotNull('billable_rate')
            ->get(['project_id', 'member_id', 'billable_rate'])
            ->mapWithKeys(fn (ProjectMember $projectMember): array => [
                $projectMember->project_id.'|'.$projectMember->member_id => $projectMember->billable_rate,
            ])
            ->all();
    }
}
