<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1;

use App\Enums\Role;
use App\Http\Controllers\Api\V1\ActivityLineController;
use App\Models\Activity\ActivityLine;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\TimeEntry;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\UsesClass;

#[UsesClass(ActivityLineController::class)]
class ActivityLineEndpointTest extends ApiEndpointTestAbstract
{
    private function createTimeEntry(Organization $organization, Member $member): TimeEntry
    {
        return TimeEntry::factory()->forOrganization($organization)->forMember($member)->create();
    }

    public function test_index_returns_only_own_lines_of_the_day(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->isPublic()->create();
        $second = ActivityLine::factory()->forUser($data->user)->forProject($project)->create(['date' => '2026-01-05']);
        $default = ActivityLine::factory()->forUser($data->user)->forProject($project)->create(['date' => '2026-01-05', 'is_default' => true]);
        ActivityLine::factory()->forUser($data->user)->forProject($project)->create(['date' => '2026-01-06']);
        ActivityLine::factory()->forUser($data->owner)->forProject($project)->create(['date' => '2026-01-05']);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.activity-lines.index', [$data->organization->getKey(), 'date' => '2026-01-05']));

        // Assert
        $this->assertResponseCode($response, 200);
        $this->assertSame([$default->getKey(), $second->getKey()], $response->json('data.*.id'));
        $response->assertJsonPath('data.0.date', '2026-01-05');
        $response->assertJsonPath('data.0.time_entry_ids', []);
    }

    public function test_store_updates_the_existing_default_line_but_adds_other_lines(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->isPublic()->create();
        Passport::actingAs($data->user);
        $store = fn (bool $isDefault, string $description) => $this->postJson(route('api.v1.activity-lines.store', [$data->organization->getKey()]), [
            'project_id' => $project->getKey(),
            'date' => '2026-01-05',
            'is_default' => $isDefault,
            'description' => $description,
            'entry_mode' => 'blocks',
        ]);

        // Act
        $first = $store(true, 'Homepage');
        $again = $store(true, 'Homepage and menu');
        $store(false, 'Meeting')->assertCreated();
        $store(false, 'Support')->assertCreated();

        // Assert
        $first->assertCreated();
        $this->assertResponseCode($again, 200);
        $this->assertSame($first->json('data.id'), $again->json('data.id'));
        $again->assertJsonPath('data.description', 'Homepage and menu');
        $again->assertJsonPath('data.entry_mode', 'blocks');
        $this->assertDatabaseCount(ActivityLine::class, 3);
    }

    public function test_store_fails_for_a_project_the_user_can_not_see(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->isPrivate()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.activity-lines.store', [$data->organization->getKey()]), [
            'project_id' => $project->getKey(),
            'date' => '2026-01-05',
            'is_default' => true,
        ]);

        // Assert
        $response->assertJsonValidationErrorFor('project_id');
    }

    public function test_update_links_time_entries_and_keeps_fields_that_are_not_sent(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->isPublic()->create();
        $line = ActivityLine::factory()->forUser($data->user)->forProject($project)->create(['description' => 'Homepage']);
        $other = ActivityLine::factory()->forUser($data->user)->forProject($project)->create();
        $timeEntry = $this->createTimeEntry($data->organization, $data->member);
        $other->timeEntries()->attach($timeEntry->getKey());
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.activity-lines.update', [$data->organization->getKey(), $line->getKey()]), [
            'logged_seconds' => 3600,
            'time_entry_ids' => [$timeEntry->getKey()],
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.description', 'Homepage');
        $response->assertJsonPath('data.logged_seconds', 3600);
        $response->assertJsonPath('data.time_entry_ids', [$timeEntry->getKey()]);
        $this->assertSame(0, $other->timeEntries()->count());

        // A deleted time entry is no longer linked
        $timeEntry->delete();
        $this->getJson(route('api.v1.activity-lines.index', [$data->organization->getKey(), 'date' => $line->date]))
            ->assertJsonPath('data.0.time_entry_ids', []);
    }

    public function test_update_rejects_time_entries_of_other_members(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->isPublic()->create();
        $line = ActivityLine::factory()->forUser($data->user)->forProject($project)->create();
        $timeEntry = $this->createTimeEntry($data->organization, $data->ownerMember);
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.activity-lines.update', [$data->organization->getKey(), $line->getKey()]), [
            'time_entry_ids' => [$timeEntry->getKey()],
        ]);

        // Assert
        $response->assertJsonValidationErrorFor('time_entry_ids.0');
    }

    public function test_lines_of_other_users_are_not_found(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->isPublic()->create();
        $line = ActivityLine::factory()->forUser($data->user)->forProject($project)->create();
        Passport::actingAs($data->owner);

        // Act & Assert
        $this->putJson(route('api.v1.activity-lines.update', [$data->organization->getKey(), $line->getKey()]), ['description' => 'x'])->assertNotFound();
        $this->deleteJson(route('api.v1.activity-lines.destroy', [$data->organization->getKey(), $line->getKey()]))->assertNotFound();
        $this->assertDatabaseCount(ActivityLine::class, 1);
    }

    public function test_destroy_deletes_the_line_and_keeps_its_time_entries(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->isPublic()->create();
        $line = ActivityLine::factory()->forUser($data->user)->forProject($project)->create();
        $timeEntry = $this->createTimeEntry($data->organization, $data->member);
        $line->timeEntries()->attach($timeEntry->getKey());
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.activity-lines.destroy', [$data->organization->getKey(), $line->getKey()]));

        // Assert
        $response->assertNoContent();
        $this->assertDatabaseCount(ActivityLine::class, 0);
        $this->assertDatabaseHas(TimeEntry::class, ['id' => $timeEntry->getKey()]);
    }

    public function test_prune_deletes_lines_older_than_the_retention(): void
    {
        // Arrange
        $old = ActivityLine::factory()->create(['date' => now()->subDays(200)->format('Y-m-d')]);
        $recent = ActivityLine::factory()->create(['date' => now()->subDays(2)->format('Y-m-d')]);

        // Act
        $this->artisan('activity:prune')->assertSuccessful();

        // Assert
        $this->assertDatabaseMissing(ActivityLine::class, ['id' => $old->getKey()]);
        $this->assertDatabaseHas(ActivityLine::class, ['id' => $recent->getKey()]);
    }

    public function test_endpoints_fail_without_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        Passport::actingAs($data->user);

        // Act & Assert
        $this->getJson(route('api.v1.activity-lines.index', [$data->organization->getKey(), 'date' => '2026-01-05']))->assertForbidden();
    }
}
