<?php

declare(strict_types=1);

namespace App\Service\ReportExport;

use App\Enums\CurrencyFormat;
use App\Enums\CustomFieldEntityType;
use App\Enums\TimeEntryAggregationType;
use App\Enums\TimeEntryRoundingType;
use App\Enums\Weekday;
use App\Models\Client;
use App\Models\CustomField;
use App\Models\Organization;
use App\Models\TimeEntry;
use App\Service\CurrencyService;
use App\Service\LocalizationService;
use App\Service\TimeEntryAggregationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Customer ready Excel time report: one worksheet per client with the client data (name, custom fields like a debtor
 * number), the period, the hours per project and task with subtotals per project and a total, and (if the user can
 * see billable rates) the rate and amount per line.
 */
class ClientTimeReportSpreadsheet
{
    private const string NUMBER_FORMAT_HOURS = '#,##0.00';

    private const string COLOR_HEADER_FILL = 'FFF1F5F9';

    private const string COLOR_PROJECT_FILL = 'FFF8FAFC';

    private string $moneyFormat = '#,##0.00';

    private bool $showBillableRate = false;

    public function __construct(
        private readonly TimeEntryAggregationService $timeEntryAggregationService,
        private readonly CurrencyService $currencyService,
    ) {}

    /**
     * @param  Builder<TimeEntry>  $timeEntriesQuery  Filtered time entries of the organization
     */
    public function create(
        Organization $organization,
        Builder $timeEntriesQuery,
        string $timezone,
        Weekday $weekStart,
        Carbon $start,
        Carbon $end,
        bool $showBillableRate,
        ?TimeEntryRoundingType $roundingType,
        ?int $roundingMinutes,
    ): Spreadsheet {
        $this->showBillableRate = $showBillableRate;
        $this->moneyFormat = $this->moneyFormat($organization);
        $localization = LocalizationService::forOrganization($organization);
        $period = $localization->formatDate($start->clone()->timezone($timezone)).' - '.$localization->formatDate($end->clone()->timezone($timezone));

        $perClient = $this->timeEntryAggregationService->getAggregatedTimeEntries(
            $timeEntriesQuery->clone(), TimeEntryAggregationType::Client, null, $timezone, $weekStart, false,
            $start, $end, $showBillableRate, $roundingType, $roundingMinutes
        );
        /** @var array<int, string|null> $clientIds */
        $clientIds = array_map(fn (array $group): ?string => $group['key'], $perClient['grouped_data'] ?? []);

        /** @var Collection<string, Client> $clients */
        $clients = Client::query()
            ->whereBelongsTo($organization, 'organization')
            ->whereIn('id', array_filter($clientIds))
            ->get()
            ->keyBy('id');
        /** @var Collection<int, CustomField> $customFields */
        $customFields = CustomField::query()
            ->whereBelongsTo($organization, 'organization')
            ->where('entity_type', CustomFieldEntityType::Client->value)
            ->orderBy('created_at')
            ->get();

        // Clients sorted by name, time entries without a client last
        usort($clientIds, function (?string $a, ?string $b) use ($clients): int {
            if ($a === null || $b === null) {
                return $a === null ? ($b === null ? 0 : 1) : -1;
            }

            return strnatcasecmp($clients->get($a)->name ?? '', $clients->get($b)->name ?? '');
        });

        $spreadsheet = new Spreadsheet;
        $spreadsheet->removeSheetByIndex(0);
        $spreadsheet->getProperties()
            ->setCreator($organization->name)
            ->setTitle('Time report '.$period);

        $usedTitles = [];
        foreach ($clientIds as $clientId) {
            $clientQuery = $timeEntriesQuery->clone();
            if ($clientId === null) {
                $clientQuery->whereNull('time_entries.client_id');
            } else {
                $clientQuery->where('time_entries.client_id', $clientId);
            }
            $data = $this->timeEntryAggregationService->getAggregatedTimeEntriesWithDescriptions(
                $clientQuery, TimeEntryAggregationType::Project, TimeEntryAggregationType::Task, $timezone, $weekStart,
                false, $start, $end, $showBillableRate, $roundingType, $roundingMinutes
            );
            $client = $clientId !== null ? $clients->get($clientId) : null;
            $sheet = $spreadsheet->createSheet();
            $sheet->setTitle($this->uniqueSheetTitle($client->name ?? 'No client', $usedTitles));
            $this->fillClientSheet($sheet, $organization, $client, $customFields, $period, $data);
        }

        if ($spreadsheet->getSheetCount() === 0) {
            $sheet = $spreadsheet->createSheet();
            $sheet->setTitle('Time report');
            $this->fillClientSheet($sheet, $organization, null, $customFields, $period, null);
        }
        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /**
     * @param  Collection<int, CustomField>  $customFields
     * @param  array{grouped_data: null|array<array{key: string|null, description: string|null, seconds: int, cost: int|null, grouped_data: null|array<array{key: string|null, description: string|null, seconds: int, cost: int|null}>}>, seconds: int, cost: int|null}|null  $data
     */
    private function fillClientSheet(Worksheet $sheet, Organization $organization, ?Client $client, Collection $customFields, string $period, ?array $data): void
    {
        $lastColumn = $this->showBillableRate ? 'D' : 'B';

        // Header with the organization, client and period
        $sheet->setCellValue('A1', 'Time report');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(16);
        $sheet->setCellValue('A2', $organization->name);
        $sheet->getStyle('A2')->getFont()->getColor()->setARGB('FF64748B');

        $row = 4;
        $details = [['Client', $client->name ?? 'No client']];
        if ($client !== null) {
            foreach ($customFields as $customField) {
                $value = $client->custom_fields[$customField->key] ?? null;
                if ($value !== null && $value !== '') {
                    $details[] = [$customField->name, $value];
                }
            }
        }
        $details[] = ['Period', $period];
        foreach ($details as [$label, $value]) {
            $sheet->setCellValue('A'.$row, $label);
            $sheet->getStyle('A'.$row)->getFont()->setBold(true);
            // Values are set explicitly as text, so a debtor number like "00123" keeps its leading zeros
            $sheet->setCellValueExplicit('B'.$row, $value, DataType::TYPE_STRING);
            $row++;
        }

        // Table header
        $row++;
        $headers = $this->showBillableRate ? ['Project / Task', 'Hours', 'Rate', 'Amount'] : ['Project / Task', 'Hours'];
        $sheet->fromArray($headers, null, 'A'.$row);
        $headerStyle = $sheet->getStyle('A'.$row.':'.$lastColumn.$row);
        $headerStyle->getFont()->setBold(true);
        $headerStyle->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB(self::COLOR_HEADER_FILL);
        $headerStyle->getBorders()->getBottom()->setBorderStyle(Border::BORDER_THIN);
        $sheet->getStyle('B'.$row.':'.$lastColumn.$row)->getAlignment()->setHorizontal('right');
        $row++;

        $subtotalRows = [];
        foreach ($data['grouped_data'] ?? [] as $project) {
            $sheet->setCellValue('A'.$row, $project['description'] ?? 'No project');
            $projectStyle = $sheet->getStyle('A'.$row.':'.$lastColumn.$row);
            $projectStyle->getFont()->setBold(true);
            $projectStyle->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB(self::COLOR_PROJECT_FILL);
            $row++;

            $firstTaskRow = $row;
            foreach ($project['grouped_data'] ?? [] as $task) {
                $sheet->setCellValue('A'.$row, '    '.($task['description'] ?? 'No task'));
                $this->setHoursAndAmount($sheet, $row, $task['seconds'], $task['cost']);
                $row++;
            }
            $lastTaskRow = $row - 1;

            $sheet->setCellValue('A'.$row, 'Subtotal '.($project['description'] ?? 'No project'));
            $sheet->setCellValue('B'.$row, '=SUM(B'.$firstTaskRow.':B'.$lastTaskRow.')');
            $sheet->getStyle('B'.$row)->getNumberFormat()->setFormatCode(self::NUMBER_FORMAT_HOURS);
            if ($this->showBillableRate) {
                $sheet->setCellValue('D'.$row, '=SUM(D'.$firstTaskRow.':D'.$lastTaskRow.')');
                $sheet->getStyle('D'.$row)->getNumberFormat()->setFormatCode($this->moneyFormat);
            }
            $subtotalStyle = $sheet->getStyle('A'.$row.':'.$lastColumn.$row);
            $subtotalStyle->getFont()->setBold(true);
            $subtotalStyle->getBorders()->getTop()->setBorderStyle(Border::BORDER_THIN);
            $subtotalRows[] = $row;
            $row += 2;
        }

        if ($subtotalRows === []) {
            $sheet->setCellValue('A'.$row, 'No time entries in this period');
            $sheet->getStyle('A'.$row)->getFont()->setItalic(true);
            $row += 2;
        }

        // Total of all projects
        $sheet->setCellValue('A'.$row, 'Total');
        $sheet->setCellValue('B'.$row, $this->sumOfCells('B', $subtotalRows));
        $sheet->getStyle('B'.$row)->getNumberFormat()->setFormatCode(self::NUMBER_FORMAT_HOURS);
        if ($this->showBillableRate) {
            $sheet->setCellValue('D'.$row, $this->sumOfCells('D', $subtotalRows));
            $sheet->getStyle('D'.$row)->getNumberFormat()->setFormatCode($this->moneyFormat);
        }
        $totalStyle = $sheet->getStyle('A'.$row.':'.$lastColumn.$row);
        $totalStyle->getFont()->setBold(true)->setSize(12);
        $totalStyle->getBorders()->getTop()->setBorderStyle(Border::BORDER_MEDIUM);

        // Layout
        $sheet->getColumnDimension('A')->setWidth(55);
        $sheet->getColumnDimension('B')->setWidth(14);
        if ($this->showBillableRate) {
            $sheet->getColumnDimension('C')->setWidth(14);
            $sheet->getColumnDimension('D')->setWidth(16);
        }
        $sheet->getPageSetup()
            ->setOrientation(PageSetup::ORIENTATION_PORTRAIT)
            ->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setFitToWidth(1)
            ->setFitToHeight(0);
    }

    private function setHoursAndAmount(Worksheet $sheet, int $row, int $seconds, ?int $cost): void
    {
        $hours = $seconds / 3600;
        $sheet->setCellValue('B'.$row, round($hours, 4));
        $sheet->getStyle('B'.$row)->getNumberFormat()->setFormatCode(self::NUMBER_FORMAT_HOURS);
        if (! $this->showBillableRate) {
            return;
        }
        $amount = ($cost ?? 0) / 100;
        if ($amount > 0 && $hours > 0) {
            // Average rate of the line (time entries can have different rates)
            $sheet->setCellValue('C'.$row, round($amount / $hours, 2));
            $sheet->getStyle('C'.$row)->getNumberFormat()->setFormatCode($this->moneyFormat);
        }
        $sheet->setCellValue('D'.$row, $amount);
        $sheet->getStyle('D'.$row)->getNumberFormat()->setFormatCode($this->moneyFormat);
    }

    /**
     * @param  array<int>  $rows
     */
    private function sumOfCells(string $column, array $rows): string|int
    {
        if ($rows === []) {
            return 0;
        }

        return '=SUM('.implode(',', array_map(fn (int $row): string => $column.$row, $rows)).')';
    }

    /**
     * Excel number format with the currency of the organization, e.g. "€ #,##0.00" or "#,##0.00 EUR"
     */
    private function moneyFormat(Organization $organization): string
    {
        $symbol = $this->currencyService->getCurrencySymbol($organization->currency);
        $code = $organization->currency;

        return match ($organization->currency_format) {
            CurrencyFormat::ISOCodeBeforeWithSpace => '"'.$code.' "#,##0.00',
            CurrencyFormat::ISOCodeAfterWithSpace => '#,##0.00" '.$code.'"',
            CurrencyFormat::SymbolBefore => '"'.$symbol.'"#,##0.00',
            CurrencyFormat::SymbolAfter => '#,##0.00"'.$symbol.'"',
            CurrencyFormat::SymbolBeforeWithSpace => '"'.$symbol.' "#,##0.00',
            CurrencyFormat::SymbolAfterWithSpace => '#,##0.00" '.$symbol.'"',
        };
    }

    /**
     * Worksheet titles are max. 31 characters, can not contain []:*?/\ and must be unique
     *
     * @param  array<string, true>  $usedTitles
     */
    private function uniqueSheetTitle(string $name, array &$usedTitles): string
    {
        $base = trim(mb_substr((string) preg_replace('/[\[\]:*?\/\\\\]/', ' ', $name), 0, 31));
        if ($base === '') {
            $base = 'Client';
        }
        $title = $base;
        $counter = 2;
        while (isset($usedTitles[mb_strtolower($title)])) {
            $suffix = ' ('.$counter.')';
            $title = mb_substr($base, 0, 31 - mb_strlen($suffix)).$suffix;
            $counter++;
        }
        $usedTitles[mb_strtolower($title)] = true;

        return $title;
    }
}
