<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('start_timer')]
#[Description('Starts a timer (a running time entry) for the user, now or at the given start. Fails if a timer is already running: stop it first with stop_timer.')]
class StartTimer extends SolidtimeTool
{
    use TimeEntryFields;

    public function handle(Request $request): Response
    {
        $organizationId = $this->organizationId($request);
        $fields = $this->timeEntryFields($request);
        $start = $request->get('start');
        $response = $this->api->post('organizations/'.$organizationId.'/time-entries', [
            ...$fields,
            'member_id' => $this->ownMemberId($organizationId),
            'start' => is_string($start) ? $this->parseDateTime($request, $start) : Carbon::now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'end' => null,
            'billable' => $fields['billable'] ?? $this->projectIsBillable($organizationId, $fields['project_id'] ?? null),
        ]);
        if (! $response->successful()) {
            return $this->error($response);
        }

        return $this->json([
            'started' => true,
            'time_entry' => $this->presentTimeEntries($request, $organizationId, [$response->json('data')])[0],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->organizationSchema($schema),
            ...$this->timeEntryFieldsSchema($schema),
            'start' => $schema->string()->description('Start time (ISO 8601). Defaults to now.'),
        ];
    }
}
