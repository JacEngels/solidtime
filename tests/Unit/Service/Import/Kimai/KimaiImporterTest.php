<?php

declare(strict_types=1);

namespace Tests\Unit\Service\Import\Kimai;

use App\Enums\CustomFieldEntityType;
use App\Enums\Role;
use App\Models\Client;
use App\Models\CustomField;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Tag;
use App\Models\TimeEntry;
use App\Models\User;
use App\Service\Import\Importers\ImportException;
use App\Service\Import\Kimai\KimaiImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;

#[CoversClass(KimaiImporter::class)]
class KimaiImporterTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    public static function snapshot(): array
    {
        return [
            'customers' => [
                [
                    'id' => 1, 'name' => 'Acme', 'visible' => true, 'currency' => 'EUR',
                    'fields' => ['number' => 'D-123', 'vatId' => 'NL001'],
                    'rates' => [
                        ['user' => null, 'rate' => 80.0, 'fixed' => false],
                        ['user' => 11, 'rate' => 90.0, 'fixed' => false],
                    ],
                ],
                [
                    'id' => 2, 'name' => 'Old Corp', 'visible' => false, 'currency' => 'EUR',
                    'fields' => [], 'rates' => [],
                ],
            ],
            'projects' => [
                [
                    'id' => 21, 'name' => 'Website', 'customer' => 1, 'visible' => true, 'color' => '#AA3300',
                    'budget' => 5000.0, 'time_budget' => 36000, 'budget_type' => null, 'has_teams' => false,
                    'rates' => [
                        ['user' => null, 'rate' => 100.0, 'fixed' => false],
                        ['user' => 10, 'rate' => 120.0, 'fixed' => false],
                    ],
                ],
                [
                    'id' => 22, 'name' => 'Onderhoud', 'customer' => 1, 'visible' => true, 'color' => null,
                    'budget' => 0.0, 'time_budget' => 0, 'budget_type' => null, 'has_teams' => false, 'rates' => [],
                ],
                [
                    'id' => 23, 'name' => 'Legacy', 'customer' => 2, 'visible' => true, 'color' => null,
                    'budget' => 0.0, 'time_budget' => 0, 'budget_type' => null, 'has_teams' => false, 'rates' => [],
                ],
            ],
            'activities' => [
                ['id' => 31, 'name' => 'Development', 'project' => null, 'visible' => true, 'rates' => []],
                ['id' => 32, 'name' => 'Support', 'project' => null, 'visible' => true, 'rates' => []],
            ],
            'users' => [
                ['id' => 10, 'username' => 'luke', 'alias' => 'Luke S', 'email' => 'Luke@example.com', 'timezone' => 'Europe/Amsterdam', 'hourly_rate' => 75.0],
                ['id' => 11, 'username' => 'jan', 'alias' => null, 'email' => 'jan@example.com', 'timezone' => null, 'hourly_rate' => null],
                ['id' => 12, 'username' => 'idle', 'alias' => null, 'email' => null, 'timezone' => null, 'hourly_rate' => null],
            ],
            'timesheets' => [
                [
                    'id' => 101, 'begin' => '2026-03-02T09:00:00+0100', 'end' => '2026-03-02T11:00:00+0100', 'duration' => 7200,
                    'description' => 'Homepage', 'tags' => ['€€€'], 'user' => 10, 'project' => 21, 'activity' => 31,
                    'hourly_rate' => 120.0, 'fixed_rate' => null, 'rate' => 240.0,
                ],
                [
                    'id' => 102, 'begin' => '2026-04-01T08:00:00+0200', 'end' => '2026-04-01T08:40:00+0200', 'duration' => 2700,
                    'description' => null, 'tags' => ['meeting'], 'user' => 11, 'project' => 22, 'activity' => 32,
                    'hourly_rate' => 90.0, 'fixed_rate' => null, 'rate' => 67.5,
                ],
                [
                    'id' => 103, 'begin' => '2026-04-02T08:00:00+0200', 'end' => null, 'duration' => 0,
                    'description' => '', 'tags' => [], 'user' => 11, 'project' => 23, 'activity' => 32,
                    'hourly_rate' => null, 'fixed_rate' => null, 'rate' => 0.0,
                ],
            ],
        ];
    }

    private function organization(): Organization
    {
        $organization = Organization::factory()->create(['currency' => 'EUR']);
        CustomField::factory()->create([
            'organization_id' => $organization->getKey(),
            'entity_type' => CustomFieldEntityType::Client,
            'key' => 'debtor_number',
            'name' => 'Debiteurnummer',
        ]);

        return $organization;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function import(Organization $organization, array $snapshot): KimaiImporter
    {
        $importer = new KimaiImporter;
        $importer->init($organization);
        $importer->setClientFieldMap(['number' => 'debtor_number']);
        $importer->importSnapshot($snapshot);

        return $importer;
    }

    public function test_imports_clients_projects_members_and_time_entries(): void
    {
        // Arrange
        $organization = $this->organization();

        // Act
        $importer = $this->import($organization, self::snapshot());

        // Assert
        $acme = Client::query()->where('name', 'Acme')->firstOrFail();
        $this->assertSame(['debtor_number' => 'D-123'], $acme->custom_fields);
        $this->assertNull($acme->archived_at);
        $oldCorp = Client::query()->where('name', 'Old Corp')->firstOrFail();
        $this->assertNotNull($oldCorp->archived_at);

        $website = Project::query()->where('name', 'Website')->firstOrFail();
        $this->assertSame($acme->getKey(), $website->client_id);
        $this->assertSame(10000, $website->billable_rate);
        $this->assertSame(500000, $website->budget);
        $this->assertSame(36000, $website->estimated_time);
        $this->assertSame('#aa3300', $website->color);
        $this->assertTrue($website->is_public);
        $this->assertFalse($website->is_billable);
        $this->assertNull($website->archived_at);
        $onderhoud = Project::query()->where('name', 'Onderhoud')->firstOrFail();
        $this->assertSame(8000, $onderhoud->billable_rate, 'falls back to the customer rate');
        $this->assertNull($onderhoud->budget);
        $legacy = Project::query()->where('name', 'Legacy')->firstOrFail();
        $this->assertNotNull($legacy->archived_at, 'projects of hidden customers are archived');

        $this->assertSame(2, User::query()->where('is_placeholder', true)->count(), 'users without time entries are skipped');
        $luke = User::query()->where('email', 'luke@example.com')->firstOrFail();
        $this->assertSame('Luke S', $luke->name);
        $this->assertSame('Europe/Amsterdam', $luke->timezone);
        $lukeMember = Member::query()->where('user_id', $luke->getKey())->firstOrFail();
        $this->assertSame(Role::Placeholder->value, $lukeMember->role);
        $this->assertSame(7500, $lukeMember->billable_rate);
        $jan = User::query()->where('email', 'jan@example.com')->firstOrFail();
        $janMember = Member::query()->where('user_id', $jan->getKey())->firstOrFail();
        $this->assertNull($janMember->billable_rate);

        $lukeWebsite = ProjectMember::query()->where('project_id', $website->getKey())->where('member_id', $lukeMember->getKey())->firstOrFail();
        $this->assertSame(12000, $lukeWebsite->billable_rate, 'project user rate');
        $janOnderhoud = ProjectMember::query()->where('project_id', $onderhoud->getKey())->where('member_id', $janMember->getKey())->firstOrFail();
        $this->assertSame(9000, $janOnderhoud->billable_rate, 'customer user rate');

        $this->assertSame(2, TimeEntry::query()->count(), 'running timesheets are skipped');
        $billable = TimeEntry::query()->where('member_id', $lukeMember->getKey())->firstOrFail();
        $this->assertTrue($billable->billable);
        $this->assertSame(12000, $billable->billable_rate);
        $this->assertSame('2026-03-02 08:00:00', $billable->start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-03-02 10:00:00', $billable->end?->format('Y-m-d H:i:s'));
        $this->assertSame('Homepage', $billable->description);
        $this->assertSame($acme->getKey(), $billable->client_id);
        $this->assertTrue($billable->is_imported);
        $this->assertSame(['Development'], Tag::query()->whereIn('id', $billable->tags)->pluck('name')->all());

        $other = TimeEntry::query()->where('member_id', $janMember->getKey())->firstOrFail();
        $this->assertFalse($other->billable);
        $this->assertNull($other->billable_rate);
        $this->assertSame('', $other->description);
        $this->assertSame('2026-04-01 06:45:00', $other->end?->format('Y-m-d H:i:s'), 'the Kimai duration is kept');
        $this->assertEqualsCanonicalizing(['Support', 'meeting'], Tag::query()->whereIn('id', $other->tags)->pluck('name')->all());
        $this->assertSame(0, Tag::query()->where('name', '€€€')->count());

        $this->assertSame(1, $importer->getRunningSkipped());
        $report = $importer->getReport();
        $this->assertSame(2, $report->clientsCreated);
        $this->assertSame(3, $report->projectsCreated);
        $this->assertSame(2, $report->timeEntriesCreated);
    }

    public function test_importing_again_creates_nothing(): void
    {
        // Arrange
        $organization = $this->organization();
        $this->import($organization, self::snapshot());

        // Act
        $importer = $this->import($organization, self::snapshot());

        // Assert
        $report = $importer->getReport();
        $this->assertSame(0, $report->clientsCreated);
        $this->assertSame(0, $report->projectsCreated);
        $this->assertSame(0, $report->usersCreated);
        $this->assertSame(0, $report->timeEntriesCreated);
        $this->assertSame(2, $report->timeEntriesSkipped);
        $this->assertSame(0, $importer->getClientsUpdated());
        $this->assertSame(0, $importer->getProjectsUpdated());
        $this->assertSame(2, TimeEntry::query()->count());
    }

    public function test_importing_again_updates_changed_rates(): void
    {
        // Arrange
        $organization = $this->organization();
        $this->import($organization, self::snapshot());
        $snapshot = self::snapshot();
        $snapshot['projects'][0]['rates'][0]['rate'] = 110.0;

        // Act
        $importer = $this->import($organization, $snapshot);

        // Assert
        $this->assertSame(1, $importer->getProjectsUpdated());
        $this->assertSame(11000, Project::query()->where('name', 'Website')->firstOrFail()->billable_rate);
    }

    public function test_uses_an_existing_member_with_the_same_email(): void
    {
        // Arrange
        $organization = $this->organization();
        $user = User::factory()->create(['email' => 'luke@example.com']);
        $member = Member::factory()->forOrganization($organization)->forUser($user)->role(Role::Employee)->create();

        // Act
        $this->import($organization, self::snapshot());

        // Assert
        $this->assertSame(1, TimeEntry::query()->where('member_id', $member->getKey())->count());
        $this->assertSame(Role::Employee->value, $member->refresh()->role);
    }

    public function test_fails_for_an_unknown_custom_field(): void
    {
        // Arrange
        $organization = Organization::factory()->create();
        $importer = new KimaiImporter;
        $importer->init($organization);
        $importer->setClientFieldMap(['number' => 'missing']);

        // Act & Assert
        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('no client custom field with key "missing"');
        $importer->importSnapshot(self::snapshot());
    }

    public function test_fails_for_a_user_with_time_entries_but_without_email(): void
    {
        // Arrange
        $organization = $this->organization();
        $snapshot = self::snapshot();
        $snapshot['users'][1]['email'] = null;

        // Act & Assert
        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('Kimai user "jan" has no email address');
        $this->import($organization, $snapshot);
    }

    public function test_warns_about_fixed_and_monthly_budgets(): void
    {
        // Arrange
        $organization = $this->organization();
        $snapshot = self::snapshot();
        $snapshot['projects'][0]['budget_type'] = 'month';
        $snapshot['projects'][1]['rates'] = [['user' => null, 'rate' => 500.0, 'fixed' => true]];

        // Act
        $importer = $this->import($organization, $snapshot);

        // Assert
        $warnings = implode("\n", $importer->getWarnings());
        $this->assertStringContainsString('Project "Website" has a monthly budget', $warnings);
        $this->assertStringContainsString('The rate of project "Onderhoud" is a fixed rate', $warnings);
        $this->assertSame(8000, Project::query()->where('name', 'Onderhoud')->firstOrFail()->billable_rate, 'a fixed project rate falls back to the customer rate');
    }
}
