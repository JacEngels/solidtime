<?php

declare(strict_types=1);

namespace App\Service;

use App\Enums\CustomFieldEntityType;
use App\Models\Client;
use App\Models\CustomField;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Validator;

class CustomFieldService
{
    public const int MAX_VALUE_LENGTH = 255;

    public const string KEY_REGEX = '/^[a-z][a-z0-9_]{0,63}$/';

    /**
     * @return Collection<string, CustomField> Custom field definitions keyed by key
     */
    public function definitions(Organization $organization, CustomFieldEntityType $entityType): Collection
    {
        return CustomField::query()
            ->whereBelongsTo($organization, 'organization')
            ->where('entity_type', $entityType->value)
            ->get()
            ->keyBy('key');
    }

    /**
     * Validation rules for the custom field values of an entity (keys are checked in validateClientValues)
     *
     * @return array<string, array<string>>
     */
    public function valueRules(string $attribute = 'custom_fields'): array
    {
        return [
            $attribute => [
                'nullable',
                'array',
            ],
            $attribute.'.*' => [
                'nullable',
                'string',
                'max:'.self::MAX_VALUE_LENGTH,
            ],
        ];
    }

    /**
     * Checks that all keys are defined custom fields of the organization and that unique fields are not used by other clients.
     *
     * @param  array<array-key, mixed>  $values
     */
    public function validateClientValues(Validator $validator, Organization $organization, array $values, ?string $ignoreClientId, string $attribute = 'custom_fields'): void
    {
        $definitions = $this->definitions($organization, CustomFieldEntityType::Client);
        foreach ($values as $key => $value) {
            $key = (string) $key;
            /** @var CustomField|null $definition */
            $definition = $definitions->get($key);
            if ($definition === null) {
                $validator->errors()->add($attribute.'.'.$key, __('validation.custom_field_unknown', ['key' => $key]));

                continue;
            }
            $value = $this->normalizeValue($value);
            if ($definition->is_unique && $value !== null && $this->clientValueExists($organization, $key, $value, $ignoreClientId)) {
                $validator->errors()->add($attribute.'.'.$key, __('validation.custom_field_value_already_exists', ['name' => $definition->name]));
            }
        }
    }

    public function clientValueExists(Organization $organization, string $key, string $value, ?string $ignoreClientId = null): bool
    {
        $query = Client::query()
            ->whereBelongsTo($organization, 'organization')
            ->when($ignoreClientId !== null, fn (Builder $builder) => $builder->whereKeyNot($ignoreClientId));
        $query->getQuery()->where('custom_fields->'.$key, $value);

        return $query->exists();
    }

    /**
     * Checks whether a custom field currently has values that are used by more than one client
     */
    public function clientValuesHaveDuplicates(Organization $organization, string $key): bool
    {
        return Client::query()
            ->whereBelongsTo($organization, 'organization')
            ->whereNotNull('custom_fields->'.$key)
            ->groupBy('custom_fields->'.$key)
            ->havingRaw('count(*) > 1')
            ->select('custom_fields->'.$key)
            ->exists();
    }

    /**
     * Applies the given values to the existing values. Keys that are not given are kept, null or empty values remove the key.
     *
     * @param  array<string, string>|null  $existing
     * @param  array<array-key, mixed>  $values
     * @return array<string, string>|null
     */
    public function mergeValues(?array $existing, array $values): ?array
    {
        $result = $existing ?? [];
        foreach ($values as $key => $value) {
            $value = $this->normalizeValue($value);
            if ($value === null) {
                unset($result[(string) $key]);
            } else {
                $result[(string) $key] = $value;
            }
        }

        return count($result) > 0 ? $result : null;
    }

    /**
     * Removes a custom field value from all entities of the organization
     */
    public function removeValues(CustomField $customField): void
    {
        match ($customField->entity_type) {
            CustomFieldEntityType::Client => $this->removeClientValues($customField),
        };
    }

    private function removeClientValues(CustomField $customField): void
    {
        Client::query()
            ->where('organization_id', $customField->organization_id)
            ->whereNotNull('custom_fields->'.$customField->key)
            ->get()
            ->each(function (Client $client) use ($customField): void {
                $client->custom_fields = $this->mergeValues($client->custom_fields, [$customField->key => null]);
                $client->save();
            });
    }

    private function normalizeValue(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
