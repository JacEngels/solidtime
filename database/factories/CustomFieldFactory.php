<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\CustomFieldEntityType;
use App\Models\CustomField;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomField>
 */
class CustomFieldFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'entity_type' => CustomFieldEntityType::Client,
            'key' => $this->faker->unique()->regexify('[a-z]{6}_[a-z]{4}'),
            'name' => $this->faker->words(2, true),
            'is_unique' => false,
            'show_in_table' => false,
            'organization_id' => Organization::factory(),
        ];
    }

    public function forOrganization(Organization $organization): self
    {
        return $this->state(fn (array $attributes) => [
            'organization_id' => $organization->getKey(),
        ]);
    }

    public function withKey(string $key): self
    {
        return $this->state(fn (array $attributes) => [
            'key' => $key,
        ]);
    }

    public function unique(): self
    {
        return $this->state(fn (array $attributes) => [
            'is_unique' => true,
        ]);
    }
}
