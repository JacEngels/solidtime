<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('delete_task')]
#[Description('Deletes a task permanently. Only possible if it has no time entries; otherwise mark it as done with update_task.')]
#[IsDestructive]
class DeleteTask extends SolidtimeTool
{
    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'task_id' => ['required', 'string'],
        ]);
        $organizationId = $this->organizationId($request);
        $response = $this->api->delete('organizations/'.$organizationId.'/tasks/'.$validated['task_id']);
        if (! $response->successful()) {
            return $this->error($response);
        }

        return $this->json(['deleted' => true, 'task_id' => $validated['task_id']]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->organizationSchema($schema),
            'task_id' => $schema->string()->required()->description('ID of the task.'),
        ];
    }
}
