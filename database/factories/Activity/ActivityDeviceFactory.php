<?php

declare(strict_types=1);

namespace Database\Factories\Activity;

use App\Models\Activity\ActivityDevice;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ActivityDevice>
 */
class ActivityDeviceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'device_key' => (string) Str::uuid(),
            'name' => $this->faker->randomElement(['MacBook Pro', 'iMac Office', 'Windows PC']),
            'platform' => $this->faker->randomElement(['darwin', 'win32', 'linux']),
            'last_seen_at' => null,
        ];
    }

    public function forUser(User $user): self
    {
        return $this->state(fn (array $attributes): array => [
            'user_id' => $user->getKey(),
        ]);
    }
}
