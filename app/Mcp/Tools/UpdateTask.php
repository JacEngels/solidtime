<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Models\Task;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('update_task')]
#[Description('Changes a task: rename it, mark it as done or open again, or change the estimate. Only the given fields are changed.')]
#[IsIdempotent]
class UpdateTask extends SolidtimeTool
{
    use TaskFields;

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'task_id' => ['required', 'string'],
            'name' => ['string'],
            'is_done' => ['boolean'],
        ]);
        $organizationId = $this->organizationId($request);
        $task = Task::query()->where('organization_id', $organizationId)->whereKey($validated['task_id'])->first();
        if ($task === null) {
            return Response::error('Task not found.');
        }
        $body = [
            'name' => $validated['name'] ?? $task->name,
            ...$this->optionalTaskFields($request),
        ];
        if (array_key_exists('is_done', $validated)) {
            $body['is_done'] = $validated['is_done'];
        }
        $response = $this->api->put('organizations/'.$organizationId.'/tasks/'.$task->id, $body);
        if (! $response->successful()) {
            return $this->error($response);
        }

        return $this->json(['updated' => true, 'task' => $this->presentTask($response->json('data'))]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->organizationSchema($schema),
            'task_id' => $schema->string()->required()->description('ID of the task.'),
            'name' => $schema->string()->description('New name.'),
            'is_done' => $schema->boolean()->description('Mark the task as done (true) or open (false).'),
            'estimated_hours' => $schema->number()->nullable()->description('Estimated time in hours.'),
        ];
    }
}
