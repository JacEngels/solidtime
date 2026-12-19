<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1;

use App\Enums\CustomFieldEntityType;
use App\Http\Controllers\Api\V1\CustomFieldController;
use App\Models\Client;
use App\Models\CustomField;
use App\Models\Organization;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\UsesClass;

#[UsesClass(CustomFieldController::class)]
class CustomFieldEndpointTest extends ApiEndpointTestAbstract
{
    public function test_index_endpoint_fails_if_user_has_no_permission_to_view_custom_fields(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        CustomField::factory()->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.custom-fields.index', [$data->organization->getKey()]));

        // Assert
        $response->assertForbidden();
    }

    public function test_index_endpoint_returns_custom_fields_of_organization_only(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['custom-fields:view']);
        $customField = CustomField::factory()->forOrganization($data->organization)->withKey('debtor_number')->unique()->create();
        CustomField::factory()->forOrganization(Organization::factory()->create())->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.custom-fields.index', [$data->organization->getKey(), 'entity_type' => 'client']));

        // Assert
        $response->assertStatus(200);
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $customField->getKey());
        $response->assertJsonPath('data.0.key', 'debtor_number');
        $response->assertJsonPath('data.0.entity_type', 'client');
        $response->assertJsonPath('data.0.is_unique', true);
    }

    public function test_store_endpoint_fails_if_user_has_no_permission_to_create_custom_fields(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['custom-fields:view']);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.custom-fields.store', [$data->organization->getKey()]), [
            'entity_type' => 'client',
            'key' => 'debtor_number',
            'name' => 'Debtor number',
        ]);

        // Assert
        $response->assertForbidden();
        $this->assertDatabaseCount(CustomField::class, 0);
    }

    public function test_store_endpoint_creates_custom_field(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['custom-fields:create']);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.custom-fields.store', [$data->organization->getKey()]), [
            'entity_type' => 'client',
            'key' => 'debtor_number',
            'name' => 'Debtor number',
            'is_unique' => true,
            'show_in_table' => true,
        ]);

        // Assert
        $response->assertStatus(201);
        $response->assertJsonPath('data.key', 'debtor_number');
        $response->assertJsonPath('data.show_in_table', true);
        $this->assertDatabaseHas(CustomField::class, [
            'organization_id' => $data->organization->getKey(),
            'entity_type' => CustomFieldEntityType::Client->value,
            'key' => 'debtor_number',
            'name' => 'Debtor number',
            'is_unique' => true,
            'show_in_table' => true,
        ]);
    }

    public function test_store_endpoint_fails_if_key_is_invalid(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['custom-fields:create']);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.custom-fields.store', [$data->organization->getKey()]), [
            'entity_type' => 'client',
            'key' => "Debtor-Number'",
            'name' => 'Debtor number',
        ]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['key']);
    }

    public function test_store_endpoint_fails_if_key_already_exists_in_organization(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['custom-fields:create']);
        CustomField::factory()->forOrganization($data->organization)->withKey('debtor_number')->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.custom-fields.store', [$data->organization->getKey()]), [
            'entity_type' => 'client',
            'key' => 'debtor_number',
            'name' => 'Debtor number',
        ]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['key' => 'A custom field with the same key already exists in the organization.']);
    }

    public function test_store_endpoint_allows_same_key_in_different_organization(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['custom-fields:create']);
        CustomField::factory()->forOrganization(Organization::factory()->create())->withKey('debtor_number')->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.custom-fields.store', [$data->organization->getKey()]), [
            'entity_type' => 'client',
            'key' => 'debtor_number',
            'name' => 'Debtor number',
        ]);

        // Assert
        $response->assertStatus(201);
    }

    public function test_update_endpoint_fails_if_custom_field_belongs_to_other_organization(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['custom-fields:update']);
        $customField = CustomField::factory()->forOrganization(Organization::factory()->create())->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.custom-fields.update', [$data->organization->getKey(), $customField->getKey()]), [
            'name' => 'New name',
        ]);

        // Assert
        $response->assertForbidden();
    }

    public function test_update_endpoint_updates_name_and_uniqueness_but_not_key(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['custom-fields:update']);
        $customField = CustomField::factory()->forOrganization($data->organization)->withKey('debtor_number')->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.custom-fields.update', [$data->organization->getKey(), $customField->getKey()]), [
            'name' => 'Debiteurnummer',
            'key' => 'other_key',
            'is_unique' => true,
        ]);

        // Assert
        $response->assertStatus(200);
        $customField->refresh();
        $this->assertSame('Debiteurnummer', $customField->name);
        $this->assertSame('debtor_number', $customField->key);
        $this->assertTrue($customField->is_unique);
        $this->assertFalse($customField->show_in_table);
    }

    public function test_update_endpoint_can_show_field_as_table_column(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['custom-fields:update']);
        $customField = CustomField::factory()->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.custom-fields.update', [$data->organization->getKey(), $customField->getKey()]), [
            'name' => $customField->name,
            'show_in_table' => true,
        ]);

        // Assert
        $response->assertStatus(200);
        $response->assertJsonPath('data.show_in_table', true);
        $this->assertTrue($customField->refresh()->show_in_table);
    }

    public function test_update_endpoint_fails_to_make_field_unique_if_values_are_duplicated(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['custom-fields:update']);
        $customField = CustomField::factory()->forOrganization($data->organization)->withKey('debtor_number')->create();
        Client::factory()->forOrganization($data->organization)->create(['custom_fields' => ['debtor_number' => '1000']]);
        Client::factory()->forOrganization($data->organization)->create(['custom_fields' => ['debtor_number' => '1000']]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.custom-fields.update', [$data->organization->getKey(), $customField->getKey()]), [
            'name' => 'Debtor number',
            'is_unique' => true,
        ]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['is_unique']);
        $this->assertFalse($customField->refresh()->is_unique);
    }

    public function test_destroy_endpoint_fails_if_user_has_no_permission_to_delete_custom_fields(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['custom-fields:view']);
        $customField = CustomField::factory()->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.custom-fields.destroy', [$data->organization->getKey(), $customField->getKey()]));

        // Assert
        $response->assertForbidden();
        $this->assertDatabaseHas(CustomField::class, ['id' => $customField->getKey()]);
    }

    public function test_destroy_endpoint_deletes_custom_field_and_removes_values_from_clients(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['custom-fields:delete']);
        $customField = CustomField::factory()->forOrganization($data->organization)->withKey('debtor_number')->create();
        $client = Client::factory()->forOrganization($data->organization)->create(['custom_fields' => ['debtor_number' => '1000', 'other' => 'x']]);
        $clientWithOnlyThisField = Client::factory()->forOrganization($data->organization)->create(['custom_fields' => ['debtor_number' => '2000']]);
        $otherOrganizationClient = Client::factory()->create(['custom_fields' => ['debtor_number' => '3000']]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.custom-fields.destroy', [$data->organization->getKey(), $customField->getKey()]));

        // Assert
        $response->assertStatus(204);
        $this->assertDatabaseMissing(CustomField::class, ['id' => $customField->getKey()]);
        $this->assertSame(['other' => 'x'], $client->refresh()->custom_fields);
        $this->assertNull($clientWithOnlyThisField->refresh()->custom_fields);
        $this->assertSame(['debtor_number' => '3000'], $otherOrganizationClient->refresh()->custom_fields);
    }
}
