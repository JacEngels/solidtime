<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_projects')]
#[Description('Lists the projects of the organization that the user can see, with their client. Use the IDs to filter or create time entries.')]
#[IsReadOnly]
class ListProjects extends SolidtimeTool
{
    public function handle(Request $request): Response
    {
        $organizationId = $this->organizationId($request);
        $archived = $request->get('archived', 'false');
        $projects = $this->api->getAllPages('organizations/'.$organizationId.'/projects', ['archived' => $archived]);
        if (! $projects->successful()) {
            return $this->error($projects);
        }
        $clients = $this->api->getAllPages('organizations/'.$organizationId.'/clients', ['archived' => 'all']);
        $clientNames = $clients->successful() ? array_column($clients->json('data', []), 'name', 'id') : [];
        $search = mb_strtolower((string) $request->get('search', ''));

        $result = [];
        foreach ($projects->json('data', []) as $project) {
            $clientName = $project['client_id'] !== null ? ($clientNames[$project['client_id']] ?? null) : null;
            if ($search !== '' && ! str_contains(mb_strtolower($project['name'].' '.$clientName), $search)) {
                continue;
            }
            $result[] = [
                'id' => $project['id'],
                'name' => $project['name'],
                'client' => $project['client_id'] !== null ? ['id' => $project['client_id'], 'name' => $clientName] : null,
                'is_billable' => $project['is_billable'],
                'is_archived' => $project['is_archived'],
                'billable_rate' => $project['billable_rate'] ?? null,
                'estimated_time_hours' => $project['estimated_time'] !== null ? round($project['estimated_time'] / 3600, 2) : null,
                'spent_time_hours' => round(((int) $project['spent_time']) / 3600, 2),
            ];
        }

        return $this->json(['projects' => $result]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->organizationSchema($schema),
            'search' => $schema->string()->description('Only projects whose name or client name contains this text (case insensitive).'),
            'archived' => $schema->string()->enum(['false', 'true', 'all'])->description('Archived projects: false (default, only active), true (only archived) or all.'),
        ];
    }
}
