<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\CustomField;

use App\Enums\CustomFieldEntityType;
use App\Http\Requests\V1\BaseFormRequest;
use App\Models\CustomField;
use App\Models\Organization;
use App\Service\CustomFieldService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Korridor\LaravelModelValidationRules\Rules\UniqueEloquent;

/**
 * @property Organization $organization Organization from model binding
 */
class CustomFieldStoreRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|Enum>>
     */
    public function rules(): array
    {
        return [
            // Entity the custom field belongs to
            'entity_type' => [
                'required',
                'string',
                Rule::enum(CustomFieldEntityType::class),
            ],
            // Machine readable key (lowercase letters, numbers and underscores, starting with a letter), can not be changed later
            'key' => [
                'required',
                'string',
                'regex:'.CustomFieldService::KEY_REGEX,
                UniqueEloquent::make(CustomField::class, 'key', function (Builder $builder): Builder {
                    /** @var Builder<CustomField> $builder */
                    return $builder->whereBelongsTo($this->organization, 'organization')
                        ->where('entity_type', (string) $this->input('entity_type'));
                })->withCustomTranslation('validation.custom_field_key_already_exists'),
            ],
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

    public function getEntityType(): CustomFieldEntityType
    {
        return CustomFieldEntityType::from((string) $this->input('entity_type'));
    }
}
