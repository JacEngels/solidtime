<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1;

use App\Enums\ReportVisibility;
use App\Enums\TimeEntryAggregationType;
use App\Http\Controllers\Api\V1\ReportController;
use App\Models\Member;
use App\Models\Report;
use App\Models\User;
use App\Service\DeletionService;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\UsesClass;

#[UsesClass(ReportController::class)]
class ReportVisibilityEndpointTest extends ApiEndpointTestAbstract
{
    /**
     * Permissions of the employee role regarding reports and time entries
     *
     * @var array<string>
     */
    private const array EMPLOYEE_PERMISSIONS = [
        'time-entries:view:own',
        'reports:view:own',
        'reports:create:own',
        'reports:update:own',
        'reports:delete:own',
    ];

    /**
     * @var array<string>
     */
    private const array MANAGER_PERMISSIONS = [
        'projects:view:all',
        'time-entries:view:all',
        'reports:view',
        'reports:create',
        'reports:update',
        'reports:delete',
    ];

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function storePayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'name' => 'My hours',
            'is_public' => false,
            'properties' => [
                'group' => TimeEntryAggregationType::Project->value,
                'sub_group' => TimeEntryAggregationType::Task->value,
                'history_group' => TimeEntryAggregationType::Day->value,
                'start' => Carbon::now()->subDays(30)->toIso8601ZuluString(),
                'end' => Carbon::now()->toIso8601ZuluString(),
            ],
        ], $overrides);
    }

    public function test_store_endpoint_creates_organization_report_with_creator_per_default(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(self::MANAGER_PERMISSIONS);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.reports.store', [$data->organization->getKey()]), $this->storePayload());

        // Assert
        $response->assertStatus(201);
        $response->assertJsonPath('data.visibility', 'organization');
        $response->assertJsonPath('data.user_id', $data->user->getKey());
        $report = Report::query()->findOrFail($response->json('data.id'));
        $this->assertSame(ReportVisibility::Organization, $report->visibility);
        $this->assertSame($data->user->getKey(), $report->user_id);
    }

    public function test_store_endpoint_employee_can_create_private_report_which_is_limited_to_own_time_entries(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(self::EMPLOYEE_PERMISSIONS);
        $otherMember = Member::factory()->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.reports.store', [$data->organization->getKey()]), $this->storePayload([
            'visibility' => 'private',
            'properties' => [
                'member_ids' => [$otherMember->getKey()],
            ],
        ]));

        // Assert
        $response->assertStatus(201);
        $response->assertJsonPath('data.visibility', 'private');
        $response->assertJsonPath('data.properties.member_ids', [$data->member->getKey()]);
    }

    public function test_store_endpoint_employee_can_not_create_organization_report(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(self::EMPLOYEE_PERMISSIONS);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.reports.store', [$data->organization->getKey()]), $this->storePayload([
            'visibility' => 'organization',
        ]));

        // Assert
        $response->assertForbidden();
        $this->assertSame(0, Report::query()->count());
    }

    public function test_store_endpoint_fails_if_private_report_is_public(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(self::MANAGER_PERMISSIONS);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.reports.store', [$data->organization->getKey()]), $this->storePayload([
            'visibility' => 'private',
            'is_public' => true,
        ]));

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['is_public']);
    }

    public function test_index_endpoint_returns_organization_reports_and_only_own_private_reports(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(self::MANAGER_PERMISSIONS);
        $otherUser = User::factory()->create();
        $organizationReport = Report::factory()->forOrganization($data->organization)->createdBy($otherUser)->create();
        $ownPrivateReport = Report::factory()->forOrganization($data->organization)->createdBy($data->user)->visibilityPrivate()->create();
        Report::factory()->forOrganization($data->organization)->createdBy($otherUser)->visibilityPrivate()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.reports.index', [$data->organization->getKey()]));

        // Assert
        $response->assertStatus(200);
        $ids = collect($response->json('data'))->pluck('id')->sort()->values()->all();
        $this->assertSame(collect([$organizationReport->getKey(), $ownPrivateReport->getKey()])->sort()->values()->all(), $ids);
    }

    public function test_index_endpoint_returns_only_own_private_reports_for_employee(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(self::EMPLOYEE_PERMISSIONS);
        Report::factory()->forOrganization($data->organization)->create();
        $ownPrivateReport = Report::factory()->forOrganization($data->organization)->createdBy($data->user)->visibilityPrivate()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.reports.index', [$data->organization->getKey()]));

        // Assert
        $response->assertStatus(200);
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $ownPrivateReport->getKey());
    }

    public function test_show_endpoint_fails_for_private_report_of_other_user_even_with_organization_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(self::MANAGER_PERMISSIONS);
        $report = Report::factory()->forOrganization($data->organization)->createdBy(User::factory()->create())->visibilityPrivate()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.reports.show', [$data->organization->getKey(), $report->getKey()]));

        // Assert
        $response->assertForbidden();
    }

    public function test_show_endpoint_employee_can_view_own_private_report(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(self::EMPLOYEE_PERMISSIONS);
        $report = Report::factory()->forOrganization($data->organization)->createdBy($data->user)->visibilityPrivate()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.reports.show', [$data->organization->getKey(), $report->getKey()]));

        // Assert
        $response->assertStatus(200);
        $response->assertJsonPath('data.visibility', 'private');
    }

    public function test_update_endpoint_employee_can_not_make_own_report_visible_for_organization(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(self::EMPLOYEE_PERMISSIONS);
        $report = Report::factory()->forOrganization($data->organization)->createdBy($data->user)->visibilityPrivate()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.reports.update', [$data->organization->getKey(), $report->getKey()]), [
            'visibility' => 'organization',
        ]);

        // Assert
        $response->assertForbidden();
        $this->assertSame(ReportVisibility::Private, $report->refresh()->visibility);
    }

    public function test_update_endpoint_employee_can_rename_own_private_report(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(self::EMPLOYEE_PERMISSIONS);
        $report = Report::factory()->forOrganization($data->organization)->createdBy($data->user)->visibilityPrivate()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.reports.update', [$data->organization->getKey(), $report->getKey()]), [
            'name' => 'Renamed',
        ]);

        // Assert
        $response->assertStatus(200);
        $this->assertSame('Renamed', $report->refresh()->name);
    }

    public function test_update_endpoint_creator_can_make_organization_report_private_which_removes_public_link(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(self::MANAGER_PERMISSIONS);
        $report = Report::factory()->forOrganization($data->organization)->createdBy($data->user)->public()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.reports.update', [$data->organization->getKey(), $report->getKey()]), [
            'visibility' => 'private',
            'is_public' => false,
        ]);

        // Assert
        $response->assertStatus(200);
        $report->refresh();
        $this->assertSame(ReportVisibility::Private, $report->visibility);
        $this->assertFalse($report->is_public);
        $this->assertNull($report->share_secret);
    }

    public function test_update_endpoint_fails_to_make_public_report_private_without_removing_public_link(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(self::MANAGER_PERMISSIONS);
        $report = Report::factory()->forOrganization($data->organization)->createdBy($data->user)->public()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.reports.update', [$data->organization->getKey(), $report->getKey()]), [
            'visibility' => 'private',
        ]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['is_public']);
    }

    public function test_update_endpoint_can_not_make_report_of_other_user_private(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(self::MANAGER_PERMISSIONS);
        $report = Report::factory()->forOrganization($data->organization)->createdBy(User::factory()->create())->private()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.reports.update', [$data->organization->getKey(), $report->getKey()]), [
            'visibility' => 'private',
        ]);

        // Assert
        $response->assertForbidden();
    }

    public function test_destroy_endpoint_employee_can_delete_own_private_report_but_not_organization_report(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(self::EMPLOYEE_PERMISSIONS);
        $ownReport = Report::factory()->forOrganization($data->organization)->createdBy($data->user)->visibilityPrivate()->create();
        $organizationReport = Report::factory()->forOrganization($data->organization)->createdBy($data->user)->create();
        Passport::actingAs($data->user);

        // Act
        $responseOwn = $this->deleteJson(route('api.v1.reports.destroy', [$data->organization->getKey(), $ownReport->getKey()]));
        $responseOrganization = $this->deleteJson(route('api.v1.reports.destroy', [$data->organization->getKey(), $organizationReport->getKey()]));

        // Assert
        $responseOwn->assertStatus(204);
        $responseOrganization->assertForbidden();
        $this->assertDatabaseMissing(Report::class, ['id' => $ownReport->getKey()]);
        $this->assertDatabaseHas(Report::class, ['id' => $organizationReport->getKey()]);
    }

    public function test_deleting_user_deletes_their_private_reports_but_keeps_organization_reports(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(self::EMPLOYEE_PERMISSIONS);
        $privateReport = Report::factory()->forOrganization($data->organization)->createdBy($data->user)->visibilityPrivate()->create();
        $organizationReport = Report::factory()->forOrganization($data->organization)->createdBy($data->user)->create();

        // Act
        app(DeletionService::class)->deleteUser($data->user);

        // Assert
        $this->assertDatabaseMissing(Report::class, ['id' => $privateReport->getKey()]);
        $this->assertDatabaseHas(Report::class, ['id' => $organizationReport->getKey(), 'user_id' => null]);
    }
}
