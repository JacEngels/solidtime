<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Client;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Client;
use App\Models\Organization;
use App\Service\CustomFieldService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Validator;
use Korridor\LaravelModelValidationRules\Rules\UniqueEloquent;

/**
 * @property Organization $organization Organization from model binding
 */
class ClientStoreRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule>>
     */
    public function rules(): array
    {
        return [
            'name' => [
                'required',
                'string',
                'min:1',
                'max:255',
                UniqueEloquent::make(Client::class, 'name', function (Builder $builder): Builder {
                    /** @var Builder<Client> $builder */
                    return $builder->whereBelongsTo($this->organization, 'organization');
                })->withCustomTranslation('validation.client_name_already_exists'),
            ],
            // Values of the custom fields of the organization (custom field key => value)
            ...app(CustomFieldService::class)->valueRules(),
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $values = $this->input('custom_fields');
                if (is_array($values)) {
                    app(CustomFieldService::class)->validateClientValues($validator, $this->organization, $values, null);
                }
            },
        ];
    }

    /**
     * @return array<array-key, mixed>
     */
    public function getCustomFields(): array
    {
        $values = $this->input('custom_fields');

        return is_array($values) ? $values : [];
    }
}
