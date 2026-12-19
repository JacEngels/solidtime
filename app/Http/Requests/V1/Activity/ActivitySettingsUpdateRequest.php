<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Activity;

use App\Http\Requests\V1\BaseFormRequest;
use Closure;
use Illuminate\Contracts\Validation\Rule;
use Illuminate\Contracts\Validation\ValidationRule;

class ActivitySettingsUpdateRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|Rule|Closure>>
     */
    public function rules(): array
    {
        return [
            // Whether activity may be uploaded and is shown in the timeline
            'enabled' => ['sometimes', 'boolean'],
            // Number of days after which activity is deleted automatically (1-365)
            'retention_days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            // Applications of which no activity is stored, e.g. "1Password"
            'excluded_apps' => ['sometimes', 'array', 'max:200'],
            'excluded_apps.*' => ['nullable', 'string', 'max:255'],
            // Domains (including subdomains) of which no activity is stored, e.g. "bank.com"
            'excluded_domains' => ['sometimes', 'array', 'max:200'],
            'excluded_domains.*' => ['nullable', 'string', 'max:255'],
        ];
    }
}
