<?php

declare(strict_types=1);

namespace App\Service\Import\Kimai;

use App\Enums\CustomFieldEntityType;
use App\Enums\Role;
use App\Jobs\RecalculateSpentTimeForProject;
use App\Models\Client;
use App\Models\CustomField;
use App\Models\Member;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\TimeEntry;
use App\Models\User;
use App\Service\Import\Importers\DefaultImporter;
use App\Service\Import\Importers\ImportException;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use JsonException;
use Override;

/**
 * Imports a snapshot of a Kimai installation (see KimaiClient) into an organization.
 *
 * - Customers become clients; mapped customer fields (for example the customer number) fill custom fields of clients.
 * - Projects keep their budget, time budget, visibility (hidden = archived) and hourly rate. Kimai resolves rates as
 *   project user > project > customer user > customer > user preference, solidtime as project member > project >
 *   member > organization: customer rates are therefore moved to the projects and project members of the customer.
 * - Users become placeholder members with their real email, so they can be invited later and keep their data.
 * - Activities become tags, Kimai tags stay tags, except the billable tag: it sets the billable flag instead.
 * - Billable time entries keep the hourly rate Kimai booked them with. Running timesheets are skipped.
 *
 * Clients, projects, tags and members are matched by name (project: name and client) or email, so running the import
 * again updates them and only adds time entries that do not exist yet.
 */
class KimaiImporter extends DefaultImporter
{
    private const int DESCRIPTION_MAX_LENGTH = 5000;

    private const int TAG_NAME_MAX_LENGTH = 255;

    private string $billableTag = '€€€';

    /**
     * Kimai customer field name => key of the client custom field it fills
     *
     * @var array<string, string>
     */
    private array $clientFieldMap = [];

    /**
     * @var list<string>
     */
    private array $warnings = [];

    private int $runningSkipped = 0;

    private int $clientsUpdated = 0;

    private int $projectsUpdated = 0;

    public function setBillableTag(string $billableTag): void
    {
        $this->billableTag = $billableTag;
    }

    /**
     * @param  array<string, string>  $clientFieldMap  Kimai customer field name => client custom field key
     */
    public function setClientFieldMap(array $clientFieldMap): void
    {
        $this->clientFieldMap = $clientFieldMap;
    }

    /**
     * @throws ImportException
     */
    #[Override]
    public function importData(string $data, string $timezone): void
    {
        try {
            /** @var array<string, mixed> $snapshot */
            $snapshot = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ImportException('The Kimai snapshot is not valid JSON', previous: $exception);
        }
        $this->importSnapshot($snapshot);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     *
     * @throws ImportException
     */
    public function importSnapshot(array $snapshot): void
    {
        $this->checkClientFieldMap();

        /** @var list<array<string, mixed>> $customers */
        $customers = $snapshot['customers'] ?? [];
        /** @var list<array<string, mixed>> $projects */
        $projects = $snapshot['projects'] ?? [];
        /** @var list<array<string, mixed>> $activities */
        $activities = $snapshot['activities'] ?? [];
        /** @var list<array<string, mixed>> $users */
        $users = $snapshot['users'] ?? [];
        /** @var list<array<string, mixed>> $timesheets */
        $timesheets = $snapshot['timesheets'] ?? [];

        $customersById = [];
        foreach ($customers as $customer) {
            $customersById[(int) $customer['id']] = $customer;
        }
        $usersById = [];
        foreach ($users as $user) {
            $usersById[(int) $user['id']] = $user;
        }
        $activityNames = [];
        foreach ($activities as $activity) {
            $activityNames[(int) $activity['id']] = (string) $activity['name'];
            if (count($activity['rates'] ?? []) > 0) {
                $this->warn('Activity "'.$activity['name'].'" has its own rates in Kimai; solidtime has no rates per tag, these are not imported');
            }
        }

        $this->checkCurrencies($customers);
        $clientIds = $this->importClients($customers);
        $projectIds = $this->importProjects($projects, $customersById, $clientIds);

        // Only users and project memberships that have time entries are imported
        $usedUserIds = [];
        $usedProjectUsers = [];
        foreach ($timesheets as $timesheet) {
            $usedUserIds[(int) $timesheet['user']] = true;
            if ($timesheet['project'] !== null) {
                $usedProjectUsers[$timesheet['project'].'|'.$timesheet['user']] = [(int) $timesheet['project'], (int) $timesheet['user']];
            }
        }
        $memberIds = $this->importMembers(array_keys($usedUserIds), $usersById);
        $projectMembers = $this->importProjectMembers($usedProjectUsers, $projects, $customersById, $usersById, $projectIds, $memberIds);

        $this->importTimeEntries($timesheets, $projectIds, $memberIds, $projectMembers, $activityNames);

        foreach ($this->projectImportHelper->getCachedModels() as $usedProject) {
            RecalculateSpentTimeForProject::dispatch($usedProject);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $customers
     * @return array<int, string> Client ID per Kimai customer ID
     *
     * @throws ImportException
     */
    private function importClients(array $customers): array
    {
        $clientIds = [];
        $seenNames = [];
        foreach ($customers as $customer) {
            $name = Str::trim((string) $customer['name']);
            if (isset($seenNames[Str::lower($name)])) {
                $this->warn('Kimai has more than one customer named "'.$name.'", they are merged into one client');
            }
            $seenNames[Str::lower($name)] = true;

            $createdBefore = $this->clientImportHelper->getCreatedCount();
            $clientId = $this->clientImportHelper->getKey([
                'name' => $name,
                'organization_id' => $this->organization->id,
            ]);
            /** @var Client $client */
            $client = $this->clientImportHelper->getModelById($clientId);

            $customFields = $client->custom_fields ?? [];
            /** @var array<string, string> $fields */
            $fields = $customer['fields'] ?? [];
            foreach ($this->clientFieldMap as $kimaiField => $customFieldKey) {
                $value = Str::trim($fields[$kimaiField] ?? '');
                if ($value !== '') {
                    $customFields[$customFieldKey] = $value;
                }
            }
            $client->custom_fields = $customFields === [] ? null : $customFields;
            $this->setArchived($client, ! (bool) $customer['visible']);
            if ($client->isDirty()) {
                $client->disableAuditing();
                $client->save();
                if ($this->clientImportHelper->getCreatedCount() === $createdBefore) {
                    $this->clientsUpdated++;
                }
            }
            $clientIds[(int) $customer['id']] = $clientId;
        }

        return $clientIds;
    }

    /**
     * @param  list<array<string, mixed>>  $projects
     * @param  array<int, array<string, mixed>>  $customersById
     * @param  array<int, string>  $clientIds
     * @return array<int, string> Project ID per Kimai project ID
     *
     * @throws ImportException
     */
    private function importProjects(array $projects, array $customersById, array $clientIds): array
    {
        $projectIds = [];
        foreach ($projects as $kimaiProject) {
            $customer = $kimaiProject['customer'] !== null ? ($customersById[(int) $kimaiProject['customer']] ?? null) : null;
            $clientId = $kimaiProject['customer'] !== null ? ($clientIds[(int) $kimaiProject['customer']] ?? null) : null;
            $name = Str::trim((string) $kimaiProject['name']);

            $createdBefore = $this->projectImportHelper->getCreatedCount();
            $projectId = $this->projectImportHelper->getKey([
                'name' => $name,
                'client_id' => $clientId,
                'organization_id' => $this->organization->id,
            ], [
                'is_billable' => false,
                'color' => $this->color($kimaiProject['color'] ?? null),
            ]);
            /** @var Project $project */
            $project = $this->projectImportHelper->getModelById($projectId);

            $projectRate = $this->generalRate($kimaiProject, 'project "'.$name.'"')
                ?? ($customer !== null ? $this->generalRate($customer, 'customer "'.$customer['name'].'"') : null);
            $project->billable_rate = $this->canUseBillableRates ? $this->cents($projectRate) : null;
            $project->budget = (float) $kimaiProject['budget'] > 0 ? $this->cents((float) $kimaiProject['budget']) : null;
            $project->estimated_time = (int) $kimaiProject['time_budget'] > 0 ? (int) $kimaiProject['time_budget'] : null;
            if (($kimaiProject['budget_type'] ?? null) === 'month' && ($project->budget !== null || $project->estimated_time !== null)) {
                $this->warn('Project "'.$name.'" has a monthly budget in Kimai; solidtime budgets cover the whole project, the monthly amount is imported as the total');
            }
            if ((bool) ($kimaiProject['has_teams'] ?? false)) {
                $project->is_public = false;
                $this->warn('Project "'.$name.'" is limited to teams in Kimai; it is private in solidtime and only members with time entries are added');
            } else {
                $project->is_public = true;
            }
            $this->setArchived($project, ! (bool) $kimaiProject['visible'] || ($customer !== null && ! (bool) $customer['visible']));
            if ($project->isDirty()) {
                $project->disableAuditing();
                $project->save();
                if ($this->projectImportHelper->getCreatedCount() === $createdBefore) {
                    $this->projectsUpdated++;
                }
            }
            $projectIds[(int) $kimaiProject['id']] = $projectId;
        }

        return $projectIds;
    }

    /**
     * @param  list<int>  $kimaiUserIds
     * @param  array<int, array<string, mixed>>  $usersById
     * @return array<int, string> Member ID per Kimai user ID
     *
     * @throws ImportException
     */
    private function importMembers(array $kimaiUserIds, array $usersById): array
    {
        $memberIds = [];
        foreach ($kimaiUserIds as $kimaiUserId) {
            $kimaiUser = $usersById[$kimaiUserId] ?? null;
            if ($kimaiUser === null) {
                throw new ImportException('Kimai user '.$kimaiUserId.' has timesheets but is missing in the snapshot');
            }
            if (($kimaiUser['email'] ?? null) === null) {
                throw new ImportException('Kimai user "'.$kimaiUser['username'].'" has no email address');
            }
            $email = $this->validateEmail($kimaiUser['email'], 'email of Kimai user "'.$kimaiUser['username'].'"');
            $timezone = $kimaiUser['timezone'] ?? null;
            $userId = $this->userImportHelper->getKey([
                'email' => $email,
            ], [
                'name' => Str::limit((string) ($kimaiUser['alias'] ?? $kimaiUser['username']), 255, ''),
                'timezone' => is_string($timezone) && in_array($timezone, timezone_identifiers_list(), true) ? $timezone : 'UTC',
                'is_placeholder' => true,
            ]);
            $memberId = $this->memberImportHelper->getKey([
                'user_id' => $userId,
                'organization_id' => $this->organization->getKey(),
            ], [
                'role' => Role::Placeholder->value,
            ]);
            /** @var Member $member */
            $member = $this->memberImportHelper->getModelById($memberId);
            $rate = $this->canUseBillableRates && is_numeric($kimaiUser['hourly_rate'] ?? null) && (float) $kimaiUser['hourly_rate'] > 0
                ? $this->cents((float) $kimaiUser['hourly_rate'])
                : null;
            if ($rate !== null && $member->billable_rate !== $rate) {
                $member->billable_rate = $rate;
                $member->disableAuditing();
                $member->save();
            }
            $memberIds[$kimaiUserId] = $memberId;
        }

        return $memberIds;
    }

    /**
     * Creates the project members and sets a rate on them where the rate Kimai would use for that user differs from the
     * rate solidtime falls back to (project, then member).
     *
     * @param  array<string, array{0: int, 1: int}>  $usedProjectUsers
     * @param  list<array<string, mixed>>  $projects
     * @param  array<int, array<string, mixed>>  $customersById
     * @param  array<int, array<string, mixed>>  $usersById
     * @param  array<int, string>  $projectIds
     * @param  array<int, string>  $memberIds
     * @return array<string, ProjectMember> Project members keyed by "{project_id}|{member_id}"
     *
     * @throws ImportException
     */
    private function importProjectMembers(array $usedProjectUsers, array $projects, array $customersById, array $usersById, array $projectIds, array $memberIds): array
    {
        $projectsById = [];
        foreach ($projects as $project) {
            $projectsById[(int) $project['id']] = $project;
        }

        $projectMembers = [];
        foreach ($usedProjectUsers as [$kimaiProjectId, $kimaiUserId]) {
            $kimaiProject = $projectsById[$kimaiProjectId] ?? null;
            if ($kimaiProject === null || ! isset($projectIds[$kimaiProjectId])) {
                throw new ImportException('Kimai project '.$kimaiProjectId.' has timesheets but is missing in the snapshot');
            }
            $customer = $kimaiProject['customer'] !== null ? ($customersById[(int) $kimaiProject['customer']] ?? null) : null;
            $projectId = $projectIds[$kimaiProjectId];
            $memberId = $memberIds[$kimaiUserId];
            /** @var Project $project */
            $project = $this->projectImportHelper->getModelById($projectId);
            /** @var Member $member */
            $member = $this->memberImportHelper->getModelById($memberId);

            $kimaiRate = $this->userRate($kimaiProject, $kimaiUserId)
                ?? $this->generalRate($kimaiProject)
                ?? ($customer !== null ? ($this->userRate($customer, $kimaiUserId) ?? $this->generalRate($customer)) : null);
            $kimaiRateCents = $this->canUseBillableRates ? $this->cents($kimaiRate) : null;
            $fallback = $project->billable_rate ?? $member->billable_rate;
            $projectMemberRate = $kimaiRateCents !== null && $kimaiRateCents !== $fallback ? $kimaiRateCents : null;

            $this->projectMemberImportHelper->getKey([
                'project_id' => $projectId,
                'member_id' => $memberId,
            ], [
                'user_id' => $member->user_id,
                'billable_rate' => $projectMemberRate,
            ]);
            /** @var ProjectMember $projectMember */
            $projectMember = $this->projectMemberImportHelper->getModel([
                'project_id' => $projectId,
                'member_id' => $memberId,
            ]);
            if ($projectMember->billable_rate !== $projectMemberRate) {
                $projectMember->billable_rate = $projectMemberRate;
                $projectMember->disableAuditing();
                $projectMember->save();
            }
            $projectMembers[$projectId.'|'.$memberId] = $projectMember;
        }

        return $projectMembers;
    }

    /**
     * @param  list<array<string, mixed>>  $timesheets
     * @param  array<int, string>  $projectIds
     * @param  array<int, string>  $memberIds
     * @param  array<string, ProjectMember>  $projectMembers
     * @param  array<int, string>  $activityNames
     *
     * @throws ImportException
     */
    private function importTimeEntries(array $timesheets, array $projectIds, array $memberIds, array $projectMembers, array $activityNames): void
    {
        $fixedRates = 0;
        foreach ($timesheets as $timesheet) {
            if ($timesheet['end'] === null) {
                $this->runningSkipped++;

                continue;
            }
            $memberId = $memberIds[(int) $timesheet['user']];
            /** @var Member $member */
            $member = $this->memberImportHelper->getModelById($memberId);
            $projectId = $timesheet['project'] !== null ? $projectIds[(int) $timesheet['project']] : null;
            $project = $projectId !== null ? $this->projectImportHelper->getModelById($projectId) : null;

            $tagNames = [];
            $billable = false;
            if ($timesheet['activity'] !== null && isset($activityNames[(int) $timesheet['activity']])) {
                $tagNames[] = $activityNames[(int) $timesheet['activity']];
            }
            foreach ($timesheet['tags'] ?? [] as $tag) {
                if ($tag === $this->billableTag) {
                    $billable = true;
                } else {
                    $tagNames[] = $tag;
                }
            }

            try {
                $start = Carbon::parse((string) $timesheet['begin'])->utc();
                $end = Carbon::parse((string) $timesheet['end'])->utc();
            } catch (InvalidFormatException $exception) {
                throw new ImportException('Kimai timesheet '.$timesheet['id'].' has an invalid begin or end', previous: $exception);
            }
            // Kimai reports the (possibly rounded) duration, keep it so the hours match Kimai
            $duration = (int) $timesheet['duration'];
            if ($duration > 0) {
                $end = $start->copy()->addSeconds($duration);
            } elseif ($end->lt($start)) {
                throw new ImportException('Kimai timesheet '.$timesheet['id'].' ends before it begins');
            }

            $timeEntry = new TimeEntry;
            $timeEntry->disableAuditing();
            $timeEntry->user_id = $member->user_id;
            $timeEntry->member_id = $memberId;
            $timeEntry->project_id = $projectId;
            $timeEntry->client_id = $project?->client_id;
            $timeEntry->organization_id = $this->organization->id;
            $timeEntry->description = mb_substr(Str::trim((string) $timesheet['description']), 0, self::DESCRIPTION_MAX_LENGTH);
            $timeEntry->billable = $this->canUseBillableRates && $billable;
            $timeEntry->tags = $this->tagIds($tagNames);
            $timeEntry->is_imported = true;
            $timeEntry->start = $start;
            $timeEntry->end = $end;

            $timeEntry->billable_rate = null;
            if ($timeEntry->billable) {
                if (($timesheet['fixed_rate'] ?? null) !== null && (float) $timesheet['fixed_rate'] > 0) {
                    $fixedRates++;
                    $hours = $start->diffInSeconds($end) / 3600;
                    $timeEntry->billable_rate = $hours > 0 ? $this->cents((float) $timesheet['rate'] / $hours) : null;
                } elseif (($timesheet['hourly_rate'] ?? null) !== null && (float) $timesheet['hourly_rate'] > 0) {
                    $timeEntry->billable_rate = $this->cents((float) $timesheet['hourly_rate']);
                } else {
                    $timeEntry->billable_rate = $this->billableRateService->getBillableRateForTimeEntryWithGivenRelations(
                        $timeEntry,
                        $projectId !== null ? ($projectMembers[$projectId.'|'.$memberId] ?? null) : null,
                        $project,
                        $member,
                        $this->organization
                    );
                }
            }

            if ($this->skipIfAlreadyExists($timeEntry)) {
                continue;
            }
            $timeEntry->save();
            $this->timeEntriesCreated++;
        }
        if ($fixedRates > 0) {
            $this->warn($fixedRates.' billable timesheets have a fixed rate in Kimai; solidtime only has hourly rates, their amount is converted to an hourly rate');
        }
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     *
     * @throws ImportException
     */
    private function tagIds(array $names): array
    {
        $tagIds = [];
        foreach ($names as $name) {
            $name = Str::limit(Str::trim($name), self::TAG_NAME_MAX_LENGTH, '');
            if ($name === '') {
                continue;
            }
            $tagIds[] = $this->tagImportHelper->getKey([
                'name' => $name,
                'organization_id' => $this->organization->id,
            ]);
        }

        return array_values(array_unique($tagIds));
    }

    /**
     * Hourly rate of a customer or project that applies to all users
     *
     * @param  array<string, mixed>  $entity
     */
    private function generalRate(array $entity, ?string $warnAs = null): ?float
    {
        foreach ($entity['rates'] ?? [] as $rate) {
            if ($rate['user'] === null) {
                if ((bool) $rate['fixed']) {
                    if ($warnAs !== null) {
                        $this->warn('The rate of '.$warnAs.' is a fixed rate in Kimai; solidtime only has hourly rates, it is not imported');
                    }

                    return null;
                }

                return (float) $rate['rate'];
            }
        }

        return null;
    }

    /**
     * Hourly rate of a customer or project for one user
     *
     * @param  array<string, mixed>  $entity
     */
    private function userRate(array $entity, int $kimaiUserId): ?float
    {
        foreach ($entity['rates'] ?? [] as $rate) {
            if ($rate['user'] === $kimaiUserId && ! (bool) $rate['fixed']) {
                return (float) $rate['rate'];
            }
        }

        return null;
    }

    private function cents(?float $amount): ?int
    {
        if ($amount === null || $amount <= 0) {
            return null;
        }

        return (int) round($amount * 100);
    }

    private function color(mixed $color): string
    {
        if (is_string($color) && preg_match('/^#[0-9a-fA-F]{6}$/', $color) === 1) {
            return Str::lower($color);
        }

        return $this->colorService->getRandomColor();
    }

    private function setArchived(Client|Project $model, bool $archived): void
    {
        if ($archived && $model->archived_at === null) {
            $model->archived_at = Carbon::now();
        } elseif (! $archived && $model->archived_at !== null) {
            $model->archived_at = null;
        }
    }

    /**
     * @param  list<array<string, mixed>>  $customers
     */
    private function checkCurrencies(array $customers): void
    {
        $currencies = [];
        foreach ($customers as $customer) {
            if (($customer['currency'] ?? null) !== null && $customer['currency'] !== $this->organization->currency) {
                $currencies[$customer['currency']] = true;
            }
        }
        if ($currencies !== []) {
            $this->warn('Some Kimai customers use '.implode(', ', array_keys($currencies)).' while the organization uses '.$this->organization->currency.'; amounts are imported without conversion');
        }
    }

    /**
     * @throws ImportException
     */
    private function checkClientFieldMap(): void
    {
        if ($this->clientFieldMap === []) {
            return;
        }
        $keys = CustomField::query()
            ->where('organization_id', $this->organization->getKey())
            ->where('entity_type', CustomFieldEntityType::Client->value)
            ->pluck('key')
            ->all();
        foreach ($this->clientFieldMap as $kimaiField => $customFieldKey) {
            if (! in_array($customFieldKey, $keys, true)) {
                throw new ImportException('The organization has no client custom field with key "'.$customFieldKey.'" (for Kimai field "'.$kimaiField.'"), existing keys: '.($keys === [] ? 'none' : implode(', ', $keys)));
            }
        }
    }

    private function warn(string $warning): void
    {
        if (! in_array($warning, $this->warnings, true)) {
            $this->warnings[] = $warning;
        }
    }

    /**
     * @return list<string>
     */
    public function getWarnings(): array
    {
        return $this->warnings;
    }

    public function getRunningSkipped(): int
    {
        return $this->runningSkipped;
    }

    public function getClientsUpdated(): int
    {
        return $this->clientsUpdated;
    }

    public function getProjectsUpdated(): int
    {
        return $this->projectsUpdated;
    }

    public function getMembersCreated(): int
    {
        return $this->memberImportHelper->getCreatedCount();
    }

    #[Override]
    public function getName(): string
    {
        return 'Kimai';
    }

    #[Override]
    public function getDescription(): string
    {
        return 'Imports customers, projects, users, activities and timesheets from the Kimai API.';
    }
}
