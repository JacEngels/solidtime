<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Activity;

use App\Http\Resources\V1\BaseResource;
use App\Models\Activity\ActivityIcon;
use Illuminate\Http\Request;

/**
 * @property ActivityIcon $resource
 */
class ActivityIconResource extends BaseResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, string|null>
     */
    public function toArray(Request $request): array
    {
        return [
            /** "app" or "domain" */
            'kind' => $this->resource->kind,
            /** Lower case app name or domain */
            'name' => $this->resource->name,
            /** Image as data URL */
            'icon' => $this->resource->icon,
            /** When the icon was last uploaded (ISO 8601) */
            'updated_at' => $this->formatDateTime($this->resource->updated_at),
        ];
    }
}
