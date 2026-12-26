<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Activity;

use App\Http\Resources\V1\BaseResource;
use App\Models\Activity\ActivityLine;
use Illuminate\Http\Request;

/**
 * @property ActivityLine $resource
 */
class ActivityLineResource extends BaseResource
{
    /**
     * @return array<string, string|bool|int|null|array<int, string>>
     */
    public function toArray(Request $request): array
    {
        return [
            /** ID */
            'id' => $this->resource->id,
            /** ID of the project */
            'project_id' => $this->resource->project_id,
            /** ID of the task */
            'task_id' => $this->resource->task_id,
            /** Day in the timezone of the user (Y-m-d) */
            'date' => $this->resource->date,
            /** The default line gets the activity of the project that isn't assigned to a specific line */
            'is_default' => $this->resource->is_default,
            /** Description of the work */
            'description' => $this->resource->description,
            /** "total" for one time entry with the day total, "blocks" for one per block of work, null for the preference of the user */
            'entry_mode' => $this->resource->entry_mode?->value,
            /** Activity in seconds when the time entries were created or last updated */
            'logged_seconds' => $this->resource->logged_seconds,
            /** IDs of the time entries created for this line */
            'time_entry_ids' => array_values($this->resource->timeEntries->pluck('id')->all()),
        ];
    }
}
