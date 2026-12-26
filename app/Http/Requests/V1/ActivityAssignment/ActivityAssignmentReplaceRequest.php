<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\ActivityAssignment;

use App\Enums\ActivityAssignmentType;
use App\Http\Requests\V1\BaseFormRequest;
use Closure;
use Illuminate\Contracts\Validation\Rule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class ActivityAssignmentReplaceRequest extends BaseFormRequest
{
    public const int MAX_ITEMS = 10000;

    /**
     * Get the validation rules that apply to the request.
     *
     * The lists can have thousands of items, for which wildcard rules are too slow, so they are checked at once.
     *
     * @return array<string, array<string|ValidationRule|Rule|Closure>>
     */
    public function rules(): array
    {
        return [
            // Activities whose assignments are replaced
            'activity_ids' => ['required', 'array', 'list', 'max:'.self::MAX_ITEMS, function (string $attribute, mixed $value, Closure $fail): void {
                foreach (is_array($value) ? $value : [] as $id) {
                    if (! Str::isUuid($id)) {
                        $fail('The activity IDs must be valid UUIDs.');

                        return;
                    }
                }
            }],
            // New assignments of these activities, each with activity_id, start, end (null: start or end of the activity), type, project_id and activity_line_id
            'assignments' => ['present', 'array', 'list', 'max:'.self::MAX_ITEMS, function (string $attribute, mixed $value, Closure $fail): void {
                $activityIds = $this->input('activity_ids');
                $activityIds = is_array($activityIds) ? array_flip(array_filter($activityIds, is_string(...))) : [];
                foreach (is_array($value) ? $value : [] as $index => $item) {
                    $error = $this->assignmentError($item, $activityIds);
                    if ($error !== null) {
                        $fail('Assignment '.$index.': '.$error);

                        return;
                    }
                }
            }],
        ];
    }

    /**
     * @param  array<string, int>  $activityIds
     */
    private function assignmentError(mixed $item, array $activityIds): ?string
    {
        if (! is_array($item)) {
            return 'must be an object.';
        }
        $activityId = $item['activity_id'] ?? null;
        if (! is_string($activityId) || ! isset($activityIds[$activityId])) {
            return 'activity_id must be one of activity_ids.';
        }
        $type = is_string($item['type'] ?? null) ? ActivityAssignmentType::tryFrom($item['type']) : null;
        if ($type === null) {
            return 'type is invalid.';
        }
        foreach (['start', 'end'] as $field) {
            $time = $item[$field] ?? null;
            if ($time !== null && (! is_string($time) || ! Carbon::hasFormat($time, 'Y-m-d\TH:i:s\Z'))) {
                return $field.' must have the format Y-m-d\TH:i:s\Z.';
            }
        }
        if (isset($item['start'], $item['end']) && $item['end'] <= $item['start']) {
            return 'end must be after start.';
        }
        if ($type === ActivityAssignmentType::Project) {
            if (! Str::isUuid($item['project_id'] ?? null)) {
                return 'project_id is required.';
            }
            if (isset($item['activity_line_id']) && ! Str::isUuid($item['activity_line_id'])) {
                return 'activity_line_id is invalid.';
            }
        } elseif (isset($item['project_id']) || isset($item['activity_line_id'])) {
            return 'project_id and activity_line_id are only allowed for the type project.';
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    public function getActivityIds(): array
    {
        /** @var array<int, string> $ids */
        $ids = $this->validated('activity_ids');

        return array_values(array_unique($ids));
    }

    /**
     * @return array<int, array{activity_id: string, start?: string|null, end?: string|null, type: string, project_id?: string|null, activity_line_id?: string|null}>
     */
    public function getAssignments(): array
    {
        /** @var array<int, array{activity_id: string, start?: string|null, end?: string|null, type: string, project_id?: string|null, activity_line_id?: string|null}> $assignments */
        $assignments = $this->validated('assignments');

        return $assignments;
    }
}
