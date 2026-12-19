<?php

declare(strict_types=1);

namespace Database\Factories\Activity;

use App\Models\Activity\ActivityRule;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ActivityRule>
 */
class ActivityRuleFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'organization_id' => Organization::factory(),
            'project_id' => null,
            'task_id' => null,
            'description' => null,
            'billable' => null,
            'app_pattern' => $this->faker->randomElement(['Code', 'Slack', 'Figma']),
            'app_match' => 'equals',
            'title_pattern' => null,
            'title_match' => 'contains',
            'url_pattern' => null,
            'url_match' => 'contains',
            'priority' => 0,
            'merge_gap_minutes' => 5,
            'min_duration_minutes' => 5,
        ];
    }

    public function forUser(User $user): self
    {
        return $this->state(fn (array $attributes): array => [
            'user_id' => $user->getKey(),
        ]);
    }

    public function forOrganization(Organization $organization): self
    {
        return $this->state(fn (array $attributes): array => [
            'organization_id' => $organization->getKey(),
        ]);
    }

    public function forProject(Project $project): self
    {
        return $this->state(fn (array $attributes): array => [
            'organization_id' => $project->organization_id,
            'project_id' => $project->getKey(),
        ]);
    }
}
