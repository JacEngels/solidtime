<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Service\ColorService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('create_project')]
#[Description('Creates a project, optionally for a client.')]
class CreateProject extends SolidtimeTool
{
    use ProjectFields;

    public function handle(Request $request, ColorService $colorService): Response
    {
        $validated = $request->validate([
            'name' => ['required', 'string'],
        ]);
        $organizationId = $this->organizationId($request);
        $response = $this->api->post('organizations/'.$organizationId.'/projects', [
            'name' => $validated['name'],
            'color' => $request->get('color') ?? $colorService->getRandomColor(),
            'is_billable' => (bool) $request->get('is_billable', false),
            'client_id' => $request->get('client_id'),
            'is_public' => (bool) $request->get('is_public', false),
            ...$this->optionalProjectFields($request),
        ]);
        if (! $response->successful()) {
            return $this->error($response);
        }

        return $this->json(['created' => true, 'project' => $this->presentProject($response->json('data'))]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->organizationSchema($schema),
            'name' => $schema->string()->required()->description('Name of the project.'),
            ...$this->projectFieldsSchema($schema),
        ];
    }
}
