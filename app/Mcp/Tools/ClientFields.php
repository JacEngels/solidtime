<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use stdClass;

/**
 * Shared fields of the tools that create or change clients
 */
trait ClientFields
{
    /**
     * @return array<string, Type>
     */
    protected function clientFieldsSchema(JsonSchema $schema): array
    {
        return [
            'custom_fields' => $schema->object()->description('Custom field values by field name or key, e.g. {"Debtor number": "00123"}. Use null to clear a value. See list_clients for the existing fields.'),
        ];
    }

    /**
     * Custom field values of the arguments, keyed by the key of the field (the API format)
     *
     * @return array<string, mixed>|null Null if no custom fields were given
     */
    protected function customFieldValues(Request $request, string $organizationId): ?array
    {
        $values = $request->get('custom_fields');
        if ($values === null) {
            return null;
        }
        if (! is_array($values)) {
            throw ValidationException::withMessages(['custom_fields' => 'custom_fields must be an object.']);
        }
        $definitions = $this->api->get('organizations/'.$organizationId.'/custom-fields')->json('data', []);
        $keys = [];
        foreach ($definitions as $definition) {
            $keys[mb_strtolower($definition['key'])] = $definition['key'];
            $keys[mb_strtolower($definition['name'])] = $definition['key'];
        }
        $result = [];
        foreach ($values as $field => $value) {
            $key = $keys[mb_strtolower((string) $field)] ?? null;
            if ($key === null) {
                $available = implode(', ', array_map(fn (array $definition): string => $definition['name'], $definitions));
                throw ValidationException::withMessages(['custom_fields' => 'Unknown custom field "'.$field.'". Available fields: '.($available !== '' ? $available : 'none').'.']);
            }
            $result[$key] = $value === null ? null : (string) $value;
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $client
     * @return array<string, mixed>
     */
    protected function presentClient(array $client): array
    {
        return [
            'id' => $client['id'],
            'name' => $client['name'],
            'is_archived' => $client['is_archived'],
            'custom_fields' => ($client['custom_fields'] ?? []) === [] ? new stdClass : $client['custom_fields'],
        ];
    }
}
