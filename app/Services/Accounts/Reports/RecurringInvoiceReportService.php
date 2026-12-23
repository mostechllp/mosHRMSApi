<?php

namespace App\Services\Accounts\Reports;

use App\Models\AccountsCustomer;
use App\Models\AccountsRecurringInvoice;
use App\Models\Company;
use App\Models\Employee;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Zoho Books-aligned Recurring Invoices Reports Engine:
 * - Recurring Invoice Details
 */
class RecurringInvoiceReportService
{
    public const DATE_RANGES = SalesReportService::DATE_RANGES;

    public const DATE_BY_OPTIONS = [
        ['value' => 'next_invoice_date', 'label' => 'Next Invoice Date'],
        ['value' => 'start_date',        'label' => 'Start Date'],
        ['value' => 'last_invoice_date', 'label' => 'Last Invoice Date'],
        ['value' => 'expiry_date',       'label' => 'Expiry Date'],
        ['value' => 'created_at',        'label' => 'Created Date'],
    ];

    public const GROUP_BY_OPTIONS = [
        ['value' => 'none',        'label' => 'None'],
        ['value' => 'status',      'label' => 'Status'],
        ['value' => 'customer',    'label' => 'Customer'],
        ['value' => 'frequency',   'label' => 'Frequency'],
        ['value' => 'salesperson', 'label' => 'Salesperson'],
        ['value' => 'month',       'label' => 'Month'],
    ];

    public const STATUS_OPTIONS = ['Active', 'Stopped', 'Expired', 'Draft'];

    public const FREQUENCY_OPTIONS = ['Week', 'Month', 'Year'];

    public function __construct(private readonly BusinessOverviewDataHelper $helper)
    {
    }

    /**
     * Shared filter dropdown options for Recurring Invoice reports.
     */
    public function formOptions(?int $companyId): array
    {
        $customers = collect();
        if (Schema::hasTable('accounts_customers')) {
            $customers = $this->scopeCompany(AccountsCustomer::query(), $companyId)
                ->orderBy('display_name')
                ->get(['id', 'display_name', 'company_name', 'first_name', 'last_name'])
                ->map(fn (AccountsCustomer $c) => [
                    'id'   => $c->id,
                    'name' => $this->resolveCustomerDisplayName($c),
                ])
                ->filter(fn (array $c) => $c['name'] !== '')
                ->values();
        }

        $salespersons = collect();
        if (Schema::hasTable('employees')) {
            $salespersons = Employee::query()
                ->when($companyId, fn ($q) => $q->whereHas('user', fn ($uq) => $uq->where('company_id', $companyId)))
                ->orderBy('first_name')
                ->get(['id', 'first_name', 'last_name'])
                ->map(fn (Employee $e) => [
                    'id'   => $e->id,
                    'name' => trim(($e->first_name ?? '') . ' ' . ($e->last_name ?? '')),
                ])
                ->filter(fn (array $e) => $e['name'] !== '')
                ->values();
        }

        $currencies = ['INR', 'USD', 'EUR', 'GBP', 'AED', 'SAR', 'JPY', 'RUB', 'CNY'];
        if (Schema::hasTable('accounts_recurring_invoices')) {
            $dbCurrencies = $this->scopeCompany(AccountsRecurringInvoice::query(), $companyId)
                ->whereNotNull('currency')
                ->distinct()
                ->pluck('currency')
                ->filter()
                ->values()
                ->all();
            $currencies = array_values(array_unique(array_merge($currencies, $dbCurrencies)));
        }

        return [
            'date_ranges'      => self::DATE_RANGES,
            'date_by_options'  => self::DATE_BY_OPTIONS,
            'group_by_options' => self::GROUP_BY_OPTIONS,
            'statuses'         => self::STATUS_OPTIONS,
            'frequencies'      => self::FREQUENCY_OPTIONS,
            'customers'        => $customers,
            'salespersons'     => $salespersons,
            'currencies'       => $currencies,
            'base_currency'    => \App\Models\RegionalSetting::getDefaultCurrency($companyId),
        ];
    }

    /**
     * Zoho Books -> Recurring Invoices -> Recurring Invoice Details.
     */
    public function recurringInvoiceDetails(?int $companyId, array $filters): array
    {
        [$dateRangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'this_month',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        $dateBy = $this->normalizeEnum(
            $filters['date_by'] ?? 'next_invoice_date',
            ['next_invoice_date', 'start_date', 'last_invoice_date', 'expiry_date', 'created_at'],
            'next_invoice_date'
        );
        $groupBy = $this->normalizeEnum(
            $filters['group_by'] ?? 'none',
            ['none', 'status', 'customer', 'frequency', 'salesperson', 'month'],
            'none'
        );

        if (!Schema::hasTable('accounts_recurring_invoices')) {
            return $this->emptyPayload(
                $companyId,
                'recurring_invoice_details',
                'Recurring Invoice Details',
                'Recurring Invoices',
                $dateRangeKey,
                $startDate,
                $endDate,
                $displayPeriod
            );
        }

        $query = $this->scopeCompany(AccountsRecurringInvoice::query(), $companyId)
            ->with(['customer:id,display_name,company_name,first_name,last_name,exchange_rates'])
            ->withCount('childInvoices')
            ->withMax('childInvoices', 'invoice_date');

        $this->applyDateWindow($query, $dateBy, $startDate, $endDate);

        $statusFilter = trim((string) ($filters['status'] ?? ''));
        if ($statusFilter !== '') {
            if (strtolower($statusFilter) !== 'all') {
                $query->whereRaw('LOWER(status) = ?', [strtolower($statusFilter)]);
            }
        } else {
            // Default: include Active, Stopped, Expired; exclude Draft unless explicitly requested
            $query->whereRaw("LOWER(COALESCE(status, 'draft')) != 'draft'");
        }

        if (!empty($filters['customer_id'])) {
            $query->where('customer_id', (int) $filters['customer_id']);
        }
        if (!empty($filters['salesperson_id'])) {
            $query->where('salesperson_id', (int) $filters['salesperson_id']);
        }
        if (!empty($filters['frequency']) && strtolower((string) $filters['frequency']) !== 'all') {
            $query->whereRaw('LOWER(COALESCE(repeat_every, ?)) = ?', ['', strtolower(trim((string) $filters['frequency']))]);
        }
        if (!empty($filters['currency']) && strtoupper((string) $filters['currency']) !== 'ALL') {
            $query->whereRaw('UPPER(COALESCE(currency, ?)) = ?', [\App\Models\RegionalSetting::getDefaultCurrency($companyId), strtoupper(trim((string) $filters['currency']))]);
        }
        if (!empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $query->where(function (Builder $q) use ($s) {
                $q->where('profile_name', 'like', "%{$s}%")
                    ->orWhere('customer_name', 'like', "%{$s}%")
                    ->orWhere('order_number', 'like', "%{$s}%")
                    ->orWhere('subject', 'like', "%{$s}%");
            });
        }

        $orderColumn = $this->resolveOrderColumn($dateBy);
        $profiles = $query->orderByDesc($orderColumn)->orderByDesc('id')->get();

        $empNames = $this->loadEmployeeNamesMap($profiles->pluck('salesperson_id')->filter()->unique()->all());
        $missingRateCurrencies = [];

        $rows = $profiles->map(function (AccountsRecurringInvoice $profile) use ($empNames, $groupBy, &$missingRateCurrencies) {
            $currency = strtoupper((string) ($profile->currency ?: \App\Models\RegionalSetting::getDefaultCurrency()));
            $rate = $this->resolveExchangeRate($profile->customer, $currency, $missingRateCurrencies);

            $customerName = $profile->customer
                ? ($this->resolveCustomerDisplayName($profile->customer) ?: ($profile->customer_name ?? '—'))
                : ($profile->customer_name ?? '—');

            [, , $spName] = $this->resolveSalespersonBucket($profile->salesperson_id, $profile->salesperson, $empNames);

            $statusLabel = ucwords(strtolower((string) ($profile->status ?: 'Draft')));
            $frequencyLabel = ucwords(strtolower((string) ($profile->repeat_every ?: '—')));

            $lastInvoiceDate = $profile->last_generated_at?->toDateString();
            if (!$lastInvoiceDate && !empty($profile->child_invoices_max_invoice_date)) {
                $lastInvoiceDate = Carbon::parse($profile->child_invoices_max_invoice_date)->toDateString();
            }

            $nextInvoiceDate = $profile->next_invoice_date?->toDateString();
            $expiryDate = $profile->never_expires
                ? 'Never Expires'
                : ($profile->end_date?->toDateString() ?? '—');

            $amountFcy = (float) $profile->total;
            $amountBcy = round($amountFcy * $rate, 2);

            $monthAnchor = $profile->next_invoice_date ?? $profile->start_date;

            return [
                'id'                       => $profile->id,
                'status'                   => $statusLabel,
                'profile_name'             => $profile->profile_name,
                'customer_id'              => $profile->customer_id,
                'customer_name'            => $customerName,
                'frequency'                => $frequencyLabel,
                'last_invoice_date'        => $lastInvoiceDate,
                'next_invoice_date'        => $nextInvoiceDate,
                'expiry_date'              => $expiryDate,
                'amount'                   => $amountBcy,
                'start_date'               => $profile->start_date?->toDateString(),
                'salesperson'              => $spName,
                'payment_terms'            => $profile->payment_terms ?? '',
                'order_number'             => $profile->order_number ?? '',
                'currency'                 => $currency,
                'subtotal'                 => round((float) $profile->subtotal * $rate, 2),
                'discount_amount'          => round((float) $profile->discount_amount * $rate, 2),
                'tax_total'                => round((float) $profile->tax_total * $rate, 2),
                'adjustment'               => round((float) $profile->adjustment * $rate, 2),
                'amount_fcy'               => round($amountFcy, 2),
                'generated_invoices_count' => (int) ($profile->child_invoices_count ?? 0),
                'group_label'              => match ($groupBy) {
                    'status'      => $statusLabel,
                    'customer'    => $customerName,
                    'frequency'   => $frequencyLabel,
                    'salesperson' => $spName,
                    'month'       => $monthAnchor ? $monthAnchor->format('M Y') : 'Unknown',
                    default       => null,
                },
            ];
        });

        $allColumns = [
            ['key' => 'status',                   'label' => 'STATUS',             'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'profile_name',             'label' => 'PROFILE NAME',       'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'customer_name',            'label' => 'CUSTOMER NAME',      'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'frequency',                'label' => 'FREQUENCY',          'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'last_invoice_date',        'label' => 'LAST INVOICE DATE',  'align' => 'left',  'format' => 'date',     'default' => true],
            ['key' => 'next_invoice_date',        'label' => 'NEXT INVOICE DATE',  'align' => 'left',  'format' => 'date',     'default' => true],
            ['key' => 'expiry_date',              'label' => 'EXPIRY DATE',        'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'amount',                   'label' => 'AMOUNT',             'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'start_date',               'label' => 'START DATE',         'align' => 'left',  'format' => 'date',     'default' => false],
            ['key' => 'salesperson',              'label' => 'SALESPERSON',        'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'payment_terms',            'label' => 'PAYMENT TERMS',      'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'order_number',             'label' => 'ORDER NUMBER',       'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'currency',                 'label' => 'CURRENCY',           'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'subtotal',                 'label' => 'SUBTOTAL',           'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'discount_amount',          'label' => 'DISCOUNT',           'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'tax_total',                'label' => 'TAX TOTAL',          'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'adjustment',               'label' => 'ADJUSTMENT',         'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'amount_fcy',               'label' => 'AMOUNT (FCY)',       'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'generated_invoices_count', 'label' => 'INVOICES GENERATED', 'align' => 'right', 'format' => 'number',   'default' => false],
        ];

        $columns = $this->filterRequestedColumns($allColumns, $filters['columns'] ?? null);
        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'next_invoice_date', $filters['sort_dir'] ?? 'desc', [
            'next_invoice_date',
            'last_invoice_date',
            'start_date',
            'profile_name',
            'customer_name',
            'status',
            'frequency',
            'amount',
        ]);

        $byStatus = $rows->groupBy('status')->map(fn (Collection $g, string $status) => [
            'status' => $status,
            'count'  => $g->count(),
            'amount' => round((float) $g->sum('amount'), 2),
        ])->values();

        $byFrequency = $rows->groupBy('frequency')->map(fn (Collection $g, string $frequency) => [
            'frequency' => $frequency,
            'count'     => $g->count(),
            'amount'    => round((float) $g->sum('amount'), 2),
        ])->values();

        $totalProfiles = $rows->count();
        $totalAmount = round((float) $rows->sum('amount'), 2);

        $summary = [
            'total_profiles'   => $totalProfiles,
            'active_profiles'  => $rows->where('status', 'Active')->count(),
            'stopped_profiles' => $rows->where('status', 'Stopped')->count(),
            'expired_profiles' => $rows->where('status', 'Expired')->count(),
            'total_amount'     => $totalAmount,
            'average_amount'   => $totalProfiles > 0 ? round($totalAmount / $totalProfiles, 2) : 0.0,
        ];

        $chartData = [
            'labels'   => $byStatus->pluck('status')->all(),
            'datasets' => [
                ['label' => 'Amount (INR)', 'data' => $byStatus->pluck('amount')->all()],
                ['label' => 'Profile Count', 'data' => $byStatus->pluck('count')->all()],
            ],
        ];

        $groups = $groupBy !== 'none'
            ? $this->buildGroupedSections($rows, 'group_label', ['amount'])
            : [];

        return $this->formatPayload(
            companyId: $companyId,
            reportKey: 'recurring_invoice_details',
            reportName: 'Recurring Invoice Details',
            category: 'Recurring Invoices',
            displayPeriod: $displayPeriod,
            columns: $columns,
            availableColumns: $allColumns,
            rows: $rows->values()->all(),
            summary: $summary,
            groups: $groups,
            chartData: $chartData,
            meta: [
                'date_by'                          => $dateBy,
                'group_by'                         => $groupBy,
                'by_status'                        => $byStatus->all(),
                'by_frequency'                     => $byFrequency->all(),
                'missing_exchange_rate_currencies' => array_values(array_unique($missingRateCurrencies)),
            ],
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate
        );
    }

    /* =====================================================================
     * Helpers
     * ===================================================================== */

    private function applyDateWindow(Builder $query, string $dateBy, ?Carbon $startDate, ?Carbon $endDate): void
    {
        if (!$startDate && !$endDate) {
            return;
        }

        if ($dateBy === 'last_invoice_date') {
            $query->where(function (Builder $q) use ($startDate, $endDate) {
                $q->where(function (Builder $lq) use ($startDate, $endDate) {
                    if ($startDate) {
                        $lq->whereDate('last_generated_at', '>=', $startDate->toDateString());
                    }
                    if ($endDate) {
                        $lq->whereDate('last_generated_at', '<=', $endDate->toDateString());
                    }
                })->orWhere(function (Builder $cq) use ($startDate, $endDate) {
                    $cq->whereNull('last_generated_at')
                        ->whereHas('childInvoices', function (Builder $iq) use ($startDate, $endDate) {
                            if ($startDate) {
                                $iq->whereDate('invoice_date', '>=', $startDate->toDateString());
                            }
                            if ($endDate) {
                                $iq->whereDate('invoice_date', '<=', $endDate->toDateString());
                            }
                        });
                });
            });

            return;
        }

        $column = $this->resolveOrderColumn($dateBy);

        if ($dateBy === 'expiry_date') {
            $query->where('never_expires', false)->whereNotNull('end_date');
        }

        if ($startDate) {
            $query->whereDate($column, '>=', $startDate->toDateString());
        }
        if ($endDate) {
            $query->whereDate($column, '<=', $endDate->toDateString());
        }
    }

    private function resolveOrderColumn(string $dateBy): string
    {
        return match ($dateBy) {
            'start_date'        => 'start_date',
            'last_invoice_date' => 'last_generated_at',
            'expiry_date'       => 'end_date',
            'created_at'        => 'created_at',
            default             => 'next_invoice_date',
        };
    }

    private function scopeCompany(Builder $query, ?int $companyId): Builder
    {
        if ($companyId !== null) {
            return $query->where(function (Builder $q) use ($companyId) {
                $q->where('company_id', $companyId)->orWhereNull('company_id');
            });
        }

        return $query->whereNull('company_id');
    }

    private function resolveExchangeRate(?AccountsCustomer $customer, string $currency, array &$missingRateCurrencies): float
    {
        $baseCurrency = \App\Models\RegionalSetting::getDefaultCurrency($customer?->company_id);
        if ($currency === '' || $currency === $baseCurrency) {
            return 1.0;
        }

        $rates = $customer?->exchange_rates ?? [];
        $rate = $rates[$currency] ?? ($rates[strtolower($currency)] ?? null);

        if (is_numeric($rate) && (float) $rate > 0) {
            return (float) $rate;
        }

        $missingRateCurrencies[] = $currency;

        return 1.0;
    }

    private function resolveCustomerDisplayName(AccountsCustomer $c): string
    {
        return trim((string) ($c->display_name ?: ($c->company_name ?: trim(($c->first_name ?? '') . ' ' . ($c->last_name ?? '')))));
    }

    private function loadEmployeeNamesMap(array $employeeIds): array
    {
        if (empty($employeeIds) || !Schema::hasTable('employees')) {
            return [];
        }

        return Employee::withTrashed()
            ->withInactive()
            ->whereIn('id', $employeeIds)
            ->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(fn (Employee $e) => [
                $e->id => trim(($e->first_name ?? '') . ' ' . ($e->last_name ?? '')),
            ])
            ->all();
    }

    private function resolveSalespersonBucket(?int $salespersonId, ?string $snapshotName, array $empNames): array
    {
        $sid = $salespersonId ? (int) $salespersonId : null;
        $snap = trim((string) ($snapshotName ?? ''));

        if ($sid) {
            $name = !empty($empNames[$sid]) ? $empNames[$sid] : ($snap ?: "Employee #{$sid}");
            return ['emp_' . $sid, $sid, $name];
        }
        if ($snap !== '') {
            return ['name_' . strtolower($snap), null, $snap];
        }

        return ['unassigned', null, 'Unassigned'];
    }

    private function filterRequestedColumns(array $allColumns, mixed $requested): array
    {
        if (is_string($requested) && trim($requested) !== '') {
            $requested = array_map('trim', explode(',', $requested));
        }

        if (is_array($requested) && !empty($requested)) {
            $wanted = array_values(array_unique(array_filter(array_map('strval', $requested))));
            $filtered = array_values(array_filter($allColumns, fn (array $col) => in_array($col['key'], $wanted, true)));
            if (!empty($filtered)) {
                return $filtered;
            }
        }

        return array_values(array_filter($allColumns, fn (array $col) => ($col['default'] ?? true) === true));
    }

    private function buildGroupedSections(Collection $rows, string $groupField, array $sumKeys): array
    {
        return $rows->groupBy(fn (array $r) => $r[$groupField] ?: 'Unassigned')
            ->map(function (Collection $groupRows, string $label) use ($sumKeys) {
                $totals = [];
                foreach ($sumKeys as $k) {
                    $totals[$k] = round((float) $groupRows->sum($k), 2);
                }

                return [
                    'group_label' => $label,
                    'count'       => $groupRows->count(),
                    'totals'      => $totals,
                    'rows'        => $groupRows->values()->all(),
                ];
            })
            ->values()
            ->all();
    }

    private function resolveWindow(string $rangeKey, ?string $customFrom, ?string $customTo): array
    {
        $key = strtolower(trim($rangeKey ?: 'this_month'));
        $now = Carbon::today();

        if ($key === 'all') {
            return ['all', null, null, 'All Time'];
        }

        if ($key === 'custom') {
            $from = $this->helper->parseDate($customFrom) ?? $now->copy()->startOfMonth();
            $to = $this->helper->parseDate($customTo) ?? $now->copy();
            if ($from->gt($to)) {
                [$from, $to] = [$to, $from];
            }
            return ['custom', $from, $to, 'From ' . $from->format('d/m/Y') . ' To ' . $to->format('d/m/Y')];
        }

        $fyStart = $this->helper->fiscalYearStartFor($now, 4);
        $fyEnd = $this->helper->fiscalYearEndFor($now, 4);

        [$start, $end] = match ($key) {
            'today'                            => [$now->copy(), $now->copy()],
            'yesterday'                        => [$now->copy()->subDay(), $now->copy()->subDay()],
            'this_week'                        => [$now->copy()->startOfWeek(), $now->copy()->endOfWeek()],
            'previous_week', 'last_week'       => [$now->copy()->subWeek()->startOfWeek(), $now->copy()->subWeek()->endOfWeek()],
            'this_month'                       => [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()],
            'previous_month', 'last_month'     => [$now->copy()->subMonthNoOverflow()->startOfMonth(), $now->copy()->subMonthNoOverflow()->endOfMonth()],
            'this_quarter'                     => [$now->copy()->startOfQuarter(), $now->copy()->endOfQuarter()],
            'previous_quarter', 'last_quarter' => [$now->copy()->subQuarterNoOverflow()->startOfQuarter(), $now->copy()->subQuarterNoOverflow()->endOfQuarter()],
            'this_year'                        => [$fyStart, $fyEnd],
            'previous_year', 'last_year'       => [$fyStart->copy()->subYear(), $fyEnd->copy()->subYear()],
            default                            => [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()],
        };

        return [$key, $start, $end, 'From ' . $start->format('d/m/Y') . ' To ' . $end->format('d/m/Y')];
    }

    private function sortRows(Collection $rows, string $sortBy, string $sortDir, array $allowed): Collection
    {
        $field = in_array($sortBy, $allowed, true) ? $sortBy : $allowed[0];
        $dir = strtolower($sortDir) === 'asc' ? 'asc' : 'desc';

        return $dir === 'asc'
            ? $rows->sortBy($field)->values()
            : $rows->sortByDesc($field)->values();
    }

    private function normalizeEnum(mixed $value, array $allowed, string $default): string
    {
        $val = strtolower(trim((string) $value));

        return in_array($val, $allowed, true) ? $val : $default;
    }

    private function emptyPayload(
        ?int $companyId,
        string $key,
        string $name,
        string $category,
        string $dateRangeKey,
        ?Carbon $startDate,
        ?Carbon $endDate,
        string $displayPeriod
    ): array {
        return $this->formatPayload(
            companyId: $companyId,
            reportKey: $key,
            reportName: $name,
            category: $category,
            displayPeriod: $displayPeriod,
            columns: [],
            availableColumns: [],
            rows: [],
            summary: [],
            groups: [],
            chartData: ['labels' => [], 'datasets' => []],
            meta: [],
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate
        );
    }

    private function formatPayload(
        ?int $companyId,
        string $reportKey,
        string $reportName,
        string $category,
        string $displayPeriod,
        array $columns,
        array $availableColumns,
        array $rows,
        array $summary,
        array $groups,
        array $chartData,
        array $meta = [],
        ?string $dateRangeKey = null,
        ?Carbon $startDate = null,
        ?Carbon $endDate = null,
        ?string $asOf = null
    ): array {
        $companyName = 'All Companies';
        if ($companyId && Schema::hasTable('companies')) {
            $companyName = Company::find($companyId)?->name ?? $companyName;
        }

        return [
            'report' => [
                'key'            => $reportKey,
                'name'           => $reportName,
                'category'       => $category,
                'company_name'   => $companyName,
                'as_of'          => $asOf,
                'date_range'     => $dateRangeKey,
                'date_from'      => $startDate?->toDateString(),
                'date_to'        => $endDate?->toDateString(),
                'display_period' => $displayPeriod,
                'base_currency'  => \App\Models\RegionalSetting::getDefaultCurrency($companyId),
            ],
            'columns'           => $columns,
            'available_columns' => $availableColumns,
            'summary'           => $summary,
            'groups'            => $groups,
            'chart_data'        => $chartData,
            'rows'              => $rows,
            'meta'              => $meta,
        ];
    }
}
