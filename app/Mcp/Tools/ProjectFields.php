<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;

/**
 * Shared input fields of the tools that create or change projects
 */
trait ProjectFields
{
    /**
     * @return array<string, Type>
     */
    protected function projectFieldsSchema(JsonSchema $schema): array
    {
        return [
            'client_id' => $schema->string()->nullable()->description('Client ID (see list_clients).'),
            'is_billable' => $schema->boolean()->description('Whether time on this project is billable by default.'),
            'billable_rate' => $schema->number()->nullable()->description('Hourly rate of the project in the currency of the organization, e.g. 95.50. Null to use the rate of the member or organization.'),
            'estimated_hours' => $schema->number()->nullable()->description('Estimated time in hours.'),
            'is_public' => $schema->boolean()->description('Whether all members can track time on the project (otherwise only project members).'),
            'color' => $schema->string()->description('Color as hex code, e.g. #ef5350. Random if not given on creation.'),
        ];
    }

    /**
     * Fields that are only sent to the API if they were given
     *
     * @return array<string, mixed>
     */
    protected function optionalProjectFields(Request $request): array
    {
        $arguments = $request->all();
        $fields = [];
        if (array_key_exists('billable_rate', $arguments)) {
            $fields['billable_rate'] = $arguments['billable_rate'] !== null ? (int) round(((float) $arguments['billable_rate']) * 100) : null;
        }
        if (array_key_exists('estimated_hours', $arguments)) {
            $fields['estimated_time'] = $arguments['estimated_hours'] !== null ? (int) round(((float) $arguments['estimated_hours']) * 3600) : null;
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $project
     * @return array<string, mixed>
     */
    protected function presentProject(array $project): array
    {
        return [
            'id' => $project['id'],
            'name' => $project['name'],
            'client_id' => $project['client_id'],
            'color' => $project['color'],
            'is_billable' => $project['is_billable'],
            'billable_rate' => isset($project['billable_rate']) ? round($project['billable_rate'] / 100, 2) : null,
            'estimated_time_hours' => $project['estimated_time'] !== null ? round($project['estimated_time'] / 3600, 2) : null,
            'is_archived' => $project['is_archived'],
            'is_public' => $project['is_public'],
        ];
    }
}
