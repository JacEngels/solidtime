<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Activity;

use App\Http\Requests\V1\BaseFormRequest;
use Closure;
use Illuminate\Contracts\Validation\Rule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Carbon;

class ActivityIndexRequest extends BaseFormRequest
{
    public const int MAX_DAYS = 31;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|Rule|Closure>>
     */
    public function rules(): array
    {
        return [
            // Start of the period (ISO 8601 in UTC, e.g. 2026-01-31T00:00:00Z)
            'start' => ['required', 'date'],
            // End of the period (ISO 8601 in UTC), at most 31 days after the start
            'end' => ['required', 'date', 'after:start', function (string $attribute, mixed $value, Closure $fail): void {
                $start = $this->input('start');
                if (is_string($start) && is_string($value) && strtotime($start) !== false && strtotime($value) !== false
                    && Carbon::parse($start)->addDays(self::MAX_DAYS)->lt(Carbon::parse($value))) {
                    $fail('The period can be at most '.self::MAX_DAYS.' days.');
                }
            }],
            // Only activity of these devices
            'device_ids' => ['array'],
            'device_ids.*' => ['string', 'uuid'],
        ];
    }

    public function getStart(): Carbon
    {
        return Carbon::parse($this->validated('start'))->utc();
    }

    public function getEnd(): Carbon
    {
        return Carbon::parse($this->validated('end'))->utc();
    }

    /**
     * @return array<int, string>|null
     */
    public function getDeviceIds(): ?array
    {
        /** @var array<int, string>|null $deviceIds */
        $deviceIds = $this->validated('device_ids');

        return $deviceIds;
    }
}
