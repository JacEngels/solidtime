<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp;

use App\Enums\Role;
use App\Mcp\Servers\SolidtimeServer;
use App\Mcp\Support\InternalApi;
use App\Mcp\Tools\CreateClient;
use App\Mcp\Tools\CreateProject;
use App\Mcp\Tools\CreateTask;
use App\Mcp\Tools\DeleteClient;
use App\Mcp\Tools\DeleteProject;
use App\Mcp\Tools\DeleteTask;
use App\Mcp\Tools\UpdateClient;
use App\Mcp\Tools\UpdateProject;
use App\Mcp\Tools\UpdateTask;
use App\Models\Client;
use App\Models\CustomField;
use App\Models\Project;
use App\Models\Task;
use App\Models\TimeEntry;
use Laravel\Mcp\Server\Testing\TestResponse;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCaseWithDatabase;

#[UsesClass(SolidtimeServer::class)]
#[UsesClass(InternalApi::class)]
class SolidtimeServerManagementToolsTest extends TestCaseWithDatabase
{
    /**
     * @return array<string, mixed>
     */
    private function structured(TestResponse $response): array
    {
        $content = (fn () => $this->response->toArray())->call($response);
        $text = $content['result']['content'][0]['text'] ?? null;
        $this->assertIsString($text, 'Tool returned no text: '.json_encode($content));

        return json_decode($text, true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_client_can_be_created_updated_and_deleted_with_custom_fields_by_name(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        CustomField::factory()->forOrganization($data->organization)->withKey('debtor_number')->create(['name' => 'Debtor number']);
        CustomField::factory()->forOrganization($data->organization)->withKey('vat')->create(['name' => 'VAT']);

        // Act
        $create = SolidtimeServer::actingAs($data->user, 'api')->tool(CreateClient::class, [
            'name' => 'Acme',
            'custom_fields' => ['Debtor number' => '00123'],
        ]);
        $create->assertOk();
        $clientId = $this->structured($create)['client']['id'];
        $update = SolidtimeServer::actingAs($data->user, 'api')->tool(UpdateClient::class, [
            'client_id' => $clientId,
            'name' => 'Acme B.V.',
            'custom_fields' => ['vat' => 'NL001'],
        ]);
        $update->assertOk();
        $client = Client::query()->findOrFail($clientId);
        $delete = SolidtimeServer::actingAs($data->user, 'api')->tool(DeleteClient::class, ['client_id' => $clientId]);

        // Assert
        $this->assertSame('Acme B.V.', $client->name);
        $this->assertEqualsCanonicalizing(['debtor_number' => '00123', 'vat' => 'NL001'], $client->custom_fields);
        $delete->assertOk();
        $this->assertNull(Client::query()->find($clientId));
    }

    public function test_unknown_custom_field_lists_the_available_fields(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        CustomField::factory()->forOrganization($data->organization)->withKey('debtor_number')->create(['name' => 'Debtor number']);

        // Act
        $response = SolidtimeServer::actingAs($data->user, 'api')->tool(CreateClient::class, [
            'name' => 'Acme',
            'custom_fields' => ['Customer number' => '1'],
        ]);

        // Assert
        $response->assertHasErrors(['Unknown custom field "Customer number". Available fields: Debtor number.']);
        $this->assertSame(0, Client::query()->count());
    }

    public function test_client_with_projects_can_not_be_deleted_but_archived(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $client = Client::factory()->forOrganization($data->organization)->create();
        Project::factory()->forOrganization($data->organization)->forClient($client)->create();

        // Act
        $delete = SolidtimeServer::actingAs($data->user, 'api')->tool(DeleteClient::class, ['client_id' => $client->id]);
        $archive = SolidtimeServer::actingAs($data->user, 'api')->tool(UpdateClient::class, ['client_id' => $client->id, 'is_archived' => true]);

        // Assert
        $delete->assertHasErrors(['The client is still used by a project and can not be deleted.']);
        $archive->assertOk();
        $this->assertNotNull($client->refresh()->archived_at);
    }

    public function test_project_can_be_created_updated_and_deleted(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $client = Client::factory()->forOrganization($data->organization)->create();

        // Act
        $create = SolidtimeServer::actingAs($data->user, 'api')->tool(CreateProject::class, [
            'name' => 'Website',
            'client_id' => $client->id,
            'is_billable' => true,
            'billable_rate' => 95.5,
        ]);
        $create->assertOk();
        $projectId = $this->structured($create)['project']['id'];
        $project = Project::query()->findOrFail($projectId);
        $this->assertSame($client->id, $project->client_id);
        $this->assertTrue($project->is_billable);
        $this->assertSame(9550, $project->billable_rate);
        $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/i', $project->color);

        $update = SolidtimeServer::actingAs($data->user, 'api')->tool(UpdateProject::class, [
            'project_id' => $projectId,
            'name' => 'Website 2.0',
            'client_id' => null,
        ]);
        $update->assertOk();
        $project->refresh();
        $delete = SolidtimeServer::actingAs($data->user, 'api')->tool(DeleteProject::class, ['project_id' => $projectId]);

        // Assert
        $this->assertSame('Website 2.0', $project->name);
        $this->assertNull($project->client_id);
        $this->assertTrue($project->is_billable);
        $this->assertSame(9550, $project->billable_rate);
        $delete->assertOk();
        $this->assertNull(Project::query()->find($projectId));
    }

    public function test_project_with_time_entries_can_not_be_deleted(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $project = Project::factory()->forOrganization($data->organization)->create();
        TimeEntry::factory()->forOrganization($data->organization)->forMember($data->member)->forProject($project)->create();

        // Act
        $response = SolidtimeServer::actingAs($data->user, 'api')->tool(DeleteProject::class, ['project_id' => $project->id]);

        // Assert
        $response->assertHasErrors(['The project is still used by a time entry and can not be deleted.']);
        $this->assertNotNull(Project::query()->find($project->id));
    }

    public function test_task_can_be_created_marked_as_done_and_deleted(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $project = Project::factory()->forOrganization($data->organization)->create();

        // Act
        $create = SolidtimeServer::actingAs($data->user, 'api')->tool(CreateTask::class, [
            'name' => 'Design',
            'project_id' => $project->id,
        ]);
        $create->assertOk();
        $taskId = $this->structured($create)['task']['id'];
        $update = SolidtimeServer::actingAs($data->user, 'api')->tool(UpdateTask::class, [
            'task_id' => $taskId,
            'is_done' => true,
        ]);
        $update->assertOk();
        $task = Task::query()->findOrFail($taskId);
        $delete = SolidtimeServer::actingAs($data->user, 'api')->tool(DeleteTask::class, ['task_id' => $taskId]);

        // Assert
        $this->assertSame('Design', $task->name);
        $this->assertSame($project->id, $task->project_id);
        $this->assertNotNull($task->done_at);
        $this->assertTrue($this->structured($update)['task']['is_done']);
        $delete->assertOk();
        $this->assertNull(Task::query()->find($taskId));
    }

    public function test_employee_can_not_manage_projects_tasks_and_clients(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $client = Client::factory()->forOrganization($data->organization)->create(['name' => 'Acme']);
        $project = Project::factory()->forOrganization($data->organization)->isPublic()->create(['name' => 'Website']);
        $task = Task::factory()->forOrganization($data->organization)->forProject($project)->create(['name' => 'Design']);

        // Act
        $responses = [
            SolidtimeServer::actingAs($data->user, 'api')->tool(CreateClient::class, ['name' => 'New client']),
            SolidtimeServer::actingAs($data->user, 'api')->tool(UpdateClient::class, ['client_id' => $client->id, 'name' => 'Changed']),
            SolidtimeServer::actingAs($data->user, 'api')->tool(DeleteClient::class, ['client_id' => $client->id]),
            SolidtimeServer::actingAs($data->user, 'api')->tool(CreateProject::class, ['name' => 'New project']),
            SolidtimeServer::actingAs($data->user, 'api')->tool(UpdateProject::class, ['project_id' => $project->id, 'name' => 'Changed']),
            SolidtimeServer::actingAs($data->user, 'api')->tool(DeleteProject::class, ['project_id' => $project->id]),
            SolidtimeServer::actingAs($data->user, 'api')->tool(CreateTask::class, ['name' => 'New task', 'project_id' => $project->id]),
            SolidtimeServer::actingAs($data->user, 'api')->tool(UpdateTask::class, ['task_id' => $task->id, 'name' => 'Changed']),
            SolidtimeServer::actingAs($data->user, 'api')->tool(DeleteTask::class, ['task_id' => $task->id]),
        ];

        // Assert
        foreach ($responses as $response) {
            $response->assertHasErrors(['You do not have permission to do this.']);
        }
        $this->assertSame('Acme', $client->refresh()->name);
        $this->assertSame('Website', $project->refresh()->name);
        $this->assertSame('Design', $task->refresh()->name);
        $this->assertSame(1, Client::query()->count());
        $this->assertSame(1, Project::query()->count());
        $this->assertSame(1, Task::query()->count());
    }

    public function test_projects_of_other_organizations_can_not_be_changed(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $other = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($other->organization)->create(['name' => 'Secret']);

        // Act
        $update = SolidtimeServer::actingAs($data->user, 'api')->tool(UpdateProject::class, ['project_id' => $project->id, 'name' => 'Hacked']);
        $updateOtherOrganization = SolidtimeServer::actingAs($data->user, 'api')->tool(UpdateProject::class, [
            'organization_id' => $other->organization->id,
            'project_id' => $project->id,
            'name' => 'Hacked',
        ]);
        $delete = SolidtimeServer::actingAs($data->user, 'api')->tool(DeleteProject::class, ['project_id' => $project->id]);

        // Assert
        $update->assertHasErrors(['Project not found.']);
        $updateOtherOrganization->assertHasErrors();
        $delete->assertHasErrors();
        $this->assertSame('Secret', $project->refresh()->name);
    }
}
