<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1;

use App\Enums\CurrencyFormat;
use App\Enums\Role;
use App\Http\Controllers\Api\V1\TimeEntryController;
use App\Models\Client;
use App\Models\CustomField;
use App\Models\Member;
use App\Models\Project;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\User;
use App\Service\ReportExport\ClientTimeReportSpreadsheet;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PHPUnit\Framework\Attributes\UsesClass;

#[UsesClass(TimeEntryController::class)]
#[UsesClass(ClientTimeReportSpreadsheet::class)]
class TimeEntryClientExportEndpointTest extends ApiEndpointTestAbstract
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /**
     * @return array<string, mixed>
     */
    private function period(): array
    {
        return [
            'start' => Carbon::now()->startOfYear()->toIso8601ZuluString(),
            'end' => Carbon::now()->endOfYear()->toIso8601ZuluString(),
        ];
    }

    private function loadExport(): Spreadsheet
    {
        $files = Storage::disk('local')->files('exports');
        $this->assertCount(1, $files);
        $this->assertStringEndsWith('.xlsx', $files[0]);
        $tempFile = tempnam(sys_get_temp_dir(), 'client-export-test');
        file_put_contents($tempFile, Storage::disk('local')->get($files[0]));
        $spreadsheet = IOFactory::load($tempFile);
        unlink($tempFile);

        return $spreadsheet;
    }

    /**
     * Rows of a worksheet as label => [other columns], with calculated formulas
     *
     * @return array<string, array<int, mixed>>
     */
    private function rowsByLabel(Spreadsheet $spreadsheet, string $sheetTitle): array
    {
        $sheet = $spreadsheet->getSheetByName($sheetTitle);
        $this->assertNotNull($sheet, 'Sheet "'.$sheetTitle.'" not found');
        $rows = [];
        foreach ($sheet->toArray(null, true, false, false) as $row) {
            if ($row[0] === null || $row[0] === '') {
                continue;
            }
            $rows[trim((string) $row[0])] = array_slice($row, 1);
        }

        return $rows;
    }

    public function test_client_export_fails_if_user_has_no_permission_to_view_time_entries(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.time-entries.client-export', [
            $data->organization->getKey(),
            ...$this->period(),
        ]));

        // Assert
        $response->assertForbidden();
    }

    public function test_client_export_fails_if_user_has_only_access_to_own_time_entries_but_does_not_filter_for_this(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'time-entries:view:own',
        ]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.time-entries.client-export', [
            $data->organization->getKey(),
            ...$this->period(),
        ]));

        // Assert
        $response->assertForbidden();
    }

    public function test_client_export_requires_a_period(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'time-entries:view:all',
        ]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.time-entries.client-export', [
            $data->organization->getKey(),
        ]));

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['start', 'end']);
    }

    public function test_client_export_creates_a_worksheet_per_client_with_client_details_subtotals_and_amounts(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'time-entries:view:all',
        ]);
        $data->organization->currency = 'EUR';
        $data->organization->currency_format = CurrencyFormat::SymbolBeforeWithSpace;
        $data->organization->save();
        CustomField::factory()->forOrganization($data->organization)->withKey('debtor_number')->create([
            'name' => 'Debtor number',
        ]);
        $client = Client::factory()->forOrganization($data->organization)->create([
            'name' => 'Acme B.V.',
            'custom_fields' => ['debtor_number' => '00123'],
        ]);
        $otherClient = Client::factory()->forOrganization($data->organization)->create([
            'name' => 'Beta: [Test]',
        ]);
        $project = Project::factory()->forOrganization($data->organization)->forClient($client)->create(['name' => 'Website']);
        $task = Task::factory()->forOrganization($data->organization)->forProject($project)->create(['name' => 'Design']);
        $otherProject = Project::factory()->forOrganization($data->organization)->forClient($otherClient)->create(['name' => 'App']);
        $start = Carbon::now()->startOfYear()->addDays(2)->setTime(10, 0);
        // 1 h on the task and 0.5 h on the project without task, both 100.00/h
        TimeEntry::factory()->forOrganization($data->organization)->forMember($data->member)->forTask($task)
            ->billable()->billableRate(10000)->startWithDuration($start, 3600)->create();
        TimeEntry::factory()->forOrganization($data->organization)->forMember($data->member)->forProject($project)
            ->billable()->billableRate(10000)->startWithDuration($start->clone()->addHours(2), 1800)->create();
        // 0.25 h for the other client
        TimeEntry::factory()->forOrganization($data->organization)->forMember($data->member)->forProject($otherProject)
            ->startWithDuration($start->clone()->addHours(4), 900)->create();
        // 0.5 h without client
        TimeEntry::factory()->forOrganization($data->organization)->forMember($data->member)
            ->startWithDuration($start->clone()->addHours(5), 1800)->create();
        Passport::actingAs($data->user);
        $capturedOptions = $this->captureTemporaryUrlOptions();

        // Act
        $response = $this->getJson(route('api.v1.time-entries.client-export', [
            $data->organization->getKey(),
            ...$this->period(),
        ]));

        // Assert
        $this->assertResponseCode($response, 200);
        $this->assertStringStartsWith('https://storage.fake/exports/time-report-', $response->json('download_url'));
        $this->assertMatchesRegularExpression('/^attachment; filename="time-report-.+\.xlsx"$/', $capturedOptions()['ResponseContentDisposition'] ?? '');

        $spreadsheet = $this->loadExport();
        $this->assertSame(['Acme B.V.', 'Beta   Test', 'No client'], $spreadsheet->getSheetNames());

        $rows = $this->rowsByLabel($spreadsheet, 'Acme B.V.');
        $this->assertSame('Acme B.V.', $rows['Client'][0]);
        $this->assertSame('00123', $rows['Debtor number'][0]);
        $this->assertArrayHasKey('Period', $rows);
        $this->assertSame(['Hours', 'Rate', 'Amount'], array_slice($rows['Project / Task'], 0, 3));
        $this->assertArrayHasKey('Website', $rows);
        $this->assertEquals(1.0, $rows['Design'][0]);
        $this->assertEquals(100.0, $rows['Design'][1]);
        $this->assertEquals(100.0, $rows['Design'][2]);
        $this->assertEquals(0.5, $rows['No task'][0]);
        $this->assertEquals(50.0, $rows['No task'][2]);
        $this->assertEquals(1.5, $rows['Subtotal Website'][0]);
        $this->assertEquals(150.0, $rows['Subtotal Website'][2]);
        $this->assertEquals(1.5, $rows['Total'][0]);
        $this->assertEquals(150.0, $rows['Total'][2]);
        $amountFormat = $spreadsheet->getSheetByName('Acme B.V.')?->getStyle('D'.$this->rowNumberOf($spreadsheet, 'Acme B.V.', 'Total'))->getNumberFormat()->getFormatCode();
        $this->assertSame('"€ "#,##0.00', $amountFormat);

        $rows = $this->rowsByLabel($spreadsheet, 'Beta   Test');
        $this->assertSame('Beta: [Test]', $rows['Client'][0]);
        $this->assertEquals(0.25, $rows['Total'][0]);
        $this->assertEquals(0.0, $rows['Total'][2]);

        $rows = $this->rowsByLabel($spreadsheet, 'No client');
        $this->assertSame('No client', $rows['Client'][0]);
        $this->assertArrayHasKey('No project', $rows);
        $this->assertEquals(0.5, $rows['Total'][0]);
    }

    public function test_client_export_respects_the_client_filter(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'time-entries:view:all',
        ]);
        $client = Client::factory()->forOrganization($data->organization)->create(['name' => 'Acme']);
        $otherClient = Client::factory()->forOrganization($data->organization)->create(['name' => 'Other']);
        $project = Project::factory()->forOrganization($data->organization)->forClient($client)->create();
        $otherProject = Project::factory()->forOrganization($data->organization)->forClient($otherClient)->create();
        TimeEntry::factory()->forOrganization($data->organization)->forMember($data->member)->forProject($project)
            ->startWithDuration(Carbon::now()->startOfYear()->addDay(), 3600)->create();
        TimeEntry::factory()->forOrganization($data->organization)->forMember($data->member)->forProject($otherProject)
            ->startWithDuration(Carbon::now()->startOfYear()->addDay(), 3600)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.time-entries.client-export', [
            $data->organization->getKey(),
            ...$this->period(),
            'client_ids' => [$client->getKey()],
        ]));

        // Assert
        $this->assertResponseCode($response, 200);
        $this->assertSame(['Acme'], $this->loadExport()->getSheetNames());
    }

    public function test_client_export_without_time_entries_creates_an_empty_report(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'time-entries:view:all',
        ]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.time-entries.client-export', [
            $data->organization->getKey(),
            ...$this->period(),
        ]));

        // Assert
        $this->assertResponseCode($response, 200);
        $spreadsheet = $this->loadExport();
        $this->assertSame(['Time report'], $spreadsheet->getSheetNames());
        $rows = $this->rowsByLabel($spreadsheet, 'Time report');
        $this->assertArrayHasKey('No time entries in this period', $rows);
        $this->assertEquals(0, $rows['Total'][0]);
    }

    public function test_client_export_as_employee_without_billable_rates_contains_only_own_hours_and_no_amounts(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee, false);
        $client = Client::factory()->forOrganization($data->organization)->create(['name' => 'Acme']);
        $project = Project::factory()->forOrganization($data->organization)->forClient($client)->create(['name' => 'Website']);
        $otherUser = User::factory()->create();
        $otherMember = Member::factory()->forOrganization($data->organization)->forUser($otherUser)->role(Role::Employee)->create();
        TimeEntry::factory()->forOrganization($data->organization)->forMember($data->member)->forProject($project)
            ->billableRate(10000)->startWithDuration(Carbon::now()->startOfYear()->addDay(), 3600)->create();
        TimeEntry::factory()->forOrganization($data->organization)->forMember($otherMember)->forProject($project)
            ->billableRate(10000)->startWithDuration(Carbon::now()->startOfYear()->addDay(), 7200)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.time-entries.client-export', [
            $data->organization->getKey(),
            ...$this->period(),
            'member_id' => $data->member->getKey(),
        ]));

        // Assert
        $this->assertResponseCode($response, 200);
        $spreadsheet = $this->loadExport();
        $rows = $this->rowsByLabel($spreadsheet, 'Acme');
        $this->assertSame('Hours', $rows['Project / Task'][0]);
        $this->assertSame('B', $spreadsheet->getSheetByName('Acme')?->getHighestDataColumn());
        $this->assertEquals(1.0, $rows['Total'][0]);
    }

    public function test_client_export_as_employee_with_billable_rates_contains_amounts(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee, true);
        $client = Client::factory()->forOrganization($data->organization)->create(['name' => 'Acme']);
        $project = Project::factory()->forOrganization($data->organization)->forClient($client)->create();
        TimeEntry::factory()->forOrganization($data->organization)->forMember($data->member)->forProject($project)
            ->billable()->billableRate(5000)->startWithDuration(Carbon::now()->startOfYear()->addDay(), 7200)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.time-entries.client-export', [
            $data->organization->getKey(),
            ...$this->period(),
            'member_id' => $data->member->getKey(),
        ]));

        // Assert
        $this->assertResponseCode($response, 200);
        $rows = $this->rowsByLabel($this->loadExport(), 'Acme');
        $this->assertEquals(2.0, $rows['Total'][0]);
        $this->assertEquals(100.0, $rows['Total'][2]);
    }

    public function test_client_export_creates_unique_worksheet_titles_for_long_client_names(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'time-entries:view:all',
        ]);
        $longName = str_repeat('Very long client name ', 3);
        foreach (['A', 'B'] as $suffix) {
            $client = Client::factory()->forOrganization($data->organization)->create(['name' => $longName.$suffix]);
            $project = Project::factory()->forOrganization($data->organization)->forClient($client)->create();
            TimeEntry::factory()->forOrganization($data->organization)->forMember($data->member)->forProject($project)
                ->startWithDuration(Carbon::now()->startOfYear()->addDay(), 3600)->create();
        }
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.time-entries.client-export', [
            $data->organization->getKey(),
            ...$this->period(),
        ]));

        // Assert
        $this->assertResponseCode($response, 200);
        $titles = $this->loadExport()->getSheetNames();
        $this->assertCount(2, $titles);
        $this->assertSame('Very long client name Very long', $titles[0]);
        $this->assertSame('Very long client name Very  (2)', $titles[1]);
    }

    private function rowNumberOf(Spreadsheet $spreadsheet, string $sheetTitle, string $label): int
    {
        $sheet = $spreadsheet->getSheetByName($sheetTitle);
        $this->assertNotNull($sheet);
        foreach ($sheet->getRowIterator() as $row) {
            if (trim((string) $sheet->getCell('A'.$row->getRowIndex())->getValue()) === $label) {
                return $row->getRowIndex();
            }
        }
        $this->fail('Row "'.$label.'" not found');
    }
}
