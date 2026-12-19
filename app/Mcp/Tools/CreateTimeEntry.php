<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('create_time_entry')]
#[Description('Creates a finished time entry for the user. Give start and either end or duration_minutes.')]
class CreateTimeEntry extends SolidtimeTool
{
    use TimeEntryFields;

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'start' => ['required', 'string'],
            'end' => ['required_without:duration_minutes', 'string'],
            'duration_minutes' => ['required_without:end', 'integer', 'min:1'],
        ]);
        $organizationId = $this->organizationId($request);
        $start = $this->parseDateTime($request, $validated['start']);
        $end = isset($validated['end'])
            ? $this->parseDateTime($request, $validated['end'])
            : Carbon::parse($start)->addMinutes((int) $validated['duration_minutes'])->utc()->format('Y-m-d\TH:i:s\Z');
        $fields = $this->timeEntryFields($request);
        $response = $this->api->post('organizations/'.$organizationId.'/time-entries', [
            ...$fields,
            'member_id' => $this->ownMemberId($organizationId),
            'start' => $start,
            'end' => $end,
            'billable' => $fields['billable'] ?? $this->projectIsBillable($organizationId, $fields['project_id'] ?? null),
        ]);
        if (! $response->successful()) {
            return $this->error($response);
        }

        return $this->json([
            'created' => true,
            'time_entry' => $this->presentTimeEntries($request, $organizationId, [$response->json('data')])[0],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->organizationSchema($schema),
            'start' => $schema->string()->required()->description('Start (ISO 8601 date time, in the timezone of the user if no offset is given), e.g. 2026-01-31T09:00.'),
            'end' => $schema->string()->description('End (ISO 8601 date time).'),
            'duration_minutes' => $schema->integer()->description('Duration in minutes, instead of end.'),
            ...$this->timeEntryFieldsSchema($schema),
        ];
    }
}
