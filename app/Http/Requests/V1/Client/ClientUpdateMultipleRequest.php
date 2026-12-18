<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Client;

use App\Enums\CustomFieldEntityType;
use App\Http\Requests\V1\BaseFormRequest;
use App\Models\CustomField;
use App\Models\Organization;
use App\Service\CustomFieldService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Validator;

/**
 * @property Organization $organization Organization from model binding
 */
class ClientUpdateMultipleRequest extends BaseFormRequest
{
    public const int MAX_CLIENTS = 500;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule>>
     */
    public function rules(): array
    {
        return [
            // Clients to update, max. 500 per request
            'clients' => [
                'required',
                'array',
                'min:1',
                'max:'.self::MAX_CLIENTS,
            ],
            // ID of the client, either id or name is required
            'clients.*.id' => [
                'required_without:clients.*.name',
                'string',
                'uuid',
            ],
            // Name of the client (exact match), used to find the client if no id is given
            'clients.*.name' => [
                'required_without:clients.*.id',
                'string',
                'max:255',
            ],
            // Values of the custom fields (custom field key => value). Only the given keys are changed, null or an empty string removes a value.
            'clients.*.custom_fields' => [
                'required',
                'array',
            ],
            'clients.*.custom_fields.*' => [
                'nullable',
                'string',
                'max:'.CustomFieldService::MAX_VALUE_LENGTH,
            ],
        ];
    }

    /**
     * Unknown keys and duplicate unique values within the request are validation errors.
     * Conflicts with values of other clients in the database are reported per client in the response.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $clients = $this->input('clients');
                if (! is_array($clients)) {
                    return;
                }
                $definitions = app(CustomFieldService::class)->definitions($this->organization, CustomFieldEntityType::Client);
                /** @var array<string, array<string, true>> $seenUniqueValues */
                $seenUniqueValues = [];
                foreach ($clients as $index => $client) {
                    if (! is_array($client) || ! is_array($client['custom_fields'] ?? null)) {
                        continue;
                    }
                    foreach ($client['custom_fields'] as $key => $value) {
                        $key = (string) $key;
                        $attribute = 'clients.'.$index.'.custom_fields.'.$key;
                        /** @var CustomField|null $definition */
                        $definition = $definitions->get($key);
                        if ($definition === null) {
                            $validator->errors()->add($attribute, __('validation.custom_field_unknown', ['key' => $key]));

                            continue;
                        }
                        if (! $definition->is_unique || ! is_string($value) || trim($value) === '') {
                            continue;
                        }
                        $value = trim($value);
                        if (isset($seenUniqueValues[$key][$value])) {
                            $validator->errors()->add($attribute, __('validation.custom_field_value_duplicate_in_request', ['name' => $definition->name]));
                        }
                        $seenUniqueValues[$key][$value] = true;
                    }
                }
            },
        ];
    }

    /**
     * @return array<int, array{id?: string, name?: string, custom_fields: array<array-key, mixed>}>
     */
    public function getClients(): array
    {
        /** @var array<int, array{id?: string, name?: string, custom_fields: array<array-key, mixed>}> $clients */
        $clients = $this->validated('clients');

        return $clients;
    }
}
