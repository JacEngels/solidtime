<?php

declare(strict_types=1);

namespace Database\Factories\Activity;

use App\Enums\ActivityAssignmentType;
use App\Models\Activity\Activity;
use App\Models\Activity\ActivityAssignment;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ActivityAssignment>
 */
class ActivityAssignmentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'activity_id' => Activity::factory(),
            'user_id' => fn (array $attributes): string => Activity::query()->findOrFail($attributes['activity_id'])->user_id,
            'organization_id' => Organization::factory(),
            'start' => null,
            'end' => null,
            'type' => ActivityAssignmentType::NotWork,
            'project_id' => null,
            'activity_line_id' => null,
        ];
    }

    public function forActivity(Activity $activity): self
    {
        return $this->state(fn (array $attributes): array => [
            'activity_id' => $activity->getKey(),
            'user_id' => $activity->user_id,
        ]);
    }

    public function forOrganization(Organization $organization): self
    {
        return $this->state(fn (array $attributes): array => [
            'organization_id' => $organization->getKey(),
        ]);
    }
}
