<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Activity;

use App\Http\Requests\V1\BaseFormRequest;
use Closure;
use Illuminate\Contracts\Validation\Rule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Carbon;

class ActivityDestroyRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|Rule|Closure>>
     */
    public function rules(): array
    {
        return [
            // Delete only activity that starts at or after this time (ISO 8601 in UTC). Without start and end, all activity of the user is deleted.
            'start' => ['required_with:end', 'date'],
            // Delete only activity that starts before this time (ISO 8601 in UTC)
            'end' => ['required_with:start', 'date', 'after:start'],
        ];
    }

    public function getStart(): ?Carbon
    {
        $start = $this->validated('start');

        return is_string($start) ? Carbon::parse($start)->utc() : null;
    }

    public function getEnd(): ?Carbon
    {
        $end = $this->validated('end');

        return is_string($end) ? Carbon::parse($end)->utc() : null;
    }
}
