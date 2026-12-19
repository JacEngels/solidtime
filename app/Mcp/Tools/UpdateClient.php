<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Models\Client;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('update_client')]
#[Description('Changes a client: rename it, archive or restore it, or set custom field values. Only the given fields are changed.')]
#[IsIdempotent]
class UpdateClient extends SolidtimeTool
{
    use ClientFields;

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'client_id' => ['required', 'string'],
            'name' => ['string'],
            'is_archived' => ['boolean'],
        ]);
        $organizationId = $this->organizationId($request);
        $client = Client::query()->where('organization_id', $organizationId)->whereKey($validated['client_id'])->first();
        if ($client === null) {
            return Response::error('Client not found.');
        }
        $body = ['name' => $validated['name'] ?? $client->name];
        if (array_key_exists('is_archived', $validated)) {
            $body['is_archived'] = $validated['is_archived'];
        }
        $customFields = $this->customFieldValues($request, $organizationId);
        if ($customFields !== null) {
            $body['custom_fields'] = $customFields;
        }
        $response = $this->api->put('organizations/'.$organizationId.'/clients/'.$client->id, $body);
        if (! $response->successful()) {
            return $this->error($response);
        }

        return $this->json(['updated' => true, 'client' => $this->presentClient($response->json('data'))]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->organizationSchema($schema),
            'client_id' => $schema->string()->required()->description('ID of the client.'),
            'name' => $schema->string()->description('New name.'),
            'is_archived' => $schema->boolean()->description('Archive (true) or restore (false) the client.'),
            ...$this->clientFieldsSchema($schema),
        ];
    }
}
