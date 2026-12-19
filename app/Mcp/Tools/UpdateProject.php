<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Models\Project;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('update_project')]
#[Description('Changes a project (name, client, billable, rate, archived, ...). Only the given fields are changed; pass null for client_id to remove the client.')]
#[IsIdempotent]
class UpdateProject extends SolidtimeTool
{
    use ProjectFields;

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'project_id' => ['required', 'string'],
        ]);
        $organizationId = $this->organizationId($request);
        $project = Project::query()->where('organization_id', $organizationId)->whereKey($validated['project_id'])->first();
        if ($project === null) {
            return Response::error('Project not found.');
        }
        $arguments = $request->all();
        // The API replaces these fields, so the current values are sent if they are not changed
        $body = [
            'name' => $arguments['name'] ?? $project->name,
            'color' => $arguments['color'] ?? $project->color,
            'is_billable' => $arguments['is_billable'] ?? $project->is_billable,
            'client_id' => array_key_exists('client_id', $arguments) ? $arguments['client_id'] : $project->client_id,
            ...$this->optionalProjectFields($request),
        ];
        foreach (['is_archived', 'is_public'] as $field) {
            if (array_key_exists($field, $arguments)) {
                $body[$field] = (bool) $arguments[$field];
            }
        }
        $response = $this->api->put('organizations/'.$organizationId.'/projects/'.$project->id, $body);
        if (! $response->successful()) {
            return $this->error($response);
        }

        return $this->json(['updated' => true, 'project' => $this->presentProject($response->json('data'))]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->organizationSchema($schema),
            'project_id' => $schema->string()->required()->description('ID of the project.'),
            'name' => $schema->string()->description('New name.'),
            ...$this->projectFieldsSchema($schema),
            'is_archived' => $schema->boolean()->description('Archive (true) or restore (false) the project.'),
        ];
    }
}
