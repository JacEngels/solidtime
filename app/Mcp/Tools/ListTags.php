<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_tags')]
#[Description('Lists the tags of the organization.')]
#[IsReadOnly]
class ListTags extends SolidtimeTool
{
    public function handle(Request $request): Response
    {
        $organizationId = $this->organizationId($request);
        $tags = $this->api->getAllPages('organizations/'.$organizationId.'/tags');
        if (! $tags->successful()) {
            return $this->error($tags);
        }

        return $this->json(['tags' => array_map(fn (array $tag): array => [
            'id' => $tag['id'],
            'name' => $tag['name'],
        ], $tags->json('data', []))]);
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->organizationSchema($schema);
    }
}
