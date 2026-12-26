<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('stop_timer')]
#[Description('Stops the running timer of the user, now or at the given end time. A timer needs a project and a description before it can be stopped: pass the missing ones here (ask the user if they are unknown). Breaks do not need them.')]
class StopTimer extends SolidtimeTool
{
    use TimeEntryFields;

    public function handle(Request $request): Response
    {
        $active = $this->api->get('users/me/time-entries/active');
        if ($active->status === 404) {
            return Response::error('No timer is running.');
        }
        if (! $active->successful()) {
            return $this->error($active);
        }
        /** @var array<string, mixed> $timeEntry */
        $timeEntry = $active->json('data');
        $end = $request->get('end');
        $fields = $this->timeEntryFields($request);
        if (isset($fields['project_id']) && ! isset($fields['billable'])) {
            $fields['billable'] = $this->projectIsBillable($timeEntry['organization_id'], $fields['project_id']);
        }
        $response = $this->api->put('organizations/'.$timeEntry['organization_id'].'/time-entries/'.$timeEntry['id'], [
            ...$fields,
            'end' => is_string($end) ? $this->parseDateTime($request, $end) : Carbon::now()->utc()->format('Y-m-d\TH:i:s\Z'),
        ]);
        if (! $response->successful()) {
            return $this->error($response);
        }

        return $this->json([
            'stopped' => true,
            'time_entry' => $this->presentTimeEntries($request, $timeEntry['organization_id'], [$response->json('data')])[0],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'end' => $schema->string()->description('End time (ISO 8601). Defaults to now.'),
            ...$this->timeEntryFieldsSchema($schema),
        ];
    }
}
