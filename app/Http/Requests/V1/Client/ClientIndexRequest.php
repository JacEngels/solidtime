<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Client;

use App\Http\Requests\V1\BaseFormRequest;
use App\Service\CustomFieldService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Validator;

class ClientIndexRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule>>
     */
    public function rules(): array
    {
        return [
            'page' => [
                'integer',
                'min:1',
                'max:2147483647',
            ],
            'archived' => [
                'string',
                'in:true,false,all',
            ],
            // Filter by custom field values (exact match), e.g. custom_fields[debtor_number]=1234
            'custom_fields' => [
                'array',
            ],
            'custom_fields.*' => [
                'string',
                'max:255',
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
                $values = $this->input('custom_fields');
                if (! is_array($values)) {
                    return;
                }
                foreach (array_keys($values) as $key) {
                    if (preg_match(CustomFieldService::KEY_REGEX, (string) $key) !== 1) {
                        $validator->errors()->add('custom_fields.'.$key, __('validation.custom_field_unknown', ['key' => $key]));
                    }
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function getFilterCustomFields(): array
    {
        $values = $this->input('custom_fields');
        if (! is_array($values)) {
            return [];
        }
        $result = [];
        foreach ($values as $key => $value) {
            $result[(string) $key] = (string) $value;
        }

        return $result;
    }

    public function getFilterArchived(): string
    {
        return $this->input('archived', 'false');
    }
}
