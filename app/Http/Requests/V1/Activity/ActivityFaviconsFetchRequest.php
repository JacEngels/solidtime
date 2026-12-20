<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Activity;

use App\Http\Requests\V1\BaseFormRequest;
use Closure;
use Illuminate\Contracts\Validation\Rule;
use Illuminate\Contracts\Validation\ValidationRule;

class ActivityFaviconsFetchRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|Rule|Closure>>
     */
    public function rules(): array
    {
        return [
            // Domains of websites in the activity of the user
            'domains' => ['required', 'array', 'min:1', 'max:20'],
            'domains.*' => ['required', 'string', 'max:253'],
        ];
    }

    /**
     * @return array<int, string>
     */
    public function getDomains(): array
    {
        /** @var array<int, string> $domains */
        $domains = $this->validated('domains');

        return array_values(array_unique(array_map(fn (string $domain): string => mb_strtolower(trim($domain)), $domains)));
    }
}
