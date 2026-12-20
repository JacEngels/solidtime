<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1;

use App\Enums\Role;
use App\Http\Controllers\Api\V1\ActivityRuleController;
use App\Models\Activity\ActivityRule;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\UsesClass;

#[UsesClass(ActivityRuleController::class)]
class ActivityRuleEndpointTest extends ApiEndpointTestAbstract
{
    public function test_index_returns_only_own_rules_of_the_organization_by_priority(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $low = ActivityRule::factory()->forUser($data->user)->forOrganization($data->organization)->create(['priority' => 0]);
        $high = ActivityRule::factory()->forUser($data->user)->forOrganization($data->organization)->create(['priority' => 10]);
        // Rule of the owner in the same organization and own rule in another organization
        ActivityRule::factory()->forUser($data->owner)->forOrganization($data->organization)->create();
        ActivityRule::factory()->forUser($data->user)->forOrganization(Organization::factory()->create())->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.activity-rules.index', [$data->organization->getKey()]));

        // Assert
        $response->assertOk();
        $this->assertSame([$high->getKey(), $low->getKey()], $response->json('data.*.id'));
    }

    public function test_admin_does_not_see_rules_of_employees(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        ActivityRule::factory()->forUser($data->user)->forOrganization($data->organization)->create();
        Passport::actingAs($data->owner);

        // Act
        $response = $this->getJson(route('api.v1.activity-rules.index', [$data->organization->getKey()]));

        // Assert
        $response->assertOk();
        $response->assertJsonCount(0, 'data');
    }

    public function test_store_creates_rule_with_defaults(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->isPublic()->create();
        $task = Task::factory()->forProject($project)->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.activity-rules.store', [$data->organization->getKey()]), [
            'project_id' => $project->getKey(),
            'task_id' => $task->getKey(),
            'description' => '  Development  ',
            'app_pattern' => 'Code',
            'title_pattern' => 'solidtime',
        ]);

        // Assert
        $response->assertCreated();
        $response->assertJsonPath('data.project_id', $project->getKey());
        $response->assertJsonPath('data.task_id', $task->getKey());
        $response->assertJsonPath('data.description', 'Development');
        $response->assertJsonPath('data.billable', null);
        $response->assertJsonPath('data.app_match', 'equals');
        $response->assertJsonPath('data.title_match', 'contains');
        $response->assertJsonPath('data.url_pattern', null);
        $response->assertJsonPath('data.merge_gap_minutes', 5);
        $response->assertJsonPath('data.min_duration_minutes', 5);
        $rule = ActivityRule::query()->findOrFail($response->json('data.id'));
        $this->assertSame($data->user->getKey(), $rule->user_id);
        $this->assertSame($data->organization->getKey(), $rule->organization_id);
    }

    public function test_store_requires_at_least_one_pattern(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.activity-rules.store', [$data->organization->getKey()]), [
            'description' => 'Nothing to match',
            'app_match' => 'regex',
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['app_pattern', 'app_match']);
    }

    public function test_store_rejects_private_project_the_employee_is_not_a_member_of(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $privateProject = Project::factory()->forOrganization($data->organization)->create();
        $otherProject = Project::factory()->forOrganization(Organization::factory()->create())->isPublic()->create();
        Passport::actingAs($data->user);

        // Act
        $responsePrivate = $this->postJson(route('api.v1.activity-rules.store', [$data->organization->getKey()]), [
            'project_id' => $privateProject->getKey(),
            'app_pattern' => 'Code',
        ]);
        $responseOther = $this->postJson(route('api.v1.activity-rules.store', [$data->organization->getKey()]), [
            'project_id' => $otherProject->getKey(),
            'app_pattern' => 'Code',
        ]);

        // Assert
        $responsePrivate->assertJsonValidationErrors(['project_id']);
        $responseOther->assertJsonValidationErrors(['project_id']);
    }

    public function test_store_rejects_task_of_another_project(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->isPublic()->create();
        $otherProject = Project::factory()->forOrganization($data->organization)->isPublic()->create();
        $task = Task::factory()->forProject($otherProject)->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.activity-rules.store', [$data->organization->getKey()]), [
            'project_id' => $project->getKey(),
            'task_id' => $task->getKey(),
            'app_pattern' => 'Code',
        ]);

        // Assert
        $response->assertJsonValidationErrors(['task_id']);
    }

    public function test_store_is_forbidden_in_an_organization_the_user_is_not_a_member_of(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $otherOrganization = Organization::factory()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.activity-rules.store', [$otherOrganization->getKey()]), [
            'app_pattern' => 'Code',
        ]);

        // Assert
        $response->assertForbidden();
    }

    public function test_update_replaces_all_fields(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $rule = ActivityRule::factory()->forUser($data->user)->forOrganization($data->organization)->create([
            'description' => 'Old',
            'priority' => 5,
        ]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.activity-rules.update', [$data->organization->getKey(), $rule->getKey()]), [
            'url_pattern' => 'github.com/acme',
            'billable' => true,
        ]);

        // Assert
        $response->assertOk();
        $response->assertJsonPath('data.description', null);
        $response->assertJsonPath('data.app_pattern', null);
        $response->assertJsonPath('data.url_pattern', 'github.com/acme');
        $response->assertJsonPath('data.billable', true);
        $response->assertJsonPath('data.priority', 0);
    }

    public function test_update_and_destroy_of_rule_of_another_user_return_not_found(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $otherUser = User::factory()->create();
        Member::factory()->forUser($otherUser)->forOrganization($data->organization)->role(Role::Employee)->create();
        $rule = ActivityRule::factory()->forUser($otherUser)->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $updateResponse = $this->putJson(route('api.v1.activity-rules.update', [$data->organization->getKey(), $rule->getKey()]), [
            'app_pattern' => 'Code',
        ]);
        $destroyResponse = $this->deleteJson(route('api.v1.activity-rules.destroy', [$data->organization->getKey(), $rule->getKey()]));

        // Assert
        $updateResponse->assertNotFound();
        $destroyResponse->assertNotFound();
        $this->assertDatabaseHas(ActivityRule::class, ['id' => $rule->getKey()]);
    }

    public function test_destroy_deletes_own_rule(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $rule = ActivityRule::factory()->forUser($data->user)->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.activity-rules.destroy', [$data->organization->getKey(), $rule->getKey()]));

        // Assert
        $response->assertNoContent();
        $this->assertDatabaseMissing(ActivityRule::class, ['id' => $rule->getKey()]);
    }

    public function test_deleting_the_project_keeps_the_rule_without_project(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $rule = ActivityRule::factory()->forUser($data->user)->forProject($project)->create();

        // Act
        $project->delete();

        // Assert
        $this->assertNull($rule->fresh()?->project_id);
    }
}
