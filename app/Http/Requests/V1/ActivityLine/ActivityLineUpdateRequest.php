<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\ActivityLine;

use App\Enums\ActivityEntryMode;
use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use App\Models\TimeEntry;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Korridor\LaravelModelValidationRules\Rules\ExistsEloquent;

/**
 * @property Organization|null $organization Organization from model binding
 */
class ActivityLineUpdateRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|\Illuminate\Contracts\Validation\Rule>>
     */
    public function rules(): array
    {
        return [
            // Description of the work
            'description' => ['nullable', 'string', 'max:5000'],
            // One time entry with the day total or one per block of work; null for the preference of the user
            'entry_mode' => ['nullable', Rule::enum(ActivityEntryMode::class)],
            // Activity in seconds that the time entries stand for; null when there are none
            'logged_seconds' => ['nullable', 'integer', 'min:0', 'max:604800'],
            // IDs of the time entries of the user that were created for this line; replaces the current ones
            'time_entry_ids' => ['array', 'list', 'max:500'],
            'time_entry_ids.*' => [
                'string',
                'distinct',
                ExistsEloquent::make(TimeEntry::class, null, function (Builder $builder): Builder {
                    /** @var Builder<TimeEntry> $builder */
                    return $builder->whereBelongsTo($this->organization, 'organization')->where('user_id', Auth::id());
                })->uuid(),
            ],
        ];
    }
}
