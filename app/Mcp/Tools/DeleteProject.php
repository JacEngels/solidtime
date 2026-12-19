<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('delete_project')]
#[Description('Deletes a project permanently. Only possible if it has no tasks and no time entries; otherwise archive it with update_project.')]
#[IsDestructive]
class DeleteProject extends SolidtimeTool
{
    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'project_id' => ['required', 'string'],
        ]);
        $organizationId = $this->organizationId($request);
        $response = $this->api->delete('organizations/'.$organizationId.'/projects/'.$validated['project_id']);
        if (! $response->successful()) {
            return $this->error($response);
        }

        return $this->json(['deleted' => true, 'project_id' => $validated['project_id']]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->organizationSchema($schema),
            'project_id' => $schema->string()->required()->description('ID of the project.'),
        ];
    }
}
