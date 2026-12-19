<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp;

use App\Enums\Role;
use App\Mcp\Servers\SolidtimeServer;
use App\Mcp\Support\InternalApi;
use App\Models\Passport\Client as PassportClient;
use App\Models\Project;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCaseWithDatabase;

#[UsesClass(SolidtimeServer::class)]
#[UsesClass(InternalApi::class)]
class McpHttpEndpointTest extends TestCaseWithDatabase
{
    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function rpc(string $method, array $params = [], int $id = 1): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params];
    }

    /**
     * @return array<string, string>
     */
    private function mcpHeaders(): array
    {
        return [
            'Accept' => 'application/json, text/event-stream',
            'MCP-Protocol-Version' => '2025-06-18',
        ];
    }

    public function test_mcp_endpoint_requires_authentication_and_points_to_the_oauth_metadata(): void
    {
        // Act
        $response = $this->postJson('/mcp', $this->rpc('initialize'), $this->mcpHeaders());

        // Assert
        $response->assertStatus(401);
        $response->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", resource_metadata="'.url('/.well-known/oauth-protected-resource/mcp').'"');
    }

    public function test_oauth_metadata_points_to_the_passport_endpoints(): void
    {
        // Act
        $protectedResource = $this->getJson('/.well-known/oauth-protected-resource/mcp');
        $authorizationServer = $this->getJson('/.well-known/oauth-authorization-server');

        // Assert
        $protectedResource->assertOk();
        $protectedResource->assertJsonPath('resource', url('/mcp'));
        $authorizationServer->assertOk();
        $authorizationServer->assertJsonPath('authorization_endpoint', route('passport.authorizations.authorize'));
        $authorizationServer->assertJsonPath('token_endpoint', route('passport.token'));
        $authorizationServer->assertJsonPath('registration_endpoint', route('mcp.oauth.register'));
        $authorizationServer->assertJsonPath('code_challenge_methods_supported', ['S256']);
    }

    public function test_mcp_clients_can_register_themselves(): void
    {
        // Act
        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Claude',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        ]);

        // Assert
        $response->assertCreated();
        $response->assertJsonPath('token_endpoint_auth_method', 'none');
        $client = PassportClient::query()->findOrFail($response->json('client_id'));
        $this->assertSame('Claude', $client->name);
        $this->assertSame(['https://claude.ai/api/mcp/auth_callback'], $client->redirect_uris);
        $this->assertFalse($client->confidential());
        $this->assertContains('authorization_code', $client->grant_types);
    }

    public function test_authenticated_user_can_initialize_and_call_tools_over_http(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        Project::factory()->forOrganization($data->organization)->isPublic()->create(['name' => 'Website']);
        Passport::actingAs($data->user, ['mcp:use']);

        // Act
        $initialize = $this->postJson('/mcp', $this->rpc('initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => new \stdClass,
            'clientInfo' => ['name' => 'test', 'version' => '1.0'],
        ]), $this->mcpHeaders());
        $call = $this->postJson('/mcp', $this->rpc('tools/call', [
            'name' => 'list_projects',
            'arguments' => new \stdClass,
        ], 2), $this->mcpHeaders());

        // Assert
        $initialize->assertOk();
        $initialize->assertJsonPath('result.serverInfo.name', 'solidtime');
        $call->assertOk();
        $call->assertJsonPath('result.isError', false);
        $projects = json_decode($call->json('result.content.0.text'), true);
        $this->assertSame(['Website'], array_column($projects['projects'], 'name'));
    }

    public function test_full_oauth_flow_of_an_mcp_client(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        Project::factory()->forOrganization($data->organization)->isPublic()->create(['name' => 'Website']);
        $redirectUri = 'https://claude.ai/api/mcp/auth_callback';
        $codeVerifier = str_repeat('a', 64);
        $codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
        $this->withoutVite();

        // Act: dynamic client registration
        $clientId = $this->postJson('/oauth/register', [
            'client_name' => 'Claude',
            'redirect_uris' => [$redirectUri],
        ])->assertCreated()->json('client_id');

        // Act: authorization by the logged in user
        $this->actingAs($data->user);
        $authorize = $this->get(route('passport.authorizations.authorize', [
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => 'mcp:use',
            'state' => 'test-state',
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
        ]));
        $authorize->assertOk();
        $authorize->assertSee('Claude');
        $approve = $this->post(route('passport.authorizations.approve'), [
            'state' => 'test-state',
            'client_id' => $clientId,
            'auth_token' => session('authToken'),
        ]);
        $approve->assertRedirect();
        parse_str((string) parse_url((string) $approve->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertSame('test-state', $query['state']);

        // Act: token exchange with PKCE, without session
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $token = $this->postJson(route('passport.token'), [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'code_verifier' => $codeVerifier,
            'code' => $query['code'],
        ]);
        $token->assertOk();
        $accessToken = $token->json('access_token');
        $this->assertIsString($accessToken);
        $this->assertIsString($token->json('refresh_token'));

        // Act: call a tool with the access token
        $this->app['auth']->forgetGuards();
        $call = $this->postJson('/mcp', $this->rpc('tools/call', [
            'name' => 'list_projects',
            'arguments' => new \stdClass,
        ]), [...$this->mcpHeaders(), 'Authorization' => 'Bearer '.$accessToken]);

        // Assert
        $call->assertOk();
        $call->assertJsonPath('result.isError', false);
        $projects = json_decode($call->json('result.content.0.text'), true);
        $this->assertSame(['Website'], array_column($projects['projects'], 'name'));
    }
}
