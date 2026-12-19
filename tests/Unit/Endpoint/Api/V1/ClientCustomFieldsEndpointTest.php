<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1;

use App\Http\Controllers\Api\V1\ClientController;
use App\Models\Client;
use App\Models\CustomField;
use App\Models\Organization;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\UsesClass;

#[UsesClass(ClientController::class)]
class ClientCustomFieldsEndpointTest extends ApiEndpointTestAbstract
{
    public function test_index_endpoint_returns_custom_fields_as_object(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['clients:view', 'clients:view:all']);
        Client::factory()->forOrganization($data->organization)->create(['custom_fields' => ['debtor_number' => '1000']]);
        Client::factory()->forOrganization($data->organization)->create(['custom_fields' => null]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.clients.index', [$data->organization->getKey()]));

        // Assert
        $response->assertStatus(200);
        $content = $response->getContent();
        $this->assertIsString($content);
        $this->assertStringContainsString('"custom_fields":{"debtor_number":"1000"}', $content);
        $this->assertStringContainsString('"custom_fields":{}', $content);
    }

    public function test_index_endpoint_can_filter_by_custom_field_value(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['clients:view', 'clients:view:all']);
        $client = Client::factory()->forOrganization($data->organization)->create(['custom_fields' => ['debtor_number' => '1000']]);
        Client::factory()->forOrganization($data->organization)->create(['custom_fields' => ['debtor_number' => '2000']]);
        Client::factory()->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.clients.index', [
            $data->organization->getKey(),
            'custom_fields' => ['debtor_number' => '1000'],
        ]));

        // Assert
        $response->assertStatus(200);
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $client->getKey());
    }

    public function test_index_endpoint_rejects_invalid_custom_field_filter_key(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['clients:view', 'clients:view:all']);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.clients.index', [
            $data->organization->getKey(),
            'custom_fields' => ["debtor'number" => '1000'],
        ]));

        // Assert
        $response->assertStatus(422);
    }

    public function test_store_endpoint_creates_client_with_custom_fields(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['clients:create']);
        CustomField::factory()->forOrganization($data->organization)->withKey('debtor_number')->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.clients.store', [$data->organization->getKey()]), [
            'name' => 'Acme',
            'custom_fields' => ['debtor_number' => ' 1000 '],
        ]);

        // Assert
        $response->assertStatus(201);
        $response->assertJsonPath('data.custom_fields.debtor_number', '1000');
        $client = Client::query()->findOrFail($response->json('data.id'));
        $this->assertSame(['debtor_number' => '1000'], $client->custom_fields);
    }

    public function test_store_endpoint_fails_for_unknown_custom_field(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['clients:create']);
        CustomField::factory()->forOrganization(Organization::factory()->create())->withKey('debtor_number')->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.clients.store', [$data->organization->getKey()]), [
            'name' => 'Acme',
            'custom_fields' => ['debtor_number' => '1000'],
        ]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['custom_fields.debtor_number']);
        $this->assertDatabaseCount(Client::class, 0);
    }

    public function test_store_endpoint_fails_if_unique_custom_field_value_is_already_used(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['clients:create']);
        CustomField::factory()->forOrganization($data->organization)->withKey('debtor_number')->unique()->create();
        Client::factory()->forOrganization($data->organization)->create(['custom_fields' => ['debtor_number' => '1000']]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.clients.store', [$data->organization->getKey()]), [
            'name' => 'Acme',
            'custom_fields' => ['debtor_number' => '1000'],
        ]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['custom_fields.debtor_number']);
    }

    public function test_store_endpoint_allows_unique_value_that_is_used_in_other_organization(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['clients:create']);
        CustomField::factory()->forOrganization($data->organization)->withKey('debtor_number')->unique()->create();
        Client::factory()->create(['custom_fields' => ['debtor_number' => '1000']]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.clients.store', [$data->organization->getKey()]), [
            'name' => 'Acme',
            'custom_fields' => ['debtor_number' => '1000'],
        ]);

        // Assert
        $response->assertStatus(201);
    }

    public function test_update_endpoint_merges_custom_fields_and_removes_empty_values(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['clients:update']);
        CustomField::factory()->forOrganization($data->organization)->withKey('debtor_number')->unique()->create();
        CustomField::factory()->forOrganization($data->organization)->withKey('label')->create();
        CustomField::factory()->forOrganization($data->organization)->withKey('region')->create();
        $client = Client::factory()->forOrganization($data->organization)->create([
            'custom_fields' => ['debtor_number' => '1000', 'label' => 'A', 'region' => 'North'],
        ]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.clients.update', [$data->organization->getKey(), $client->getKey()]), [
            'name' => $client->name,
            'custom_fields' => ['debtor_number' => '1000', 'label' => '', 'region' => 'South'],
        ]);

        // Assert
        $response->assertStatus(200);
        $this->assertEquals(['debtor_number' => '1000', 'region' => 'South'], $client->refresh()->custom_fields);
    }

    public function test_update_endpoint_keeps_custom_fields_if_not_given(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['clients:update']);
        $client = Client::factory()->forOrganization($data->organization)->create(['custom_fields' => ['debtor_number' => '1000']]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.clients.update', [$data->organization->getKey(), $client->getKey()]), [
            'name' => 'New name',
        ]);

        // Assert
        $response->assertStatus(200);
        $this->assertSame(['debtor_number' => '1000'], $client->refresh()->custom_fields);
    }

    public function test_update_endpoint_fails_if_unique_value_is_used_by_other_client(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['clients:update']);
        CustomField::factory()->forOrganization($data->organization)->withKey('debtor_number')->unique()->create();
        Client::factory()->forOrganization($data->organization)->create(['custom_fields' => ['debtor_number' => '1000']]);
        $client = Client::factory()->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.clients.update', [$data->organization->getKey(), $client->getKey()]), [
            'name' => $client->name,
            'custom_fields' => ['debtor_number' => '1000'],
        ]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['custom_fields.debtor_number']);
    }

    public function test_update_multiple_endpoint_fails_if_user_has_no_permission_to_update_clients(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['clients:view']);
        CustomField::factory()->forOrganization($data->organization)->withKey('debtor_number')->create();
        $client = Client::factory()->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->patchJson(route('api.v1.clients.update-multiple', [$data->organization->getKey()]), [
            'clients' => [['id' => $client->getKey(), 'custom_fields' => ['debtor_number' => '1000']]],
        ]);

        // Assert
        $response->assertForbidden();
        $this->assertNull($client->refresh()->custom_fields);
    }

    public function test_update_multiple_endpoint_updates_clients_by_id_and_name_and_reports_errors(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['clients:update']);
        CustomField::factory()->forOrganization($data->organization)->withKey('debtor_number')->unique()->create();
        $clientById = Client::factory()->forOrganization($data->organization)->create(['custom_fields' => ['debtor_number' => 'old']]);
        $clientByName = Client::factory()->forOrganization($data->organization)->create(['name' => 'Acme']);
        Client::factory()->forOrganization($data->organization)->create(['custom_fields' => ['debtor_number' => 'taken']]);
        $clientWithConflict = Client::factory()->forOrganization($data->organization)->create();
        $otherOrganizationClient = Client::factory()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->patchJson(route('api.v1.clients.update-multiple', [$data->organization->getKey()]), [
            'clients' => [
                ['id' => $clientById->getKey(), 'custom_fields' => ['debtor_number' => '1000']],
                ['name' => 'Acme', 'custom_fields' => ['debtor_number' => '2000']],
                ['id' => $clientWithConflict->getKey(), 'custom_fields' => ['debtor_number' => 'taken']],
                ['id' => $otherOrganizationClient->getKey(), 'custom_fields' => ['debtor_number' => '3000']],
                ['name' => 'Does not exist', 'custom_fields' => ['debtor_number' => '4000']],
            ],
        ]);

        // Assert
        $response->assertStatus(200);
        $response->assertJsonPath('success', [$clientById->getKey(), $clientByName->getKey()]);
        $response->assertJsonCount(3, 'error');
        $response->assertJsonPath('error.0.index', 2);
        $response->assertJsonPath('error.0.id', $clientWithConflict->getKey());
        $response->assertJsonPath('error.1.index', 3);
        $response->assertJsonPath('error.2.index', 4);
        $response->assertJsonPath('error.2.name', 'Does not exist');
        $this->assertSame(['debtor_number' => '1000'], $clientById->refresh()->custom_fields);
        $this->assertSame(['debtor_number' => '2000'], $clientByName->refresh()->custom_fields);
        $this->assertNull($clientWithConflict->refresh()->custom_fields);
        $this->assertNull($otherOrganizationClient->refresh()->custom_fields);
    }

    public function test_update_multiple_endpoint_fails_for_unknown_keys_and_duplicate_unique_values_in_request(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['clients:update']);
        CustomField::factory()->forOrganization($data->organization)->withKey('debtor_number')->unique()->create();
        $clients = Client::factory()->forOrganization($data->organization)->createMany(2);
        Passport::actingAs($data->user);

        // Act
        $response = $this->patchJson(route('api.v1.clients.update-multiple', [$data->organization->getKey()]), [
            'clients' => [
                ['id' => $clients->get(0)->getKey(), 'custom_fields' => ['debtor_number' => '1000', 'unknown' => 'x']],
                ['id' => $clients->get(1)->getKey(), 'custom_fields' => ['debtor_number' => '1000']],
            ],
        ]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors([
            'clients.0.custom_fields.unknown',
            'clients.1.custom_fields.debtor_number',
        ]);
        $this->assertNull($clients->get(0)->refresh()->custom_fields);
    }
}
