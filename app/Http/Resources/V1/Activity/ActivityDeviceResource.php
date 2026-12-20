<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Activity;

use App\Http\Resources\V1\BaseResource;
use App\Models\Activity\ActivityDevice;
use Illuminate\Http\Request;

/**
 * @property ActivityDevice $resource
 */
class ActivityDeviceResource extends BaseResource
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
            /** Name of the device */
            'name' => $this->resource->name,
            /** Platform of the device, e.g. "darwin", "win32" or "linux" */
            'platform' => $this->resource->platform,
            /** When the device last uploaded activity */
            'last_seen_at' => $this->formatDateTime($this->resource->last_seen_at),
        ];
    }
}
