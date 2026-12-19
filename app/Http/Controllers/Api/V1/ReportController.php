<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\ReportVisibility;
use App\Enums\Weekday;
use App\Http\Requests\V1\Report\ReportIndexRequest;
use App\Http\Requests\V1\Report\ReportStoreRequest;
use App\Http\Requests\V1\Report\ReportUpdateRequest;
use App\Http\Resources\V1\Report\DetailedReportResource;
use App\Http\Resources\V1\Report\ReportCollection;
use App\Models\Organization;
use App\Models\Report;
use App\Service\Dto\ReportPropertiesDto;
use App\Service\ReportService;
use App\Service\TimezoneService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

class ReportController extends Controller
{
    /**
     * @throws AuthorizationException
     */
    protected function checkPermission(Organization $organization, string $permission, ?Report $report = null): void
    {
        parent::checkPermission($organization, $permission);
        if ($report !== null && $report->organization_id !== $organization->id) {
            throw new AuthorizationException('Report does not belong to organization');
        }
    }

    /**
     * Checks a permission for a single report. A private report can only be accessed by the user that created it,
     * with either the organization wide permission (e.g. "reports:view") or the own permission (e.g. "reports:view:own").
     * Reports that are visible for the organization need the organization wide permission.
     *
     * @param  'view'|'update'|'delete'  $action
     *
     * @throws AuthorizationException
     */
    private function checkReportPermission(Organization $organization, Report $report, string $action): void
    {
        if ($report->organization_id !== $organization->id) {
            throw new AuthorizationException('Report does not belong to organization');
        }
        if ($report->visibility === ReportVisibility::Private) {
            if ($report->user_id !== $this->user()->getKey()) {
                throw new AuthorizationException;
            }
            $this->checkAnyPermission($organization, ['reports:'.$action, 'reports:'.$action.':own']);

            return;
        }
        parent::checkPermission($organization, 'reports:'.$action);
    }

    /**
     * Public reports aggregate all time entries of the organization and are not scoped to the visibility of
     * the user that created them, so only users that can see all projects and time entries may create or
     * update (and thereby publish) reports.
     *
     * @throws AuthorizationException
     */
    private function checkCanExposeOrganizationData(Organization $organization): void
    {
        $this->checkPermission($organization, 'projects:view:all');
        $this->checkPermission($organization, 'time-entries:view:all');
    }

    /**
     * Get reports
     *
     * @throws AuthorizationException
     *
     * @operationId getReports
     */
    public function index(Organization $organization, ReportIndexRequest $request): ReportCollection
    {
        $this->checkAnyPermission($organization, ['reports:view', 'reports:view:own']);
        $canViewOrganizationReports = $this->hasPermission($organization, 'reports:view');
        $userId = $this->user()->getKey();

        $reports = Report::query()
            ->orderBy('created_at', 'desc')
            ->orderBy('id')
            ->whereBelongsTo($organization, 'organization')
            ->where(function (Builder $builder) use ($canViewOrganizationReports, $userId): void {
                /** @var Builder<Report> $builder */
                $builder->where(function (Builder $builder) use ($userId): void {
                    /** @var Builder<Report> $builder */
                    $builder->where('visibility', ReportVisibility::Private->value)
                        ->where('user_id', $userId);
                });
                if ($canViewOrganizationReports) {
                    $builder->orWhere('visibility', ReportVisibility::Organization->value);
                }
            })
            ->paginate(config('app.pagination_per_page_default'));

        return new ReportCollection($reports);
    }

    /**
     * Get report
     *
     * @throws AuthorizationException
     *
     * @operationId getReport
     */
    public function show(Organization $organization, Report $report): DetailedReportResource
    {
        $this->checkReportPermission($organization, $report, 'view');

        return new DetailedReportResource($report);
    }

    /**
     * Create report
     *
     * A report is a saved set of filters. Set `is_public` to `true` to share it: the response then contains the `shareable_link` that can be opened without logging in.
     *
     * @throws AuthorizationException
     *
     * @operationId createReport
     */
    public function store(Organization $organization, ReportStoreRequest $request, TimezoneService $timezoneService, ReportService $reportService): DetailedReportResource
    {
        $canCreateOrganizationReports = $this->hasPermission($organization, 'reports:create');
        if (! $canCreateOrganizationReports) {
            $this->checkPermission($organization, 'reports:create:own');
        }
        $visibility = $request->getVisibility();
        $isPublic = $request->getIsPublic();
        if (! $canCreateOrganizationReports && ($visibility !== ReportVisibility::Private || $isPublic)) {
            // Members that can only create their own reports, can only create private reports
            throw new AuthorizationException;
        }
        if ($visibility === ReportVisibility::Organization || $isPublic) {
            $this->checkCanExposeOrganizationData($organization);
        }
        $user = $this->user();
        $canViewAllTimeEntries = $this->hasPermission($organization, 'time-entries:view:all');

        $report = new Report;
        $report->name = $request->getName();
        $report->description = $request->getDescription();
        $report->visibility = $visibility;
        $report->user()->associate($user);
        $report->is_public = $isPublic;
        $properties = new ReportPropertiesDto;
        $properties->group = $request->getPropertyGroup();
        $properties->subGroup = $request->getPropertySubGroup();
        $properties->historyGroup = $request->getPropertyHistoryGroup();
        $properties->start = $request->getPropertyStart();
        $properties->end = $request->getPropertyEnd();
        $properties->active = $request->getPropertyActive();
        // Members that can only see their own time entries, can only create reports about their own time entries
        $properties->setMemberIds($canViewAllTimeEntries ? $request->input('properties.member_ids', null) : [$this->member($organization)->getKey()]);
        $properties->billable = $request->getPropertyBillable();
        $properties->setClientIds($request->input('properties.client_ids', null));
        $properties->setProjectIds($request->input('properties.project_ids', null));
        $properties->setTagIds($request->input('properties.tag_ids', null));
        $properties->setTagMatchType($request->getPropertyTagMatchType());
        $properties->setTaskIds($request->input('properties.task_ids', null));
        $properties->weekStart = $request->has('properties.week_start') ? Weekday::from($request->input('properties.week_start')) : $user->week_start;
        $timezone = $user->timezone;
        if ($request->has('properties.timezone')) {
            if ($timezoneService->isValid($request->input('properties.timezone'))) {
                $timezone = $request->input('properties.timezone');
            }
            if ($timezoneService->mapLegacyTimezone($request->input('properties.timezone')) !== null) {
                $timezone = $timezoneService->mapLegacyTimezone($request->input('properties.timezone'));
            }
        }
        $properties->timezone = $timezone;
        $properties->roundingType = $request->getPropertyRoundingType();
        $properties->roundingMinutes = $request->getPropertyRoundingMinutes();
        $properties->timeEntryType = $request->getPropertyTimeEntryType();
        $report->properties = $properties;
        if ($isPublic) {
            $report->share_secret = $reportService->generateSecret();
            $report->public_until = $request->getPublicUntil();
        } else {
            $report->share_secret = null;
            $report->public_until = null;
        }
        $report->organization()->associate($organization);
        $report->save();

        return new DetailedReportResource($report);
    }

    /**
     * Update report
     *
     * @throws AuthorizationException
     *
     * @operationId updateReport
     */
    public function update(Organization $organization, Report $report, ReportUpdateRequest $request, ReportService $reportService): DetailedReportResource
    {
        $this->checkReportPermission($organization, $report, 'update');
        $canManageOrganizationReports = $this->hasPermission($organization, 'reports:update');
        $visibility = $request->getVisibility() ?? $report->visibility;
        $isPublic = $request->has('is_public') ? $request->getIsPublic() : $report->is_public;
        if (! $canManageOrganizationReports && ($visibility !== ReportVisibility::Private || $isPublic)) {
            throw new AuthorizationException;
        }
        if ($visibility === ReportVisibility::Private && $report->user_id !== $this->user()->getKey()) {
            // Only the creator can make a report private, otherwise nobody could see it anymore
            throw new AuthorizationException;
        }
        if ($visibility === ReportVisibility::Organization || $isPublic) {
            $this->checkCanExposeOrganizationData($organization);
        }

        $report->visibility = $visibility;
        if ($request->has('name')) {
            $report->name = $request->getName();
        }
        if ($request->has('description')) {
            $report->description = $request->getDescription();
        }
        if ($request->has('is_public') && $request->getIsPublic() !== $report->is_public) {
            $isPublic = $request->getIsPublic();
            $report->is_public = $isPublic;
            if ($isPublic) {
                $report->share_secret = $reportService->generateSecret();
                $report->public_until = $request->getPublicUntil();
            } else {
                $report->share_secret = null;
                $report->public_until = null;
            }
        } elseif ($report->is_public && $request->has('public_until')) {
            // Allow updating expiration date on already-public reports
            $report->public_until = $request->getPublicUntil();
        }
        $report->save();

        return new DetailedReportResource($report);
    }

    /**
     * Delete report
     *
     * @throws AuthorizationException
     *
     * @operationId deleteReport
     */
    public function destroy(Organization $organization, Report $report): JsonResponse
    {
        $this->checkReportPermission($organization, $report, 'delete');

        $report->delete();

        return response()->json(null, 204);
    }
}
