<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('delete_client')]
#[Description('Deletes a client permanently. Only possible if it has no projects; otherwise archive it with update_client.')]
#[IsDestructive]
class DeleteClient extends SolidtimeTool
{
    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'client_id' => ['required', 'string'],
        ]);
        $organizationId = $this->organizationId($request);
        $response = $this->api->delete('organizations/'.$organizationId.'/clients/'.$validated['client_id']);
        if (! $response->successful()) {
            return $this->error($response);
        }

        return $this->json(['deleted' => true, 'client_id' => $validated['client_id']]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->organizationSchema($schema),
            'client_id' => $schema->string()->required()->description('ID of the client.'),
        ];
    }
}
