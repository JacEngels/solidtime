<?php

declare(strict_types=1);

namespace Database\Factories\Activity;

use App\Models\Activity\ActivityLine;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ActivityLine>
 */
class ActivityLineFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'project_id' => Project::factory(),
            'organization_id' => fn (array $attributes): string => Project::query()->findOrFail($attributes['project_id'])->organization_id,
            'task_id' => null,
            'date' => '2026-01-05',
            'is_default' => false,
            'description' => $this->faker->sentence(4),
            'entry_mode' => null,
            'logged_seconds' => null,
        ];
    }

    public function forUser(User $user): self
    {
        return $this->state(fn (array $attributes): array => [
            'user_id' => $user->getKey(),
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
