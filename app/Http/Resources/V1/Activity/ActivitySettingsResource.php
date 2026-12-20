<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Activity;

use App\Http\Resources\V1\BaseResource;
use App\Models\Activity\ActivitySettings;
use Illuminate\Http\Request;

/**
 * @property ActivitySettings $resource
 */
class ActivitySettingsResource extends BaseResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, bool|int|array<int, string>>
     */
    public function toArray(Request $request): array
    {
        return [
            /** Whether activity may be uploaded and is shown in the timeline */
            'enabled' => $this->resource->enabled,
            /** Number of days after which activity is deleted automatically */
            'retention_days' => $this->resource->retention_days,
            /** @var array<int, string> $excluded_apps Applications of which no activity is stored */
            'excluded_apps' => array_values($this->resource->excluded_apps),
            /** @var array<int, string> $excluded_domains Domains (including subdomains) of which no activity is stored */
            'excluded_domains' => array_values($this->resource->excluded_domains),
        ];
    }
}
