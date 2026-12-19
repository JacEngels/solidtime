<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_organizations')]
#[Description('Shows the authenticated user (name, timezone) and the organizations they are a member of, with their role. The current organization is used when a tool is called without organization_id.')]
#[IsReadOnly]
class ListOrganizations extends SolidtimeTool
{
    public function handle(Request $request): Response
    {
        $user = $this->user($request);
        $memberships = $this->api->get('users/me/memberships');
        if (! $memberships->successful()) {
            return $this->error($memberships);
        }

        return $this->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'timezone' => $user->timezone,
            ],
            'organizations' => array_map(fn (array $membership): array => [
                'id' => $membership['organization']['id'],
                'name' => $membership['organization']['name'],
                'currency' => $membership['organization']['currency'] ?? null,
                'role' => $membership['role'],
                'member_id' => $membership['id'],
                'is_current' => $membership['organization']['id'] === $user->current_team_id,
            ], $memberships->json('data', [])),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
