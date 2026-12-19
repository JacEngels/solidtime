<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('create_task')]
#[Description('Creates a task in a project.')]
class CreateTask extends SolidtimeTool
{
    use TaskFields;

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'name' => ['required', 'string'],
            'project_id' => ['required', 'string'],
        ]);
        $organizationId = $this->organizationId($request);
        $response = $this->api->post('organizations/'.$organizationId.'/tasks', [
            'name' => $validated['name'],
            'project_id' => $validated['project_id'],
            ...$this->optionalTaskFields($request),
        ]);
        if (! $response->successful()) {
            return $this->error($response);
        }

        return $this->json(['created' => true, 'task' => $this->presentTask($response->json('data'))]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->organizationSchema($schema),
            'name' => $schema->string()->required()->description('Name of the task.'),
            'project_id' => $schema->string()->required()->description('Project ID (see list_projects).'),
            'estimated_hours' => $schema->number()->nullable()->description('Estimated time in hours.'),
        ];
    }
}
