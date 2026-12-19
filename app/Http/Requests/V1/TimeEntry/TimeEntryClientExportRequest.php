<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\TimeEntry;

use Closure;
use Illuminate\Contracts\Validation\Rule;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Same filters as the aggregated export, but the format (xlsx) and grouping (client > project > task) are fixed.
 */
class TimeEntryClientExportRequest extends TimeEntryAggregateExportRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|Rule|Closure>>
     */
    public function rules(): array
    {
        $rules = parent::rules();
        unset($rules['format'], $rules['group'], $rules['sub_group'], $rules['history_group'], $rules['fill_gaps_in_time_groups'], $rules['debug']);

        return $rules;
    }
}
