<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Models\Project;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;

/**
 * Shared input fields of the tools that create or change time entries
 */
trait TimeEntryFields
{
    /**
     * @return array<string, Type>
     */
    protected function timeEntryFieldsSchema(JsonSchema $schema): array
    {
        return [
            'description' => $schema->string()->description('What was done.'),
            'project_id' => $schema->string()->description('Project ID (see list_projects).'),
            'task_id' => $schema->string()->description('Task ID (see list_tasks). The task must belong to the project.'),
            'tag_ids' => $schema->array()->items($schema->string())->description('Tag IDs (see list_tags).'),
            'billable' => $schema->boolean()->description('Billable or not. Defaults to the billable setting of the project.'),
        ];
    }

    /**
     * Body fields for the time entry API from the tool arguments that were given
     *
     * @return array<string, mixed>
     */
    protected function timeEntryFields(Request $request): array
    {
        $fields = [];
        foreach (['description', 'project_id', 'task_id', 'billable'] as $field) {
            if (array_key_exists($field, $request->all())) {
                $fields[$field] = $request->get($field);
            }
        }
        if (array_key_exists('tag_ids', $request->all())) {
            $fields['tags'] = $request->get('tag_ids') ?? [];
        }

        return $fields;
    }

    /**
     * Billable setting of the project, used if no billable value is given (the API requires it on creation)
     */
    protected function projectIsBillable(string $organizationId, ?string $projectId): bool
    {
        if ($projectId === null) {
            return false;
        }

        // Read directly, because employees can not use the project detail endpoint. Access to the project is
        // checked by the time entry endpoint.
        return (bool) Project::query()->where('organization_id', $organizationId)->whereKey($projectId)->value('is_billable');
    }
}
