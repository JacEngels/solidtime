<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1;

use App\Enums\Role;
use App\Http\Controllers\Api\V1\MaintenanceTimerController;
use App\Models\Client;
use App\Models\Project;
use App\Models\TimeEntry;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\UsesClass;

#[UsesClass(MaintenanceTimerController::class)]
class MaintenanceTimerEndpointTest extends ApiEndpointTestAbstract
{
    public function test_employee_starts_a_timer_and_the_project_is_created(): void
    {
        // Arrange
        Carbon::setTestNow('2026-03-02 10:15:30');
        $data = $this->createUserWithRole(Role::Employee);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.maintenance-timer.start', [$data->organization->getKey()]), [
            'domain' => 'WWW.Example.com',
        ]);

        // Assert
        $response->assertCreated();
        $response->assertJsonPath('project.name', 'Onderhoud: example.com');
        $response->assertJsonPath('data.start', '2026-03-02T10:15:30Z');
        $response->assertJsonPath('data.end', null);
        $response->assertJsonPath('data.description', 'Onderhoud');
        $this->assertSame($data->member->getKey(), TimeEntry::query()->sole()->member_id);
        $project = Project::query()->where('name', 'Onderhoud: example.com')->sole();
        $this->assertTrue($project->is_public);
        $this->assertFalse($project->is_billable);
        $this->assertNull($project->client_id);
        $this->assertSame($project->getKey(), $response->json('data.project_id'));
    }

    public function test_an_existing_project_is_reused_also_with_a_client(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $client = Client::factory()->forOrganization($data->organization)->create();
        $project = Project::factory()->forOrganization($data->organization)->forClient($client)->create([
            'name' => 'Onderhoud: example.com',
            'is_billable' => true,
        ]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.maintenance-timer.start', [$data->organization->getKey()]), [
            'domain' => 'example.com',
        ]);

        // Assert
        $response->assertCreated();
        $response->assertJsonPath('data.project_id', $project->getKey());
        $this->assertSame($client->getKey(), TimeEntry::query()->sole()->client_id);
        $this->assertSame(1, Project::query()->where('name', 'Onderhoud: example.com')->count());
    }

    public function test_a_running_timer_is_only_stopped_when_asked(): void
    {
        // Arrange
        Carbon::setTestNow('2026-03-02 10:00:00');
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $running = TimeEntry::factory()->forMember($data->member)->forProject($project)->active()->create(['start' => '2026-03-02 09:00:00']);
        Passport::actingAs($data->user);
        $url = route('api.v1.maintenance-timer.start', [$data->organization->getKey()]);

        // Act
        $refused = $this->postJson($url, ['domain' => 'example.com']);
        $switched = $this->postJson($url, ['domain' => 'example.com', 'stop_running' => true]);

        // Assert
        $refused->assertStatus(400);
        $refused->assertJsonPath('key', 'time_entry_still_running');
        $switched->assertCreated();
        $this->assertSame('2026-03-02 10:00:00', $running->refresh()->end?->format('Y-m-d H:i:s'));
        $this->assertSame(1, TimeEntry::query()->whereNull('end')->count());
    }

    public function test_a_running_timer_without_project_or_description_is_not_stopped(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $running = TimeEntry::factory()->forMember($data->member)->active()->create(['description' => '']);
        Passport::actingAs($data->user);

        // Act
        $stopped = $this->postJson(route('api.v1.maintenance-timer.stop', [$data->organization->getKey()]));
        $switched = $this->postJson(route('api.v1.maintenance-timer.start', [$data->organization->getKey()]), [
            'domain' => 'example.com',
            'stop_running' => true,
        ]);

        // Assert
        foreach ([$stopped, $switched] as $response) {
            $response->assertStatus(400);
            $response->assertJsonPath('key', 'time_entry_incomplete');
        }
        $this->assertNull($running->refresh()->end);
        $this->assertSame(1, TimeEntry::query()->count());
    }

    public function test_the_domain_must_be_a_domain_name(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        Passport::actingAs($data->user);
        $url = route('api.v1.maintenance-timer.start', [$data->organization->getKey()]);

        // Act
        $responses = [
            $this->postJson($url, ['domain' => 'localhost']),
            $this->postJson($url, ['domain' => 'https://example.com/path']),
            $this->postJson($url, ['domain' => '10.0.0.1']),
        ];

        // Assert
        foreach ($responses as $response) {
            $response->assertStatus(422);
            $response->assertJsonValidationErrors(['domain']);
        }
        $this->assertSame(0, Project::query()->where('name', 'like', 'Onderhoud:%')->count());
    }

    public function test_members_of_other_organizations_can_not_start_a_timer(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $other = $this->createUserWithRole(Role::Employee);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.maintenance-timer.start', [$other->organization->getKey()]), [
            'domain' => 'example.com',
        ]);

        // Assert
        $response->assertForbidden();
        $this->assertSame(0, TimeEntry::query()->count());
    }

    public function test_the_running_timer_is_shown_with_its_project_and_can_be_stopped(): void
    {
        // Arrange
        Carbon::setTestNow('2026-03-02 10:00:00');
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->create(['name' => 'Onderhoud: example.com', 'is_public' => false]);
        $running = TimeEntry::factory()->forMember($data->member)->forProject($project)->active()->create(['start' => '2026-03-02 09:00:00']);
        Passport::actingAs($data->user);

        // Act
        $shown = $this->getJson(route('api.v1.maintenance-timer.show', [$data->organization->getKey()]));
        $stopped = $this->postJson(route('api.v1.maintenance-timer.stop', [$data->organization->getKey()]));
        $empty = $this->getJson(route('api.v1.maintenance-timer.show', [$data->organization->getKey()]));

        // Assert
        $shown->assertOk();
        $shown->assertJsonPath('data.id', $running->getKey());
        $shown->assertJsonPath('project.name', 'Onderhoud: example.com');
        $stopped->assertOk();
        $this->assertSame('2026-03-02 10:00:00', $running->refresh()->end?->toDateTimeString());
        $empty->assertOk();
        $empty->assertJsonPath('data', null);
        $empty->assertJsonPath('project', null);
    }

    public function test_members_of_other_organizations_can_not_see_or_stop_a_timer(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $other = $this->createUserWithRole(Role::Employee);
        Passport::actingAs($data->user);

        // Act
        $shown = $this->getJson(route('api.v1.maintenance-timer.show', [$other->organization->getKey()]));
        $stopped = $this->postJson(route('api.v1.maintenance-timer.stop', [$other->organization->getKey()]));

        // Assert
        $shown->assertForbidden();
        $stopped->assertForbidden();
    }
}
