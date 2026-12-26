<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\ActivityLine;

use App\Http\Requests\V1\BaseFormRequest;
use Illuminate\Contracts\Validation\Rule;
use Illuminate\Contracts\Validation\ValidationRule;

class ActivityLineIndexRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|Rule>>
     */
    public function rules(): array
    {
        return [
            // Day in the timezone of the user (Y-m-d)
            'date' => ['required', 'date_format:Y-m-d'],
        ];
    }

    public function getDate(): string
    {
        return (string) $this->validated('date');
    }
}
