<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Laravel\Mcp\Request;

/**
 * Shared fields of the tools that create or change tasks
 */
trait TaskFields
{
    /**
     * @return array<string, mixed>
     */
    protected function optionalTaskFields(Request $request): array
    {
        $arguments = $request->all();
        if (! array_key_exists('estimated_hours', $arguments)) {
            return [];
        }

        return ['estimated_time' => $arguments['estimated_hours'] !== null ? (int) round(((float) $arguments['estimated_hours']) * 3600) : null];
    }

    /**
     * @param  array<string, mixed>  $task
     * @return array<string, mixed>
     */
    protected function presentTask(array $task): array
    {
        return [
            'id' => $task['id'],
            'name' => $task['name'],
            'project_id' => $task['project_id'],
            'is_done' => $task['is_done'],
            'estimated_time_hours' => $task['estimated_time'] !== null ? round($task['estimated_time'] / 3600, 2) : null,
        ];
    }
}
