<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\CustomField;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\CustomField;
use App\Models\Organization;
use App\Service\CustomFieldService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Validator;

/**
 * @property Organization $organization Organization from model binding
 * @property CustomField|null $customField Custom field from model binding
 */
class CustomFieldUpdateRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule>>
     */
    public function rules(): array
    {
        return [
            // Name of the custom field shown in the UI
            'name' => [
                'required',
                'string',
                'min:1',
                'max:255',
            ],
            // Whether a value may only be used once per organization
            'is_unique' => [
                'boolean',
            ],
            // Whether the field is shown as a (sortable) column in the table of the entity
            'show_in_table' => [
                'boolean',
            ],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $customField = $this->customField;
                if ($customField === null || ! $this->boolean('is_unique') || $customField->is_unique) {
                    return;
                }
                if (app(CustomFieldService::class)->clientValuesHaveDuplicates($this->organization, $customField->key)) {
                    $validator->errors()->add('is_unique', __('validation.custom_field_has_duplicate_values'));
                }
            },
        ];
    }
}
