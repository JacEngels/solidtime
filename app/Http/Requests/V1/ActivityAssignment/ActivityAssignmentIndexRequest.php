<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\ActivityAssignment;

use App\Http\Requests\V1\Activity\ActivityIndexRequest;
use Closure;
use Illuminate\Contracts\Validation\Rule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Arr;

class ActivityAssignmentIndexRequest extends ActivityIndexRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|Rule|Closure>>
     */
    public function rules(): array
    {
        return Arr::only(parent::rules(), ['start', 'end']);
    }
}
