<?php

declare(strict_types=1);

namespace App\Console\Commands\Import;

use App\Models\Organization;
use App\Models\TimeEntry;
use App\Service\Import\Importers\ImportException;
use App\Service\Import\Kimai\KimaiClient;
use App\Service\Import\Kimai\KimaiImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class ImportKimaiCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'import:kimai
        {organization : ID of the organization to import into}
        {--url= : Base URL of Kimai, for example https://kimai.example.com (default: env KIMAI_BASE_URL)}
        {--token= : Kimai API token of an admin (default: env KIMAI_API_TOKEN)}
        {--from-file= : Import a snapshot saved with --save instead of reading the Kimai API}
        {--save= : Save the snapshot read from Kimai as JSON to this path}
        {--begin= : Only import timesheets from this date on (Y-m-d)}
        {--billable-tag=€€€ : Kimai tag that marks billable timesheets}
        {--client-field=* : Fill a client custom field with a Kimai customer field: kimaiField=customFieldKey, for example number=debtor_number}
        {--email=* : Email of a Kimai user that has none: username=email}
        {--email-domain= : Use username@domain for Kimai users without email}
        {--timezone=Europe/Amsterdam : Timezone of the months in the check}
        {--dry-run : Import in a transaction and roll it back}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Imports customers, projects, users, activities and timesheets from Kimai into an organization.';

    public function handle(): int
    {
        $organizationId = $this->argument('organization');
        $organization = is_string($organizationId) && Str::isUuid($organizationId)
            ? Organization::query()->whereKey($organizationId)->first()
            : null;
        if ($organization === null) {
            $this->error('Organization not found.');

            return self::FAILURE;
        }
        $dryRun = (bool) $this->option('dry-run');
        if ($dryRun) {
            $this->info('Running in dry-run mode. Nothing will be saved to the database.');
        }

        try {
            $snapshot = $this->snapshot();
            $this->resolveEmails($snapshot);
            $clientFieldMap = $this->clientFieldMap();
        } catch (ImportException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $importer = new KimaiImporter;
        $importer->init($organization);
        $importer->setBillableTag($this->stringOption('billable-tag', '€€€'));
        $importer->setClientFieldMap($clientFieldMap);

        DB::beginTransaction();
        try {
            $this->line('Importing into "'.$organization->name.'"...');
            $importer->importSnapshot($snapshot);
            $this->printReport($importer);
            $differences = $this->printCheck($organization, $snapshot);
        } catch (ImportException $exception) {
            DB::rollBack();
            $this->error('Import failed, nothing was saved: '.$exception->getMessage());

            return self::FAILURE;
        } catch (\Throwable $exception) {
            DB::rollBack();
            throw $exception;
        }

        if ($dryRun) {
            DB::rollBack();
            $this->info('Dry run finished, the import was rolled back.');
        } else {
            DB::commit();
            $this->info('Import saved.');
        }
        if ($differences > 0) {
            $this->warn($differences.' months differ from Kimai, see the check above.');
        }

        return self::SUCCESS;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ImportException
     */
    private function snapshot(): array
    {
        $fromFile = $this->option('from-file');
        if (is_string($fromFile) && $fromFile !== '') {
            $json = @file_get_contents($fromFile);
            if ($json === false) {
                throw new ImportException('Can not read '.$fromFile);
            }
            $snapshot = json_decode($json, true);
            if (! is_array($snapshot)) {
                throw new ImportException($fromFile.' is not a Kimai snapshot');
            }

            /** @var array<string, mixed> $snapshot */
            return $snapshot;
        }

        $url = $this->option('url') ?: config('services.kimai.url');
        $token = $this->option('token') ?: config('services.kimai.token');
        if (! is_string($url) || $url === '' || ! is_string($token) || $token === '') {
            throw new ImportException('Give the Kimai URL and API token with --url and --token (or KIMAI_BASE_URL and KIMAI_API_TOKEN).');
        }
        $begin = $this->option('begin');
        if (is_string($begin) && $begin !== '') {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $begin) !== 1) {
                throw new ImportException('--begin must be a date like 2024-01-01');
            }
            $begin .= 'T00:00:00';
        } else {
            $begin = null;
        }

        $client = new KimaiClient($url, $token, fn (string $message) => $this->line('  '.$message));
        $snapshot = $client->fetchSnapshot($begin);

        $save = $this->option('save');
        if (is_string($save) && $save !== '') {
            file_put_contents($save, json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $this->line('Snapshot saved to '.$save);
        }

        return $snapshot;
    }

    /**
     * Fills in the email of Kimai users that have timesheets but no email: from --email, --email-domain or a question.
     *
     * @param  array<string, mixed>  $snapshot
     *
     * @throws ImportException
     */
    private function resolveEmails(array &$snapshot): void
    {
        $emails = [];
        foreach ($this->listOption('email') as $option) {
            [$username, $email] = array_pad(explode('=', $option, 2), 2, '');
            if ($username === '' || $email === '') {
                throw new ImportException('--email must look like username=email, got "'.$option.'"');
            }
            $emails[Str::lower($username)] = $email;
        }
        $domain = $this->option('email-domain');

        $usedUserIds = [];
        foreach ($snapshot['timesheets'] ?? [] as $timesheet) {
            $usedUserIds[(int) $timesheet['user']] = true;
        }
        foreach ($snapshot['users'] ?? [] as $index => $user) {
            $username = (string) $user['username'];
            if (isset($emails[Str::lower($username)])) {
                $snapshot['users'][$index]['email'] = $emails[Str::lower($username)];

                continue;
            }
            if (($user['email'] ?? null) !== null || ! isset($usedUserIds[(int) $user['id']])) {
                continue;
            }
            if (is_string($domain) && $domain !== '') {
                $snapshot['users'][$index]['email'] = Str::lower($username).'@'.$domain;
            } elseif ($this->input->isInteractive()) {
                $snapshot['users'][$index]['email'] = (string) $this->ask('Email for Kimai user "'.$username.'"'.(($user['alias'] ?? null) !== null ? ' ('.$user['alias'].')' : ''));
            } else {
                throw new ImportException('Kimai user "'.$username.'" has no email, give one with --email='.$username.'=name@example.com');
            }
        }
    }

    /**
     * @return array<string, string>
     *
     * @throws ImportException
     */
    private function clientFieldMap(): array
    {
        $map = [];
        foreach ($this->listOption('client-field') as $option) {
            [$kimaiField, $key] = array_pad(explode('=', $option, 2), 2, '');
            if ($kimaiField === '' || $key === '') {
                throw new ImportException('--client-field must look like kimaiField=customFieldKey, got "'.$option.'"');
            }
            $map[$kimaiField] = $key;
        }

        return $map;
    }

    private function stringOption(string $name, string $default): string
    {
        $value = $this->option($name);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    /**
     * @return list<string>
     */
    private function listOption(string $name): array
    {
        $values = $this->option($name);

        return is_array($values) ? array_values(array_filter($values, 'is_string')) : [];
    }

    private function printReport(KimaiImporter $importer): void
    {
        $report = $importer->getReport();
        $this->table(['', 'Count'], [
            ['Clients created', $report->clientsCreated],
            ['Clients updated', $importer->getClientsUpdated()],
            ['Projects created', $report->projectsCreated],
            ['Projects updated', $importer->getProjectsUpdated()],
            ['Placeholder users created', $report->usersCreated],
            ['Members created', $importer->getMembersCreated()],
            ['Tags created', $report->tagsCreated],
            ['Time entries created', $report->timeEntriesCreated],
            ['Time entries already present', $report->timeEntriesSkipped],
            ['Running timesheets skipped', $importer->getRunningSkipped()],
        ]);
        foreach ($importer->getWarnings() as $warning) {
            $this->warn('! '.$warning);
        }
    }

    /**
     * Compares hours and billable amounts per month between Kimai and the organization
     *
     * @param  array<string, mixed>  $snapshot
     * @return int Number of months that differ
     */
    private function printCheck(Organization $organization, array $snapshot): int
    {
        $timezone = $this->stringOption('timezone', 'Europe/Amsterdam');
        $billableTag = $this->stringOption('billable-tag', '€€€');

        /** @var array<string, array{0: int, 1: float, 2: int, 3: float}> $months [Kimai seconds, Kimai billable amount, solidtime seconds, solidtime billable amount] */
        $months = [];
        $first = null;
        $last = null;
        foreach ($snapshot['timesheets'] ?? [] as $timesheet) {
            if ($timesheet['end'] === null) {
                continue;
            }
            $begin = Carbon::parse((string) $timesheet['begin'])->setTimezone($timezone);
            $month = $begin->format('Y-m');
            $months[$month] ??= [0, 0.0, 0, 0.0];
            $months[$month][0] += (int) $timesheet['duration'];
            if (in_array($billableTag, $timesheet['tags'] ?? [], true)) {
                $months[$month][1] += (float) $timesheet['rate'];
            }
            $first = $first === null || $begin->lt($first) ? $begin->copy() : $first;
            $last = $last === null || $begin->gt($last) ? $begin->copy() : $last;
        }
        if ($first === null || $last === null) {
            $this->line('No timesheets to check.');

            return 0;
        }

        $timeEntries = TimeEntry::query()
            ->where('organization_id', $organization->getKey())
            ->whereNotNull('end')
            ->where('start', '>=', $first->copy()->startOfMonth()->utc())
            ->where('start', '<=', $last->copy()->endOfMonth()->utc())
            ->select(['id', 'start', 'end', 'billable', 'billable_rate'])
            ->lazyById(2000);
        foreach ($timeEntries as $timeEntry) {
            if ($timeEntry->end === null) {
                throw new RuntimeException('Unreachable');
            }
            $month = $timeEntry->start->copy()->setTimezone($timezone)->format('Y-m');
            $months[$month] ??= [0, 0.0, 0, 0.0];
            $seconds = (int) $timeEntry->start->diffInSeconds($timeEntry->end);
            $months[$month][2] += $seconds;
            if ($timeEntry->billable && $timeEntry->billable_rate !== null) {
                $months[$month][3] += $timeEntry->billable_rate * $seconds / 3600 / 100;
            }
        }

        ksort($months);
        $rows = [];
        $differences = 0;
        foreach ($months as $month => [$kimaiSeconds, $kimaiAmount, $seconds, $amount]) {
            $ok = abs($kimaiSeconds - $seconds) < 60 && abs($kimaiAmount - $amount) < 1;
            if (! $ok) {
                $differences++;
            }
            $rows[] = [
                $month,
                number_format($kimaiSeconds / 3600, 2),
                number_format($seconds / 3600, 2),
                number_format($kimaiAmount, 2),
                number_format($amount, 2),
                $ok ? 'ok' : 'DIFFERENT',
            ];
        }
        $this->line('Check per month ('.$timezone.'), billable = tag '.$billableTag.':');
        $this->table(['Month', 'Kimai hours', 'solidtime hours', 'Kimai billable', 'solidtime billable', ''], $rows);

        return $differences;
    }
}
