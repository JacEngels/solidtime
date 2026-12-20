<?php

declare(strict_types=1);

namespace App\Service\Import\Kimai;

use App\Service\Import\Importers\ImportException;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Reads the data of a Kimai 2 installation through its REST API (API token as bearer token) and turns it into a
 * snapshot for the KimaiImporter. The token needs to belong to a user that can see all customers, projects, users
 * and timesheets (a Kimai admin or super admin).
 *
 * Snapshot format:
 * - customers: list of {id, name, visible, currency, fields: array<string, string>, rates: list<rate>}
 * - projects: list of {id, name, customer, visible, color, budget, time_budget, budget_type, has_teams, rates: list<rate>}
 * - activities: list of {id, name, project, visible, rates: list<rate>}
 * - users: list of {id, username, alias, email, timezone, hourly_rate}
 * - timesheets: list of {id, begin, end, duration, description, tags, user, project, activity, hourly_rate, fixed_rate, rate}
 * where rate is {user: int|null, rate: float, fixed: bool}. Money values are in the currency unit (euros), not cents.
 */
class KimaiClient
{
    private const int PAGE_SIZE = 500;

    /**
     * Query value of the visible filter of Kimai that returns visible and hidden entries
     */
    private const string VISIBLE_BOTH = '3';

    private readonly string $baseUrl;

    /**
     * @param  Closure(string): void|null  $progress  Receives a short message per step
     */
    public function __construct(string $baseUrl, private readonly string $token, private readonly ?Closure $progress = null)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ImportException
     */
    public function fetchSnapshot(?string $begin = null): array
    {
        $this->report('Reading customers');
        $customers = [];
        foreach ($this->get('/customers', ['visible' => self::VISIBLE_BOTH]) as $listed) {
            $customer = $this->get('/customers/'.$listed['id']);
            $customers[] = [
                'id' => (int) $customer['id'],
                'name' => (string) $customer['name'],
                'visible' => (bool) ($customer['visible'] ?? true),
                'currency' => isset($customer['currency']) ? (string) $customer['currency'] : null,
                'fields' => $this->fields($customer),
                'rates' => $this->rates('/customers/'.$customer['id'].'/rates'),
            ];
        }

        $this->report('Reading projects');
        $projects = [];
        foreach ($this->get('/projects', ['visible' => self::VISIBLE_BOTH]) as $listed) {
            $project = $this->get('/projects/'.$listed['id']);
            $projects[] = [
                'id' => (int) $project['id'],
                'name' => (string) $project['name'],
                'customer' => $this->refId($project['customer'] ?? null),
                'visible' => (bool) ($project['visible'] ?? true),
                'color' => isset($project['color']) ? (string) $project['color'] : null,
                'budget' => (float) ($project['budget'] ?? 0),
                'time_budget' => (int) ($project['timeBudget'] ?? 0),
                'budget_type' => isset($project['budgetType']) ? (string) $project['budgetType'] : null,
                'has_teams' => isset($project['teams']) && is_array($project['teams']) && count($project['teams']) > 0,
                'rates' => $this->rates('/projects/'.$project['id'].'/rates'),
            ];
        }

        $this->report('Reading activities');
        $activities = [];
        foreach ($this->get('/activities', ['visible' => self::VISIBLE_BOTH]) as $activity) {
            $activities[] = [
                'id' => (int) $activity['id'],
                'name' => (string) $activity['name'],
                'project' => $this->refId($activity['project'] ?? null),
                'visible' => (bool) ($activity['visible'] ?? true),
                'rates' => $this->rates('/activities/'.$activity['id'].'/rates'),
            ];
        }

        $this->report('Reading users');
        $users = [];
        foreach ($this->get('/users', ['visible' => self::VISIBLE_BOTH]) as $listed) {
            $user = $this->get('/users/'.$listed['id']);
            $hourlyRate = null;
            foreach ($user['preferences'] ?? [] as $preference) {
                if (($preference['name'] ?? null) === 'hourly_rate' && is_numeric($preference['value'] ?? null)) {
                    $hourlyRate = (float) $preference['value'];
                }
            }
            $users[] = [
                'id' => (int) $user['id'],
                'username' => (string) $user['username'],
                'alias' => isset($user['alias']) && $user['alias'] !== '' ? (string) $user['alias'] : null,
                'email' => isset($user['email']) && $user['email'] !== '' ? (string) $user['email'] : null,
                'timezone' => isset($user['timezone']) ? (string) $user['timezone'] : null,
                'hourly_rate' => $hourlyRate,
            ];
        }

        $this->report('Reading timesheets');
        $query = ['user' => 'all', 'full' => 'true', 'orderBy' => 'begin', 'order' => 'ASC'];
        if ($begin !== null) {
            $query['begin'] = $begin;
        }
        $timesheets = [];
        foreach ($this->paginate('/timesheets', $query) as $timesheet) {
            $timesheets[] = [
                'id' => (int) $timesheet['id'],
                'begin' => (string) $timesheet['begin'],
                'end' => isset($timesheet['end']) ? (string) $timesheet['end'] : null,
                'duration' => (int) ($timesheet['duration'] ?? 0),
                'description' => isset($timesheet['description']) ? (string) $timesheet['description'] : '',
                'tags' => array_values(array_map(
                    fn (mixed $tag): string => is_array($tag) ? (string) ($tag['name'] ?? '') : (string) $tag,
                    $timesheet['tags'] ?? []
                )),
                'user' => $this->refId($timesheet['user'] ?? null),
                'project' => $this->refId($timesheet['project'] ?? null),
                'activity' => $this->refId($timesheet['activity'] ?? null),
                'hourly_rate' => isset($timesheet['hourlyRate']) ? (float) $timesheet['hourlyRate'] : null,
                'fixed_rate' => isset($timesheet['fixedRate']) ? (float) $timesheet['fixedRate'] : null,
                'rate' => (float) ($timesheet['rate'] ?? 0),
            ];
        }

        return [
            'source' => $this->baseUrl,
            'customers' => $customers,
            'projects' => $projects,
            'activities' => $activities,
            'users' => $users,
            'timesheets' => $timesheets,
        ];
    }

    /**
     * Scalar fields of a customer (number, vatId, company, ...) and its custom fields (meta fields), keyed by name
     *
     * @param  array<string, mixed>  $customer
     * @return array<string, string>
     */
    private function fields(array $customer): array
    {
        $fields = [];
        foreach ($customer as $name => $value) {
            if ($name !== 'id' && (is_string($value) || is_int($value) || is_float($value))) {
                $fields[(string) $name] = (string) $value;
            }
        }
        foreach ($customer['metaFields'] ?? [] as $metaField) {
            if (isset($metaField['name']) && (is_string($metaField['value'] ?? null) || is_numeric($metaField['value'] ?? null))) {
                $fields[(string) $metaField['name']] = (string) $metaField['value'];
            }
        }

        return $fields;
    }

    /**
     * @return list<array{user: int|null, rate: float, fixed: bool}>
     *
     * @throws ImportException
     */
    private function rates(string $path): array
    {
        $rates = [];
        foreach ($this->get($path) as $rate) {
            $rates[] = [
                'user' => $this->refId($rate['user'] ?? null),
                'rate' => (float) ($rate['rate'] ?? 0),
                'fixed' => (bool) ($rate['isFixed'] ?? false),
            ];
        }

        return $rates;
    }

    private function refId(mixed $ref): ?int
    {
        if (is_array($ref)) {
            return isset($ref['id']) ? (int) $ref['id'] : null;
        }

        return is_numeric($ref) ? (int) $ref : null;
    }

    /**
     * @param  array<string, string>  $query
     * @return list<array<string, mixed>>
     *
     * @throws ImportException
     */
    private function paginate(string $path, array $query): array
    {
        $rows = [];
        $page = 1;
        do {
            $response = $this->request($path, array_merge($query, ['page' => (string) $page, 'size' => (string) self::PAGE_SIZE]));
            /** @var list<array<string, mixed>> $pageRows */
            $pageRows = $response->json();
            array_push($rows, ...$pageRows);
            $totalPages = (int) ($response->header('X-Total-Pages') ?: 1);
            $this->report('Timesheets page '.$page.' of '.$totalPages);
            $page++;
        } while ($page <= $totalPages && count($pageRows) > 0);

        return $rows;
    }

    /**
     * @param  array<string, string>  $query
     * @return array<mixed>
     *
     * @throws ImportException
     */
    private function get(string $path, array $query = []): array
    {
        $data = $this->request($path, $query)->json();
        if (! is_array($data)) {
            throw new ImportException('Kimai returned an invalid response for '.$path);
        }

        return $data;
    }

    /**
     * @param  array<string, string>  $query
     *
     * @throws ImportException
     */
    private function request(string $path, array $query): Response
    {
        try {
            $response = $this->http()->get($this->baseUrl.'/api'.$path, $query);
        } catch (ConnectionException $exception) {
            throw new ImportException('Can not connect to Kimai: '.$exception->getMessage(), previous: $exception);
        }
        if ($response->status() === 401 || $response->status() === 403) {
            throw new ImportException('Kimai refused the API token for '.$path.' (HTTP '.$response->status().'), use a token of a Kimai admin');
        }
        if (! $response->successful()) {
            throw new ImportException('Kimai returned HTTP '.$response->status().' for '.$path);
        }

        return $response;
    }

    private function http(): PendingRequest
    {
        return Http::withToken($this->token)
            ->acceptJson()
            ->timeout(120)
            ->retry(3, 1000, throw: false);
    }

    private function report(string $message): void
    {
        if ($this->progress !== null) {
            ($this->progress)($message);
        }
    }
}
