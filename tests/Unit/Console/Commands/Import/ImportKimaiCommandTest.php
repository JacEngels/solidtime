<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Commands\Import;

use App\Console\Commands\Import\ImportKimaiCommand;
use App\Models\Organization;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Models\User;
use App\Service\Import\Kimai\KimaiClient;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCaseWithDatabase;

#[CoversClass(ImportKimaiCommand::class)]
#[CoversClass(KimaiClient::class)]
class ImportKimaiCommandTest extends TestCaseWithDatabase
{
    private function fakeKimai(): void
    {
        $timesheets = [
            [
                'id' => 101, 'begin' => '2026-03-02T09:00:00+0100', 'end' => '2026-03-02T11:00:00+0100', 'duration' => 7200,
                'description' => 'Homepage', 'tags' => ['€€€'], 'rate' => 240.0, 'hourlyRate' => 120.0, 'fixedRate' => null,
                'user' => ['id' => 10, 'username' => 'luke'],
                'project' => ['id' => 21, 'name' => 'Website', 'customer' => ['id' => 1, 'name' => 'Acme']],
                'activity' => ['id' => 31, 'name' => 'Development'],
            ],
            [
                'id' => 102, 'begin' => '2026-04-01T08:00:00+0200', 'end' => '2026-04-01T09:00:00+0200', 'duration' => 3600,
                'description' => 'Call', 'tags' => [], 'rate' => 100.0, 'hourlyRate' => 100.0, 'fixedRate' => null,
                'user' => ['id' => 10, 'username' => 'luke'],
                'project' => ['id' => 21, 'name' => 'Website', 'customer' => ['id' => 1, 'name' => 'Acme']],
                'activity' => ['id' => 31, 'name' => 'Development'],
            ],
        ];

        Http::fake([
            'kimai.test/api/customers/1/rates' => Http::response([]),
            'kimai.test/api/customers/1' => Http::response([
                'id' => 1, 'name' => 'Acme', 'number' => 'D-1', 'visible' => true, 'currency' => 'EUR',
                'metaFields' => [['name' => 'debiteur', 'value' => '4711']],
            ]),
            'kimai.test/api/customers*' => Http::response([['id' => 1, 'name' => 'Acme']]),
            'kimai.test/api/projects/21/rates' => Http::response([
                ['id' => 1, 'rate' => 100, 'internalRate' => null, 'isFixed' => false, 'user' => null],
                ['id' => 2, 'rate' => 120, 'internalRate' => null, 'isFixed' => false, 'user' => ['id' => 10]],
            ]),
            'kimai.test/api/projects/21' => Http::response([
                'id' => 21, 'name' => 'Website', 'customer' => 1, 'visible' => true, 'color' => '#112233',
                'budget' => 1000, 'timeBudget' => 0, 'budgetType' => null, 'teams' => [],
            ]),
            'kimai.test/api/projects*' => Http::response([['id' => 21, 'name' => 'Website']]),
            'kimai.test/api/activities/31/rates' => Http::response([]),
            'kimai.test/api/activities*' => Http::response([['id' => 31, 'name' => 'Development', 'project' => null, 'visible' => true]]),
            'kimai.test/api/users/10' => Http::response([
                'id' => 10, 'username' => 'luke', 'alias' => 'Luke S', 'timezone' => 'Europe/Amsterdam',
                'preferences' => [['name' => 'hourly_rate', 'value' => '75'], ['name' => 'language', 'value' => 'nl']],
            ]),
            'kimai.test/api/users*' => Http::response([['id' => 10, 'username' => 'luke']]),
            'kimai.test/api/timesheets*' => function (Request $request) use ($timesheets) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $page = (int) ($query['page'] ?? 1);

                return Http::response([$timesheets[$page - 1]], 200, ['X-Total-Pages' => '2']);
            },
        ]);
    }

    public function test_imports_from_the_kimai_api(): void
    {
        // Arrange
        $this->fakeKimai();
        $organization = Organization::factory()->create(['currency' => 'EUR']);

        // Act
        $exitCode = $this->withoutMockingConsoleOutput()->artisan('import:kimai', [
            'organization' => $organization->getKey(),
            '--url' => 'https://kimai.test/',
            '--token' => 'secret',
            '--email-domain' => 'example.com',
            '--no-interaction' => true,
        ]);

        // Assert
        $output = Artisan::output();
        $this->assertSame(Command::SUCCESS, $exitCode, $output);
        $this->assertStringContainsString('Import saved.', $output);
        $this->assertStringContainsString('| 2026-03 | 2.00        | 2.00            | 240.00         | 240.00             | ok |', $output);
        $this->assertStringContainsString('| 2026-04 | 1.00        | 1.00            | 0.00           | 0.00               | ok |', $output);
        $this->assertSame(2, TimeEntry::query()->where('organization_id', $organization->getKey())->count());
        $this->assertSame('luke@example.com', User::query()->where('name', 'Luke S')->firstOrFail()->email);
        $project = Project::query()->where('name', 'Website')->firstOrFail();
        $this->assertSame(10000, $project->billable_rate);
        $this->assertSame(100000, $project->budget);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer secret'));
    }

    public function test_dry_run_saves_nothing_and_can_save_the_snapshot(): void
    {
        // Arrange
        $this->fakeKimai();
        $organization = Organization::factory()->create(['currency' => 'EUR']);
        $path = tempnam(sys_get_temp_dir(), 'kimai');

        // Act
        $exitCode = $this->withoutMockingConsoleOutput()->artisan('import:kimai', [
            'organization' => $organization->getKey(),
            '--url' => 'https://kimai.test',
            '--token' => 'secret',
            '--email' => ['luke=luke@loeihard.test'],
            '--save' => $path,
            '--dry-run' => true,
            '--no-interaction' => true,
        ]);

        // Assert
        $output = Artisan::output();
        $this->assertSame(Command::SUCCESS, $exitCode, $output);
        $this->assertStringContainsString('Dry run finished, the import was rolled back.', $output);
        $this->assertSame(0, TimeEntry::query()->count());
        $snapshot = json_decode((string) file_get_contents($path), true);
        $this->assertCount(2, $snapshot['timesheets']);
        $this->assertSame(['id' => 1, 'name' => 'Acme', 'visible' => true, 'currency' => 'EUR', 'fields' => ['name' => 'Acme', 'number' => 'D-1', 'currency' => 'EUR', 'debiteur' => '4711'], 'rates' => []], $snapshot['customers'][0]);
        $this->assertEquals(75, $snapshot['users'][0]['hourly_rate']);

        // Act: import the saved snapshot without the API
        Http::fake(fn () => throw new \RuntimeException('no requests expected'));
        $exitCode = $this->withoutMockingConsoleOutput()->artisan('import:kimai', [
            'organization' => $organization->getKey(),
            '--from-file' => $path,
            '--email' => ['luke=luke@loeihard.test'],
            '--no-interaction' => true,
        ]);

        // Assert
        $this->assertSame(Command::SUCCESS, $exitCode, Artisan::output());
        $this->assertSame(2, TimeEntry::query()->count());
        unlink($path);
    }

    public function test_fails_without_email_when_not_interactive(): void
    {
        // Arrange
        $this->fakeKimai();
        $organization = Organization::factory()->create();

        // Act
        $exitCode = $this->withoutMockingConsoleOutput()->artisan('import:kimai', [
            'organization' => $organization->getKey(),
            '--url' => 'https://kimai.test',
            '--token' => 'secret',
            '--no-interaction' => true,
        ]);

        // Assert
        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('Kimai user "luke" has no email, give one with --email=luke=name@example.com', Artisan::output());
        $this->assertSame(0, TimeEntry::query()->count());
    }

    public function test_reports_a_refused_token(): void
    {
        // Arrange
        Http::fake(['kimai.test/*' => Http::response(['message' => 'Unauthorized'], 401)]);
        $organization = Organization::factory()->create();

        // Act
        $exitCode = $this->withoutMockingConsoleOutput()->artisan('import:kimai', [
            'organization' => $organization->getKey(),
            '--url' => 'https://kimai.test',
            '--token' => 'wrong',
            '--no-interaction' => true,
        ]);

        // Assert
        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('Kimai refused the API token', Artisan::output());
    }
}
