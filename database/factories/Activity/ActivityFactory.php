<?php

declare(strict_types=1);

namespace Database\Factories\Activity;

use App\Models\Activity\Activity;
use App\Models\Activity\ActivityDevice;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @extends Factory<Activity>
 */
class ActivityFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $start = Carbon::now()->subMinutes($this->faker->numberBetween(10, 600))->startOfSecond();

        return [
            'device_id' => ActivityDevice::factory(),
            'user_id' => fn (array $attributes): string => ActivityDevice::query()->findOrFail($attributes['device_id'])->user_id,
            'external_id' => (string) Str::uuid(),
            'start' => $start,
            'end' => $start->clone()->addMinutes($this->faker->numberBetween(1, 30)),
            'app_name' => $this->faker->randomElement(['Google Chrome', 'Visual Studio Code', 'Slack', 'Microsoft Word']),
            'window_title' => $this->faker->sentence(4),
            'url' => null,
            'domain' => null,
        ];
    }

    public function forDevice(ActivityDevice $device): self
    {
        return $this->state(fn (array $attributes): array => [
            'device_id' => $device->getKey(),
            'user_id' => $device->user_id,
        ]);
    }

    public function between(Carbon $start, Carbon $end): self
    {
        return $this->state(fn (array $attributes): array => [
            'start' => $start,
            'end' => $end,
        ]);
    }
}
