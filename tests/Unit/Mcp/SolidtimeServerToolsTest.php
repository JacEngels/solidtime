<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp;

use App\Enums\Role;
use App\Mcp\Servers\SolidtimeServer;
use App\Mcp\Support\InternalApi;
use App\Mcp\Tools\CreateTimeEntry;
use App\Mcp\Tools\DeleteTimeEntry;
use App\Mcp\Tools\GetActiveTimer;
use App\Mcp\Tools\ListClients;
use App\Mcp\Tools\ListOrganizations;
use App\Mcp\Tools\ListProjects;
use App\Mcp\Tools\ListTasks;
use App\Mcp\Tools\ListTimeEntries;
use App\Mcp\Tools\StartTimer;
use App\Mcp\Tools\StopTimer;
use App\Mcp\Tools\TimeReport;
use App\Mcp\Tools\UpdateTimeEntry;
use App\Models\Client;
use App\Models\CustomField;
use App\Models\Member;
use App\Models\Project;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Server\Testing\TestResponse;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCaseWithDatabase;

#[UsesClass(SolidtimeServer::class)]
#[UsesClass(InternalApi::class)]
class SolidtimeServerToolsTest extends TestCaseWithDatabase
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

    public function test_list_organizations_shows_the_user_and_memberships(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);

        // Act
        $response = SolidtimeServer::actingAs($data->user, 'api')->tool(ListOrganizations::class);

        // Assert
        $response->assertOk();
        $result = $this->structured($response);
        $this->assertSame($data->user->id, $result['user']['id']);
        $this->assertSame($data->organization->id, $result['organizations'][0]['id']);
        $this->assertSame($data->member->id, $result['organizations'][0]['member_id']);
        $this->assertSame('employee', $result['organizations'][0]['role']);
        $this->assertTrue($result['organizations'][0]['is_current']);
    }

    public function test_list_projects_and_clients_with_custom_fields(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        CustomField::factory()->forOrganization($data->organization)->withKey('debtor_number')->create(['name' => 'Debtor number']);
        $client = Client::factory()->forOrganization($data->organization)->create(['name' => 'Acme', 'custom_fields' => ['debtor_number' => '00123']]);
        Project::factory()->forOrganization($data->organization)->forClient($client)->create(['name' => 'Website']);
        Project::factory()->forOrganization($data->organization)->create(['name' => 'Internal']);

        // Act
        $projects = SolidtimeServer::actingAs($data->user, 'api')->tool(ListProjects::class, ['search' => 'acme']);
        $clients = SolidtimeServer::actingAs($data->user, 'api')->tool(ListClients::class, ['search' => '00123']);

        // Assert
        $projects->assertOk();
        $result = $this->structured($projects);
        $this->assertCount(1, $result['projects']);
        $this->assertSame('Website', $result['projects'][0]['name']);
        $this->assertSame('Acme', $result['projects'][0]['client']['name']);
        $clients->assertOk();
        $result = $this->structured($clients);
        $this->assertSame([['id' => $client->id, 'name' => 'Acme', 'is_archived' => false, 'custom_fields' => ['Debtor number' => '00123']]], $result['clients']);
    }

    public function test_list_tasks_of_a_project(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $project = Project::factory()->forOrganization($data->organization)->create();
        Task::factory()->forOrganization($data->organization)->forProject($project)->create(['name' => 'Design']);
        Task::factory()->forOrganization($data->organization)->create(['name' => 'Other']);

        // Act
        $response = SolidtimeServer::actingAs($data->user, 'api')->tool(ListTasks::class, ['project_id' => $project->id]);

        // Assert
        $response->assertOk();
        $this->assertSame(['Design'], array_column($this->structured($response)['tasks'], 'name'));
    }

    public function test_timer_can_be_started_shown_and_stopped(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->isPublic()->billable()->create(['name' => 'Website']);

        // Act
        $start = SolidtimeServer::actingAs($data->user, 'api')->tool(StartTimer::class, [
            'description' => 'Building the MCP server',
            'project_id' => $project->id,
        ]);
        $active = SolidtimeServer::actingAs($data->user, 'api')->tool(GetActiveTimer::class);
        $this->travel(30)->minutes();
        $stop = SolidtimeServer::actingAs($data->user, 'api')->tool(StopTimer::class);

        // Assert
        $start->assertOk();
        $started = $this->structured($start)['time_entry'];
        $this->assertTrue($started['running']);
        $this->assertTrue($started['billable']);
        $this->assertSame('Website', $started['project']['name']);
        $this->assertSame($started['id'], $this->structured($active)['time_entry']['id']);
        $stop->assertOk();
        $stopped = $this->structured($stop)['time_entry'];
        $this->assertFalse($stopped['running']);
        $this->assertEquals(0.5, $stopped['duration_hours']);
        $this->assertNotNull(TimeEntry::query()->findOrFail($started['id'])->end);
    }

    public function test_stop_timer_needs_a_project_and_description(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->isPublic()->billable()->create();
        SolidtimeServer::actingAs($data->user, 'api')->tool(StartTimer::class)->assertOk();
        $this->travel(30)->minutes();

        // Act
        $refused = SolidtimeServer::actingAs($data->user, 'api')->tool(StopTimer::class);
        $stop = SolidtimeServer::actingAs($data->user, 'api')->tool(StopTimer::class, [
            'project_id' => $project->id,
            'description' => 'Meeting',
        ]);

        // Assert
        $refused->assertHasErrors();
        $stop->assertOk();
        $timeEntry = TimeEntry::query()->sole();
        $this->assertNotNull($timeEntry->end);
        $this->assertSame($project->id, $timeEntry->project_id);
        $this->assertSame('Meeting', $timeEntry->description);
        $this->assertTrue($timeEntry->billable);
    }

    public function test_stop_timer_fails_if_no_timer_is_running(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);

        // Act
        $response = SolidtimeServer::actingAs($data->user, 'api')->tool(StopTimer::class);

        // Assert
        $response->assertHasErrors(['No timer is running.']);
    }

    public function test_time_entry_can_be_created_updated_listed_and_deleted(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $data->user->timezone = 'Europe/Amsterdam';
        $data->user->save();

        // Act: create with local time and duration
        $create = SolidtimeServer::actingAs($data->user, 'api')->tool(CreateTimeEntry::class, [
            'start' => '2026-03-02T09:00',
            'duration_minutes' => 90,
            'description' => 'Meeting',
        ]);
        $create->assertOk();
        $id = $this->structured($create)['time_entry']['id'];
        $timeEntry = TimeEntry::query()->findOrFail($id);
        $this->assertSame('2026-03-02 08:00:00', $timeEntry->start->toDateTimeString());
        $this->assertSame('2026-03-02 09:30:00', $timeEntry->end?->toDateTimeString());

        $update = SolidtimeServer::actingAs($data->user, 'api')->tool(UpdateTimeEntry::class, [
            'time_entry_id' => $id,
            'description' => 'Sprint planning',
        ]);
        $update->assertOk();
        $this->assertSame('Sprint planning', $timeEntry->refresh()->description);
        $this->assertSame('2026-03-02 09:30:00', $timeEntry->end?->toDateTimeString());

        $list = SolidtimeServer::actingAs($data->user, 'api')->tool(ListTimeEntries::class, [
            'start' => '2026-03-02',
            'end' => '2026-03-02',
        ]);
        $list->assertOk();
        $listed = $this->structured($list);
        $this->assertSame(1, $listed['count']);
        $this->assertEquals(1.5, $listed['total_hours']);
        $this->assertSame('2026-03-02T09:00:00+01:00', $listed['time_entries'][0]['start']);

        $delete = SolidtimeServer::actingAs($data->user, 'api')->tool(DeleteTimeEntry::class, ['time_entry_id' => $id]);
        $delete->assertOk();
        $this->assertNull(TimeEntry::query()->find($id));
    }

    public function test_employee_can_not_list_time_entries_of_all_members(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);

        // Act
        $response = SolidtimeServer::actingAs($data->user, 'api')->tool(ListTimeEntries::class, [
            'start' => '2026-03-01',
            'end' => '2026-03-31',
            'all_members' => true,
        ]);

        // Assert
        $response->assertHasErrors(['You do not have permission to do this.']);
    }

    public function test_employee_can_not_change_time_entries_of_others(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $otherUser = User::factory()->create();
        $otherMember = Member::factory()->forOrganization($data->organization)->forUser($otherUser)->role(Role::Employee)->create();
        $timeEntry = TimeEntry::factory()->forOrganization($data->organization)->forMember($otherMember)->create(['description' => 'Original']);

        // Act
        $update = SolidtimeServer::actingAs($data->user, 'api')->tool(UpdateTimeEntry::class, [
            'time_entry_id' => $timeEntry->id,
            'description' => 'Changed',
        ]);
        $delete = SolidtimeServer::actingAs($data->user, 'api')->tool(DeleteTimeEntry::class, ['time_entry_id' => $timeEntry->id]);

        // Assert
        $update->assertHasErrors();
        $delete->assertHasErrors();
        $this->assertSame('Original', $timeEntry->refresh()->description);
    }

    public function test_user_can_not_access_other_organizations(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $other = $this->createUserWithRole(Role::Owner);
        Project::factory()->forOrganization($other->organization)->create(['name' => 'Secret']);

        // Act
        $response = SolidtimeServer::actingAs($data->user, 'api')->tool(ListProjects::class, ['organization_id' => $other->organization->id]);

        // Assert
        $response->assertHasErrors();
        $response->assertDontSee('Secret');
    }

    public function test_time_report_groups_hours_by_client_and_project_with_names(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $client = Client::factory()->forOrganization($data->organization)->create(['name' => 'Acme']);
        $project = Project::factory()->forOrganization($data->organization)->forClient($client)->create(['name' => 'Website']);
        $start = Carbon::parse('2026-03-02 10:00:00', 'UTC');
        TimeEntry::factory()->forOrganization($data->organization)->forMember($data->member)->forProject($project)
            ->billable()->billableRate(10000)->startWithDuration($start, 7200)->create();
        TimeEntry::factory()->forOrganization($data->organization)->forMember($data->member)->startWithDuration($start->clone()->addHours(3), 1800)->create();

        // Act
        $response = SolidtimeServer::actingAs($data->user, 'api')->tool(TimeReport::class, [
            'start' => '2026-03-01',
            'end' => '2026-03-31',
            'group' => 'client',
            'sub_group' => 'project',
            'all_members' => true,
        ]);

        // Assert
        $response->assertOk();
        $result = $this->structured($response);
        $this->assertEquals(2.5, $result['total_hours']);
        $this->assertEquals(200.0, $result['total_amount']);
        $byName = array_column($result['groups'], null, 'name');
        $this->assertEquals(2.0, $byName['Acme']['hours']);
        $this->assertSame('Website', $byName['Acme']['groups'][0]['name']);
        $this->assertEquals(0.5, $byName['None']['hours']);
    }

    public function test_server_lists_all_tools(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);

        // Act
        $response = SolidtimeServer::actingAs($data->user, 'api')->tools();

        // Assert
        $items = (fn (): array => $this->items)->call($response);
        $this->assertSame([
            'list_organizations', 'list_projects', 'list_clients', 'list_tasks', 'list_tags', 'list_time_entries', 'time_report',
            'get_active_timer', 'start_timer', 'stop_timer', 'create_time_entry', 'update_time_entry', 'delete_time_entry',
            'create_project', 'update_project', 'delete_project', 'create_task', 'update_task', 'delete_task',
            'create_client', 'update_client', 'delete_client',
        ], array_column($items, 'name'));
    }
}
