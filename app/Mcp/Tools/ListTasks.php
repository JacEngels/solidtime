<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_tasks')]
#[Description('Lists the tasks of the organization, optionally of one project.')]
#[IsReadOnly]
class ListTasks extends SolidtimeTool
{
    public function handle(Request $request): Response
    {
        $organizationId = $this->organizationId($request);
        $tasks = $this->api->getAllPages('organizations/'.$organizationId.'/tasks', [
            'project_id' => $request->get('project_id'),
            'done' => $request->get('done', 'false'),
        ]);
        if (! $tasks->successful()) {
            return $this->error($tasks);
        }

        return $this->json(['tasks' => array_map(fn (array $task): array => [
            'id' => $task['id'],
            'name' => $task['name'],
            'project_id' => $task['project_id'],
            'is_done' => $task['is_done'],
            'estimated_time_hours' => $task['estimated_time'] !== null ? round($task['estimated_time'] / 3600, 2) : null,
            'spent_time_hours' => round(((int) $task['spent_time']) / 3600, 2),
        ], $tasks->json('data', []))]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->organizationSchema($schema),
            'project_id' => $schema->string()->description('Only tasks of this project.'),
            'done' => $schema->string()->enum(['false', 'true', 'all'])->description('Done tasks: false (default, only open), true or all.'),
        ];
    }
}
