<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Activity;

use App\Http\Resources\V1\BaseResource;
use App\Models\Activity\ActivityIdlePeriod;
use Illuminate\Http\Request;

/**
 * @property ActivityIdlePeriod $resource
 */
class ActivityIdlePeriodResource extends BaseResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, string|null>
     */
    public function toArray(Request $request): array
    {
        return [
            /** ID */
            'id' => $this->resource->id,
            /** ID of the device */
            'device_id' => $this->resource->device_id,
            /** Start (ISO 8601 in UTC) */
            'start' => $this->formatDateTime($this->resource->start),
            /** End (ISO 8601 in UTC) */
            'end' => $this->formatDateTime($this->resource->end),
        ];
    }
}
