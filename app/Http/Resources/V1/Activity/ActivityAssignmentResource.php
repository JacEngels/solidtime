<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Activity;

use App\Http\Resources\V1\BaseResource;
use App\Models\Activity\ActivityAssignment;
use Illuminate\Http\Request;

/**
 * @property ActivityAssignment $resource
 */
class ActivityAssignmentResource extends BaseResource
{
    /**
     * @return array<string, string|null>
     */
    public function toArray(Request $request): array
    {
        return [
            /** ID of the activity */
            'activity_id' => $this->resource->activity_id,
            /** Start of the assigned part (ISO 8601 in UTC); null for the start of the activity */
            'start' => $this->formatDateTime($this->resource->start),
            /** End of the assigned part (ISO 8601 in UTC); null for the end of the activity */
            'end' => $this->formatDateTime($this->resource->end),
            /** "project", "not_work" or "unassigned" (which also keeps rules from assigning it) */
            'type' => $this->resource->type->value,
            /** ID of the project */
            'project_id' => $this->resource->project_id,
            /** ID of the line of the project; null for the default line */
            'activity_line_id' => $this->resource->activity_line_id,
        ];
    }
}
