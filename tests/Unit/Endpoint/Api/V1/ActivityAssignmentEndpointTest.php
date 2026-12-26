<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1;

use App\Enums\Role;
use App\Http\Controllers\Api\V1\ActivityAssignmentController;
use App\Models\Activity\Activity;
use App\Models\Activity\ActivityAssignment;
use App\Models\Activity\ActivityDevice;
use App\Models\Activity\ActivityLine;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\UsesClass;

#[UsesClass(ActivityAssignmentController::class)]
class ActivityAssignmentEndpointTest extends ApiEndpointTestAbstract
{
    private function createActivity(User $user, string $start = '2026-01-05 09:00:00', string $end = '2026-01-05 10:00:00'): Activity
    {
        $device = ActivityDevice::factory()->create(['user_id' => $user->getKey()]);

        return Activity::factory()->forDevice($device)->between(Carbon::parse($start, 'UTC'), Carbon::parse($end, 'UTC'))->create();
    }

    public function test_index_returns_only_own_assignments_of_the_organization_in_the_period(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $activity = $this->createActivity($data->user);
        ActivityAssignment::factory()->forActivity($activity)->forOrganization($data->organization)->create();
        // Another organization, another day and another user
        ActivityAssignment::factory()->forActivity($activity)->forOrganization(Organization::factory()->create())->create();
        ActivityAssignment::factory()->forActivity($this->createActivity($data->user, '2026-01-07 09:00:00', '2026-01-07 10:00:00'))->forOrganization($data->organization)->create();
        ActivityAssignment::factory()->forActivity($this->createActivity($data->owner))->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.activity-assignments.index', [
            $data->organization->getKey(),
            'start' => '2026-01-05T00:00:00Z',
            'end' => '2026-01-06T00:00:00Z',
        ]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertExactJson(['data' => [[
            'activity_id' => $activity->getKey(),
            'start' => null,
            'end' => null,
            'type' => 'not_work',
            'project_id' => null,
            'activity_line_id' => null,
        ]]]);
    }

    public function test_replace_stores_parts_and_removes_previous_assignments(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->isPublic()->create();
        $line = ActivityLine::factory()->forUser($data->user)->forProject($project)->create();
        $activity = $this->createActivity($data->user);
        $other = $this->createActivity($data->user);
        ActivityAssignment::factory()->forActivity($activity)->forOrganization($data->organization)->create();
        $kept = ActivityAssignment::factory()->forActivity($other)->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.activity-assignments.replace', [$data->organization->getKey()]), [
            'activity_ids' => [$activity->getKey()],
            'assignments' => [
                ['activity_id' => $activity->getKey(), 'start' => null, 'end' => '2026-01-05T09:20:00Z', 'type' => 'project', 'project_id' => $project->getKey(), 'activity_line_id' => $line->getKey()],
                ['activity_id' => $activity->getKey(), 'start' => '2026-01-05T09:20:00Z', 'end' => null, 'type' => 'project', 'project_id' => $project->getKey()],
            ],
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.assignments', 2);
        $this->assertDatabaseCount(ActivityAssignment::class, 3);
        $this->assertDatabaseHas(ActivityAssignment::class, ['id' => $kept->getKey()]);
        $this->assertDatabaseHas(ActivityAssignment::class, [
            'activity_id' => $activity->getKey(),
            'user_id' => $data->user->getKey(),
            'start' => null,
            'end' => '2026-01-05 09:20:00',
            'activity_line_id' => $line->getKey(),
        ]);
    }

    public function test_replace_without_assignments_clears_them(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $activity = $this->createActivity($data->user);
        ActivityAssignment::factory()->forActivity($activity)->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.activity-assignments.replace', [$data->organization->getKey()]), [
            'activity_ids' => [$activity->getKey()],
            'assignments' => [],
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $this->assertDatabaseCount(ActivityAssignment::class, 0);
    }

    public function test_replace_rejects_activity_of_other_users(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $activity = $this->createActivity($data->owner);
        ActivityAssignment::factory()->forActivity($activity)->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.activity-assignments.replace', [$data->organization->getKey()]), [
            'activity_ids' => [$activity->getKey()],
            'assignments' => [],
        ]);

        // Assert
        $response->assertJsonValidationErrorFor('activity_ids');
        $this->assertDatabaseCount(ActivityAssignment::class, 1);
    }

    public function test_replace_rejects_projects_and_lines_the_user_can_not_use(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $activity = $this->createActivity($data->user);
        $public = Project::factory()->forOrganization($data->organization)->isPublic()->create();
        $private = Project::factory()->forOrganization($data->organization)->isPrivate()->create();
        $foreign = Project::factory()->forOrganization(Organization::factory()->create())->isPublic()->create();
        $foreignLine = ActivityLine::factory()->forUser($data->owner)->forProject($public)->create();
        Passport::actingAs($data->user);

        foreach ([
            ['type' => 'project', 'project_id' => $private->getKey()],
            ['type' => 'project', 'project_id' => $foreign->getKey()],
            ['type' => 'project', 'project_id' => $public->getKey(), 'activity_line_id' => $foreignLine->getKey()],
            ['type' => 'project'],
            ['type' => 'not_work', 'project_id' => $public->getKey()],
            ['type' => 'nonsense'],
            ['type' => 'not_work', 'start' => '2026-01-05T10:00:00Z', 'end' => '2026-01-05T09:00:00Z'],
            ['type' => 'not_work', 'start' => 'yesterday'],
        ] as $assignment) {
            // Act
            $response = $this->putJson(route('api.v1.activity-assignments.replace', [$data->organization->getKey()]), [
                'activity_ids' => [$activity->getKey()],
                'assignments' => [['activity_id' => $activity->getKey(), ...$assignment]],
            ]);

            // Assert
            $response->assertJsonValidationErrorFor('assignments');
        }
        $this->assertDatabaseCount(ActivityAssignment::class, 0);
    }

    public function test_endpoints_fail_without_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        $activity = $this->createActivity($data->user);
        Passport::actingAs($data->user);

        // Act & Assert
        $this->getJson(route('api.v1.activity-assignments.index', [$data->organization->getKey(), 'start' => '2026-01-05T00:00:00Z', 'end' => '2026-01-06T00:00:00Z']))->assertForbidden();
        $this->putJson(route('api.v1.activity-assignments.replace', [$data->organization->getKey()]), ['activity_ids' => [$activity->getKey()], 'assignments' => []])->assertForbidden();
    }
}
