<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\CustomField;

use App\Enums\CustomFieldEntityType;
use App\Http\Requests\V1\BaseFormRequest;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

class CustomFieldIndexRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|Enum>>
     */
    public function rules(): array
    {
        return [
            // Filter by entity type
            'entity_type' => [
                'string',
                Rule::enum(CustomFieldEntityType::class),
            ],
        ];
    }

    public function getFilterEntityType(): ?CustomFieldEntityType
    {
        return $this->has('entity_type') ? CustomFieldEntityType::from((string) $this->input('entity_type')) : null;
    }
}
