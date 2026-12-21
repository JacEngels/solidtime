<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Dashboard;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Client;
use App\Models\Organization;
use App\Models\Project;
use Closure;
use Illuminate\Contracts\Validation\Rule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Korridor\LaravelModelValidationRules\Rules\ExistsEloquent;

/**
 * @property Organization $organization Organization from model binding
 */
class DashboardEntriesRequest extends BaseFormRequest
{
    /** Without a project, the period may be at most this long */
    public const int MAX_DAYS_WITHOUT_PROJECT = 400;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|Rule|Closure>>
     */
    public function rules(): array
    {
        return [
            // Time entries that start at or after this moment (required without project_id)
            'start' => [
                'required_without:project_id',
                'date_format:Y-m-d\TH:i:s\Z',
            ],
            // Time entries that start before this moment (required without project_id)
            'end' => [
                'required_without:project_id',
                'date_format:Y-m-d\TH:i:s\Z',
                'after:start',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if ($this->input('project_id') !== null || ! is_string($this->input('start')) || ! is_string($value)) {
                        return;
                    }
                    $days = Carbon::parse($this->input('start'))->diffInDays(Carbon::parse($value));
                    if ($days > self::MAX_DAYS_WITHOUT_PROJECT) {
                        $fail('The period can be at most '.self::MAX_DAYS_WITHOUT_PROJECT.' days without a project.');
                    }
                },
            ],
            // Only time entries of this project
            'project_id' => [
                'nullable',
                'string',
                ExistsEloquent::make(Project::class, null, function (Builder $builder): Builder {
                    /** @var Builder<Project> $builder */
                    return $builder->whereBelongsTo($this->organization, 'organization');
                })->uuid(),
            ],
            // Only time entries of this client
            'client_id' => [
                'nullable',
                'string',
                ExistsEloquent::make(Client::class, null, function (Builder $builder): Builder {
                    /** @var Builder<Client> $builder */
                    return $builder->whereBelongsTo($this->organization, 'organization');
                })->uuid(),
            ],
        ];
    }

    public function getStart(): ?Carbon
    {
        $start = $this->input('start');

        return is_string($start) ? Carbon::createFromFormat('Y-m-d\TH:i:s\Z', $start, 'UTC') : null;
    }

    public function getEnd(): ?Carbon
    {
        $end = $this->input('end');

        return is_string($end) ? Carbon::createFromFormat('Y-m-d\TH:i:s\Z', $end, 'UTC') : null;
    }
}
