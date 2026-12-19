<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\ActivityRule;

use App\Enums\ActivityRuleMatch;
use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Task;
use App\Service\PermissionStore;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ConditionalRules;
use Illuminate\Validation\Rule;
use Korridor\LaravelModelValidationRules\Rules\ExistsEloquent;

/**
 * @property Organization|null $organization Organization from model binding
 */
class ActivityRuleStoreRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|Closure|ValidationRule|\Illuminate\Contracts\Validation\Rule|ConditionalRules>>
     */
    public function rules(): array
    {
        return [
            // ID of the project that suggested time entries get (a project the user may book time on)
            'project_id' => [
                'nullable',
                'string',
                'required_with:task_id',
                ExistsEloquent::make(Project::class, null, function (Builder $builder): Builder {
                    /** @var Builder<Project> $builder */
                    $builder = $builder->whereBelongsTo($this->organization, 'organization');
                    $permissionStore = app(PermissionStore::class);
                    if ($this->organization !== null
                        && ! $permissionStore->has($this->organization, 'time-entries:create:all')
                        && ! $permissionStore->has($this->organization, 'projects:view:all')) {
                        $builder = $builder->visibleByEmployee(Auth::user());
                    }

                    return $builder;
                })->uuid(),
            ],
            // ID of the task of the project that suggested time entries get
            'task_id' => [
                'nullable',
                'string',
                ExistsEloquent::make(Task::class, null, function (Builder $builder): Builder {
                    /** @var Builder<Task> $builder */
                    return $builder->whereBelongsTo($this->organization, 'organization');
                })->uuid(),
                $this->taskBelongsToProjectRule($this->organization, 'project_id'),
            ],
            // Description of suggested time entries
            'description' => ['nullable', 'string', 'max:500'],
            // Whether suggested time entries are billable; null uses the default of the project
            'billable' => ['nullable', 'boolean'],
            // Application name to match. At least one of app_pattern, title_pattern and url_pattern is required.
            'app_pattern' => ['nullable', 'string', 'max:255', 'required_without_all:title_pattern,url_pattern'],
            'app_match' => ['nullable', Rule::enum(ActivityRuleMatch::class)],
            // Text to match in the window title
            'title_pattern' => ['nullable', 'string', 'max:500'],
            'title_match' => ['nullable', Rule::enum(ActivityRuleMatch::class)],
            // Text to match in the URL (browsers only)
            'url_pattern' => ['nullable', 'string', 'max:500'],
            'url_match' => ['nullable', Rule::enum(ActivityRuleMatch::class)],
            // When several rules match the same activity, the rule with the highest priority wins
            'priority' => ['nullable', 'integer', 'min:-1000', 'max:1000'],
            // Matching activity with gaps up to this many minutes becomes one suggested time entry
            'merge_gap_minutes' => ['nullable', 'integer', 'min:0', 'max:120'],
            // Suggested time entries shorter than this many minutes are left out
            'min_duration_minutes' => ['nullable', 'integer', 'min:0', 'max:480'],
        ];
    }
}
