<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_active_timer')]
#[Description('Shows the running timer (time entry without end) of the user, if there is one.')]
#[IsReadOnly]
class GetActiveTimer extends SolidtimeTool
{
    public function handle(Request $request): Response
    {
        $active = $this->api->get('users/me/time-entries/active');
        if ($active->status === 404) {
            return $this->json(['running' => false, 'time_entry' => null]);
        }
        if (! $active->successful()) {
            return $this->error($active);
        }
        /** @var array<string, mixed> $timeEntry */
        $timeEntry = $active->json('data');

        return $this->json([
            'running' => true,
            'time_entry' => $this->presentTimeEntries($request, $timeEntry['organization_id'], [$timeEntry])[0],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
