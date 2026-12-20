<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Activity;

use App\Http\Resources\V1\BaseResource;
use App\Models\Activity\Activity;
use Illuminate\Http\Request;

/**
 * @property Activity $resource
 */
class ActivityResource extends BaseResource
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
            /** Name of the application */
            'app_name' => $this->resource->app_name,
            /** Title of the window */
            'window_title' => $this->resource->window_title,
            /** URL of the page (browsers only) */
            'url' => $this->resource->url,
            /** Domain of the URL without "www." */
            'domain' => $this->resource->domain,
        ];
    }
}
