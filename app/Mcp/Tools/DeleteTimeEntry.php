<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('delete_time_entry')]
#[Description('Deletes a time entry permanently.')]
#[IsDestructive]
class DeleteTimeEntry extends SolidtimeTool
{
    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'time_entry_id' => ['required', 'string'],
        ]);
        $organizationId = $this->organizationId($request);
        $response = $this->api->delete('organizations/'.$organizationId.'/time-entries/'.$validated['time_entry_id']);
        if (! $response->successful()) {
            return $this->error($response);
        }

        return $this->json(['deleted' => true, 'time_entry_id' => $validated['time_entry_id']]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->organizationSchema($schema),
            'time_entry_id' => $schema->string()->required()->description('ID of the time entry.'),
        ];
    }
}
