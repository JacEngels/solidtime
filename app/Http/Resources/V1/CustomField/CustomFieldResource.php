<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\CustomField;

use App\Http\Resources\V1\BaseResource;
use App\Models\CustomField;
use Illuminate\Http\Request;

/**
 * @property CustomField $resource
 */
class CustomFieldResource extends BaseResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, string|bool|null>
     */
    public function toArray(Request $request): array
    {
        return [
            /** ID */
            'id' => $this->resource->id,
            /** Entity the custom field belongs to */
            'entity_type' => $this->resource->entity_type->value,
            /** Machine readable key, used in the custom_fields object of the entity */
            'key' => $this->resource->key,
            /** Name shown in the UI */
            'name' => $this->resource->name,
            /** Whether a value may only be used once per organization */
            'is_unique' => $this->resource->is_unique,
            /** Whether the field is shown as a (sortable) column in the table of the entity */
            'show_in_table' => $this->resource->show_in_table,
            /** When the custom field was created */
            'created_at' => $this->formatDateTime($this->resource->created_at),
            /** When the custom field was last updated */
            'updated_at' => $this->formatDateTime($this->resource->updated_at),
        ];
    }
}
