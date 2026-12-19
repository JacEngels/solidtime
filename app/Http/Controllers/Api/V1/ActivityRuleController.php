<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\ActivityRuleMatch;
use App\Http\Requests\V1\ActivityRule\ActivityRuleStoreRequest;
use App\Http\Requests\V1\ActivityRule\ActivityRuleUpdateRequest;
use App\Http\Resources\V1\Activity\ActivityRuleResource;
use App\Models\Activity\ActivityRule;
use App\Models\Organization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Activity rules of the authenticated user in an organization. Like activity, rules are personal: other members,
 * also owners and admins, can't see them.
 */
class ActivityRuleController extends Controller
{
    /**
     * Get the activity rules of the authenticated user in the organization, highest priority first
     *
     * @operationId getMyActivityRules
     *
     * @throws AuthorizationException
     */
    public function index(Organization $organization): AnonymousResourceCollection
    {
        $this->checkPermission($organization, 'time-entries:create:own');

        $rules = ActivityRule::query()
            ->whereBelongsTo($this->user(), 'user')
            ->whereBelongsTo($organization, 'organization')
            ->orderByDesc('priority')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        return ActivityRuleResource::collection($rules);
    }

    /**
     * Create an activity rule
     *
     * @operationId createMyActivityRule
     *
     * @throws AuthorizationException
     */
    public function store(Organization $organization, ActivityRuleStoreRequest $request): ActivityRuleResource
    {
        $this->checkPermission($organization, 'time-entries:create:own');

        $rule = new ActivityRule;
        $rule->user()->associate($this->user());
        $rule->organization()->associate($organization);
        $this->fill($rule, $request);
        $rule->save();

        return new ActivityRuleResource($rule);
    }

    /**
     * Update an activity rule
     *
     * @operationId updateMyActivityRule
     *
     * @throws AuthorizationException
     */
    public function update(Organization $organization, string $activityRule, ActivityRuleUpdateRequest $request): ActivityRuleResource
    {
        $this->checkPermission($organization, 'time-entries:create:own');
        $rule = $this->findOwnRule($organization, $activityRule);
        $this->fill($rule, $request);
        $rule->save();

        return new ActivityRuleResource($rule);
    }

    /**
     * Delete an activity rule
     *
     * @operationId deleteMyActivityRule
     *
     * @throws AuthorizationException
     */
    public function destroy(Organization $organization, string $activityRule): JsonResponse
    {
        $this->checkPermission($organization, 'time-entries:create:own');
        $this->findOwnRule($organization, $activityRule)->delete();

        return response()->json(null, 204);
    }

    /**
     * Rules of other users are reported as not found, so their existence isn't revealed
     */
    private function findOwnRule(Organization $organization, string $id): ActivityRule
    {
        $rule = ActivityRule::query()
            ->whereBelongsTo($this->user(), 'user')
            ->whereBelongsTo($organization, 'organization')
            ->whereKey($id)
            ->first();
        if ($rule === null) {
            throw new ModelNotFoundException;
        }

        return $rule;
    }

    private function fill(ActivityRule $rule, ActivityRuleStoreRequest $request): void
    {
        $rule->project_id = $request->input('project_id');
        $rule->task_id = $request->input('task_id');
        $rule->description = $this->text($request->input('description'));
        $rule->billable = $request->has('billable') && $request->input('billable') !== null ? $request->boolean('billable') : null;
        $rule->app_pattern = $this->text($request->input('app_pattern'));
        $rule->app_match = ActivityRuleMatch::from($request->input('app_match') ?? ActivityRuleMatch::Equals->value);
        $rule->title_pattern = $this->text($request->input('title_pattern'));
        $rule->title_match = ActivityRuleMatch::from($request->input('title_match') ?? ActivityRuleMatch::Contains->value);
        $rule->url_pattern = $this->text($request->input('url_pattern'));
        $rule->url_match = ActivityRuleMatch::from($request->input('url_match') ?? ActivityRuleMatch::Contains->value);
        $rule->priority = (int) ($request->input('priority') ?? 0);
        $rule->merge_gap_minutes = (int) ($request->input('merge_gap_minutes') ?? 5);
        $rule->min_duration_minutes = (int) ($request->input('min_duration_minutes') ?? 5);
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
