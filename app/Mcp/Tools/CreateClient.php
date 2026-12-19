<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('create_client')]
#[Description('Creates a client, optionally with custom field values like a debtor number.')]
class CreateClient extends SolidtimeTool
{
    use ClientFields;

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'name' => ['required', 'string'],
        ]);
        $organizationId = $this->organizationId($request);
        $body = ['name' => $validated['name']];
        $customFields = $this->customFieldValues($request, $organizationId);
        if ($customFields !== null) {
            $body['custom_fields'] = $customFields;
        }
        $response = $this->api->post('organizations/'.$organizationId.'/clients', $body);
        if (! $response->successful()) {
            return $this->error($response);
        }

        return $this->json(['created' => true, 'client' => $this->presentClient($response->json('data'))]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->organizationSchema($schema),
            'name' => $schema->string()->required()->description('Name of the client.'),
            ...$this->clientFieldsSchema($schema),
        ];
    }
}
