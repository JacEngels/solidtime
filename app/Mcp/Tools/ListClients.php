<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_clients')]
#[Description('Lists the clients of the organization, including their custom fields (e.g. a debtor number).')]
#[IsReadOnly]
class ListClients extends SolidtimeTool
{
    public function handle(Request $request): Response
    {
        $organizationId = $this->organizationId($request);
        $clients = $this->api->getAllPages('organizations/'.$organizationId.'/clients', ['archived' => $request->get('archived', 'false')]);
        if (! $clients->successful()) {
            return $this->error($clients);
        }
        $fieldNames = [];
        $customFields = $this->api->get('organizations/'.$organizationId.'/custom-fields');
        if ($customFields->successful()) {
            $fieldNames = array_column($customFields->json('data', []), 'name', 'key');
        }
        $search = mb_strtolower((string) $request->get('search', ''));

        $result = [];
        foreach ($clients->json('data', []) as $client) {
            $customFieldValues = [];
            foreach ($client['custom_fields'] ?? [] as $key => $value) {
                $customFieldValues[$fieldNames[$key] ?? $key] = $value;
            }
            $haystack = mb_strtolower($client['name'].' '.implode(' ', array_map(strval(...), $customFieldValues)));
            if ($search !== '' && ! str_contains($haystack, $search)) {
                continue;
            }
            $result[] = [
                'id' => $client['id'],
                'name' => $client['name'],
                'is_archived' => $client['is_archived'],
                'custom_fields' => $customFieldValues === [] ? new \stdClass : $customFieldValues,
            ];
        }

        return $this->json(['clients' => $result]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->organizationSchema($schema),
            'search' => $schema->string()->description('Only clients whose name or custom field values contain this text (case insensitive).'),
            'archived' => $schema->string()->enum(['false', 'true', 'all'])->description('Archived clients: false (default), true or all.'),
        ];
    }
}
