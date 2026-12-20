<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\MaintenanceTimer;

use App\Http\Requests\V1\BaseFormRequest;
use Closure;
use Illuminate\Contracts\Validation\Rule;
use Illuminate\Contracts\Validation\ValidationRule;

class MaintenanceTimerStartRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|Rule|Closure>>
     */
    public function rules(): array
    {
        return [
            // Domain of the website, e.g. "example.com" ("www." is removed)
            'domain' => [
                'required',
                'string',
                'max:200',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || self::normalizeDomain($value) === null) {
                        $fail('The domain must be a domain name like example.com.');
                    }
                },
            ],
            // Stop the running time entry of the user first (otherwise starting fails while a timer is running)
            'stop_running' => [
                'boolean',
            ],
        ];
    }

    /**
     * Lower case domain without "www.", or null if the value is not a domain name
     */
    public static function normalizeDomain(string $value): ?string
    {
        $domain = mb_strtolower(trim($value));
        if (str_starts_with($domain, 'www.')) {
            $domain = substr($domain, 4);
        }
        if (preg_match('/^(?=.{1,200}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/', $domain) !== 1) {
            return null;
        }

        return $domain;
    }

    public function getDomain(): string
    {
        return (string) self::normalizeDomain((string) $this->validated('domain'));
    }

    public function getStopRunning(): bool
    {
        return $this->boolean('stop_running');
    }
}
