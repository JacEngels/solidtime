<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('update_time_entry')]
#[Description('Changes a time entry. Only the given fields are changed; pass null for project_id or task_id to remove them.')]
#[IsIdempotent]
class UpdateTimeEntry extends SolidtimeTool
{
    use TimeEntryFields;

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'time_entry_id' => ['required', 'string'],
            'start' => ['string'],
            'end' => ['string'],
        ]);
        $organizationId = $this->organizationId($request);
        $body = $this->timeEntryFields($request);
        if (isset($validated['start'])) {
            $body['start'] = $this->parseDateTime($request, $validated['start']);
        }
        if (isset($validated['end'])) {
            $body['end'] = $this->parseDateTime($request, $validated['end']);
        }
        if ($body === []) {
            return Response::error('Nothing to change: pass at least one field.');
        }
        $response = $this->api->put('organizations/'.$organizationId.'/time-entries/'.$validated['time_entry_id'], $body);
        if (! $response->successful()) {
            return $this->error($response);
        }

        return $this->json([
            'updated' => true,
            'time_entry' => $this->presentTimeEntries($request, $organizationId, [$response->json('data')])[0],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->organizationSchema($schema),
            'time_entry_id' => $schema->string()->required()->description('ID of the time entry.'),
            'start' => $schema->string()->description('New start (ISO 8601 date time).'),
            'end' => $schema->string()->description('New end (ISO 8601 date time).'),
            ...$this->timeEntryFieldsSchema($schema),
        ];
    }
}
