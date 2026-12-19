<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Report;

use App\Enums\ReportVisibility;
use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use App\Models\Report;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Validator;

/**
 * @property Organization $organization Organization from model binding
 * @property Report|null $report Report from model binding
 */
class ReportUpdateRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|Enum>>
     */
    public function rules(): array
    {
        return [
            'name' => [
                'string',
                'max:255',
            ],
            'description' => [
                'nullable',
                'string',
            ],
            'is_public' => [
                'boolean',
            ],
            // Who can see the report inside the app: "private" (only the creator) or "organization" (default). A private report can not be public (is_public).
            'visibility' => [
                'string',
                Rule::enum(ReportVisibility::class),
            ],
            'public_until' => [
                'nullable',
                'date_format:Y-m-d\TH:i:s\Z',
                'after:now',
            ],
        ];
    }

    public function getName(): string
    {
        return (string) $this->input('name');
    }

    public function getDescription(): ?string
    {
        return $this->input('description');
    }

    public function getVisibility(): ?ReportVisibility
    {
        return $this->has('visibility') ? ReportVisibility::from((string) $this->input('visibility')) : null;
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $report = $this->report;
                if ($report === null) {
                    return;
                }
                $visibility = $this->getVisibility() ?? $report->visibility;
                $isPublic = $this->has('is_public') ? $this->boolean('is_public') : $report->is_public;
                if ($visibility === ReportVisibility::Private && $isPublic) {
                    $validator->errors()->add('is_public', __('validation.report_private_can_not_be_public'));
                }
            },
        ];
    }

    public function getIsPublic(): bool
    {
        return (bool) $this->input('is_public');
    }

    public function getPublicUntil(): ?Carbon
    {
        $publicUntil = $this->input('public_until');

        return $publicUntil === null ? null : Carbon::createFromFormat('Y-m-d\TH:i:s\Z', $publicUntil);
    }
}
