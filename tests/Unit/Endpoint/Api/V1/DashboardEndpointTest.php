<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1;

use App\Enums\Role;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Models\Client;
use App\Models\Member;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Tag;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\UsesClass;

#[UsesClass(DashboardController::class)]
class DashboardEndpointTest extends ApiEndpointTestAbstract
{
    public function test_manager_gets_the_time_entries_of_a_period_with_their_value(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $data->organization->billable_rate = 5000;
        $data->organization->save();
        $client = Client::factory()->forOrganization($data->organization)->create(['name' => 'Klant X']);
        $project = Project::factory()->forOrganization($data->organization)->forClient($client)->create(['name' => 'Website', 'billable_rate' => 8000]);
        $tag = Tag::factory()->forOrganization($data->organization)->create(['name' => 'Development']);
        $colleague = Member::factory()->forOrganization($data->organization)->forUser(User::factory()->create(['name' => 'Anna']))->role(Role::Employee)->create();
        // Not billable: valued at the project rate, 1.5 hours x 80.00
        $internal = TimeEntry::factory()->forMember($colleague)->forProject($project)->notBillable()
            ->startWithDuration(Carbon::parse('2026-03-02 09:00:00'), 5400)->create(['tags' => [$tag->getKey()], 'description' => 'Bugfix']);
        // Billable: keeps the rate it was booked with, 1 hour x 95.00
        TimeEntry::factory()->forMember($colleague)->forProject($project)->billable()->billableRate(9500)
            ->startWithDuration(Carbon::parse('2026-03-03 09:00:00'), 3600)->create();
        // Without project: organization rate, 1 hour x 50.00
        TimeEntry::factory()->forMember($colleague)->notBillable()
            ->startWithDuration(Carbon::parse('2026-03-04 09:00:00'), 3600)->create();
        // Outside the period
        TimeEntry::factory()->forMember($colleague)->forProject($project)
            ->startWithDuration(Carbon::parse('2026-03-09 09:00:00'), 3600)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.dashboard.entries', [
            $data->organization->getKey(),
            'start' => '2026-03-02T00:00:00Z',
            'end' => '2026-03-09T00:00:00Z',
        ]));

        // Assert
        $response->assertOk();
        $response->assertJsonCount(3, 'data');
        $response->assertJsonPath('data.0', [
            'id' => $internal->getKey(),
            'start' => '2026-03-02T09:00:00Z',
            'end' => '2026-03-02T10:30:00Z',
            'duration' => 5400,
            'member_id' => $colleague->getKey(),
            'user_name' => 'Anna',
            'project_id' => $project->getKey(),
            'project_name' => 'Website',
            'project_color' => $project->color,
            'client_id' => $client->getKey(),
            'client_name' => 'Klant X',
            'tags' => ['Development'],
            'billable' => false,
            'description' => 'Bugfix',
            'value' => 12000,
        ]);
        $response->assertJsonPath('data.1.value', 9500);
        $response->assertJsonPath('data.2.value', 5000);
        $response->assertJsonPath('data.2.project_name', null);
    }

    public function test_the_rate_of_the_project_member_comes_before_the_project_rate(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $project = Project::factory()->forOrganization($data->organization)->create(['billable_rate' => 8000]);
        $member = Member::factory()->forOrganization($data->organization)->forUser(User::factory()->create())->create(['billable_rate' => 4000]);
        ProjectMember::factory()->forProject($project)->forMember($member)->create(['billable_rate' => 10000]);
        TimeEntry::factory()->forMember($member)->forProject($project)->notBillable()
            ->startWithDuration(Carbon::parse('2026-03-02 09:00:00'), 3600)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.dashboard.entries', [$data->organization->getKey(), 'project_id' => $project->getKey()]));

        // Assert
        $response->assertOk();
        $response->assertJsonPath('data.0.value', 10000);
    }

    public function test_employees_can_not_use_the_dashboards(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.dashboard.entries', [
            $data->organization->getKey(),
            'start' => '2026-03-02T00:00:00Z',
            'end' => '2026-03-09T00:00:00Z',
        ]));

        // Assert
        $response->assertForbidden();
    }

    public function test_a_period_is_required_and_limited_without_project(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        Passport::actingAs($data->user);

        // Act
        $missing = $this->getJson(route('api.v1.dashboard.entries', [$data->organization->getKey()]));
        $tooLong = $this->getJson(route('api.v1.dashboard.entries', [
            $data->organization->getKey(),
            'start' => '2025-01-01T00:00:00Z',
            'end' => '2026-03-01T00:00:00Z',
        ]));

        // Assert
        $missing->assertUnprocessable();
        $missing->assertJsonValidationErrors(['start', 'end']);
        $tooLong->assertUnprocessable();
        $tooLong->assertJsonValidationErrors(['end']);
    }

    public function test_the_budget_of_a_project_can_be_set_and_is_shown(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $project = Project::factory()->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.projects.update', [$data->organization->getKey(), $project->getKey()]), [
            'name' => $project->name,
            'color' => $project->color,
            'is_billable' => false,
            'client_id' => null,
            'budget' => 500000,
        ]);

        // Assert
        $response->assertOk();
        $response->assertJsonPath('data.budget', 500000);
        $this->assertSame(500000, $project->refresh()->budget);
    }
}
