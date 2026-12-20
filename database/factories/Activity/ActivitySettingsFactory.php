<?php

declare(strict_types=1);

namespace Database\Factories\Activity;

use App\Models\Activity\ActivitySettings;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ActivitySettings>
 */
class ActivitySettingsFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'enabled' => true,
            'retention_days' => ActivitySettings::DEFAULT_RETENTION_DAYS,
            'excluded_apps' => [],
            'excluded_domains' => [],
        ];
    }

    public function forUser(User $user): self
    {
        return $this->state(fn (array $attributes): array => [
            'user_id' => $user->getKey(),
        ]);
    }
}
