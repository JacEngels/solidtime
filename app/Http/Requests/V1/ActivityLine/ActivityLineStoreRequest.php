<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\ActivityLine;

use App\Enums\ActivityEntryMode;
use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Task;
use App\Service\PermissionStore;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ConditionalRules;
use Illuminate\Validation\Rule;
use Korridor\LaravelModelValidationRules\Rules\ExistsEloquent;

/**
 * @property Organization|null $organization Organization from model binding
 */
class ActivityLineStoreRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|\Illuminate\Contracts\Validation\Rule|ConditionalRules>>
     */
    public function rules(): array
    {
        return [
            // ID of the project (a project the user may book time on)
            'project_id' => [
                'required',
                'string',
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
            // ID of the task of the project
            'task_id' => [
                'nullable',
                'string',
                ExistsEloquent::make(Task::class, null, function (Builder $builder): Builder {
                    /** @var Builder<Task> $builder */
                    return $builder->whereBelongsTo($this->organization, 'organization');
                })->uuid(),
                $this->taskBelongsToProjectRule($this->organization, 'project_id'),
            ],
            // Day in the timezone of the user (Y-m-d)
            'date' => ['required', 'date_format:Y-m-d'],
            // The default line of the project (and task) on this day; an existing one is updated
            'is_default' => ['required', 'boolean'],
            // Description of the work
            'description' => ['nullable', 'string', 'max:5000'],
            // One time entry with the day total or one per block of work; null for the preference of the user
            'entry_mode' => ['nullable', Rule::enum(ActivityEntryMode::class)],
        ];
    }
}
