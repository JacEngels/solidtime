<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Activity;

use App\Http\Resources\V1\BaseResource;
use App\Models\Activity\ActivityRule;
use Illuminate\Http\Request;

/**
 * @property ActivityRule $resource
 */
class ActivityRuleResource extends BaseResource
{
    /**
     * @return array<string, string|bool|int|null>
     */
    public function toArray(Request $request): array
    {
        return [
            /** ID */
            'id' => $this->resource->id,
            /** ID of the organization */
            'organization_id' => $this->resource->organization_id,
            /** ID of the project of suggested time entries */
            'project_id' => $this->resource->project_id,
            /** ID of the task of suggested time entries */
            'task_id' => $this->resource->task_id,
            /** Description of suggested time entries */
            'description' => $this->resource->description,
            /** Whether suggested time entries are billable; null uses the default of the project */
            'billable' => $this->resource->billable,
            /** Application name to match */
            'app_pattern' => $this->resource->app_pattern,
            /** How app_pattern is compared: "equals", "contains" or "starts_with" (case-insensitive) */
            'app_match' => $this->resource->app_match->value,
            /** Text to match in the window title */
            'title_pattern' => $this->resource->title_pattern,
            /** How title_pattern is compared */
            'title_match' => $this->resource->title_match->value,
            /** Text to match in the URL */
            'url_pattern' => $this->resource->url_pattern,
            /** How url_pattern is compared */
            'url_match' => $this->resource->url_match->value,
            /** Rules with a higher priority win when several rules match */
            'priority' => $this->resource->priority,
            /** Gaps up to this many minutes are bridged */
            'merge_gap_minutes' => $this->resource->merge_gap_minutes,
            /** Suggestions shorter than this many minutes are left out */
            'min_duration_minutes' => $this->resource->min_duration_minutes,
            /** Created at (ISO 8601 in UTC) */
            'created_at' => $this->formatDateTime($this->resource->created_at),
        ];
    }
}
