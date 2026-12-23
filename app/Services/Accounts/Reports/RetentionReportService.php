<?php

namespace App\Services\Accounts\Reports;

use App\Models\AccountsCustomer;
use App\Models\AccountsRecurringInvoice;
use App\Models\AccountsRenewalFailure;
use App\Models\Company;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Zoho Books-aligned Retention Reports Engine:
 * - Renewal Failures
 */
class RetentionReportService
{
    public const DATE_RANGES = SalesReportService::DATE_RANGES;

    public const GROUP_BY_OPTIONS = [
        ['value' => 'none',     'label' => 'None'],
        ['value' => 'customer', 'label' => 'Customer'],
        ['value' => 'profile',  'label' => 'Profile Name'],
        ['value' => 'status',   'label' => 'Status'],
        ['value' => 'month',    'label' => 'Month'],
        ['value' => 'error',    'label' => 'Error Message'],
    ];

    public const STATUS_OPTIONS = [
        ['value' => 'unresolved', 'label' => 'Unresolved'],
        ['value' => 'retrying',   'label' => 'Retrying'],
        ['value' => 'resolved',   'label' => 'Resolved'],
        ['value' => 'all',        'label' => 'All'],
    ];

    public function __construct(private readonly BusinessOverviewDataHelper $helper)
    {
    }

    /**
     * Shared filter dropdown options for Retention reports.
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

        $profiles = collect();
        if (Schema::hasTable('accounts_recurring_invoices')) {
            $profiles = $this->scopeCompany(AccountsRecurringInvoice::query(), $companyId)
                ->orderBy('profile_name')
                ->get(['id', 'profile_name', 'customer_name', 'status'])
                ->map(fn (AccountsRecurringInvoice $p) => [
                    'id'            => $p->id,
                    'profile_name'  => $p->profile_name,
                    'customer_name' => $p->customer_name,
                    'status'        => $p->status,
                ])
                ->values();
        }

        $currencies = ['INR', 'USD', 'EUR', 'GBP', 'AED', 'SAR', 'JPY', 'RUB', 'CNY'];
        if (Schema::hasTable('accounts_renewal_failures')) {
            $dbCurrencies = $this->scopeCompany(AccountsRenewalFailure::query(), $companyId)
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
            'group_by_options' => self::GROUP_BY_OPTIONS,
            'status_options'   => self::STATUS_OPTIONS,
            'customers'        => $customers,
            'profiles'         => $profiles,
            'currencies'       => $currencies,
            'base_currency'    => \App\Models\RegionalSetting::getDefaultCurrency($companyId),
        ];
    }

    /**
     * Zoho Books -> Retention -> Renewal Failures.
     */
    public function renewalFailures(?int $companyId, array $filters): array
    {
        $asOfDate = $this->helper->parseDate($filters['as_of'] ?? ($filters['as_of_date'] ?? null))
            ?? Carbon::today();

        $useWindow = !empty($filters['date_range']) || !empty($filters['date_from']) || !empty($filters['date_to']);
        [$dateRangeKey, $startDate, $endDate, $displayPeriod] = $useWindow
            ? $this->resolveWindow(
                (string) ($filters['date_range'] ?? 'custom'),
                $filters['date_from'] ?? null,
                $filters['date_to'] ?? null
            )
            : ['as_of', null, $asOfDate->copy(), 'As of ' . $asOfDate->format('d/m/Y')];

        $groupBy = $this->normalizeEnum(
            $filters['group_by'] ?? 'none',
            ['none', 'customer', 'profile', 'status', 'month', 'error'],
            'none'
        );

        $allColumns = $this->renewalFailuresColumns();
        $activeColumns = $this->filterRequestedColumns($allColumns, $filters['columns'] ?? null);

        if (!Schema::hasTable('accounts_renewal_failures')) {
            return $this->formatPayload(
                companyId: $companyId,
                reportKey: 'renewal_failures',
                reportName: 'Renewal Failures',
                category: 'Retention',
                displayPeriod: $displayPeriod,
                columns: $activeColumns,
                availableColumns: $allColumns,
                rows: [],
                summary: ['total_failures' => 0, 'total_amount' => 0.0, 'notified_count' => 0],
                groups: [],
                chartData: ['labels' => [], 'datasets' => []],
                meta: ['missing_exchange_rates' => [], 'total_records' => 0],
                dateRangeKey: $dateRangeKey,
                startDate: $startDate,
                endDate: $endDate,
                asOf: $asOfDate->toDateString()
            );
        }

        $query = $this->scopeCompany(AccountsRenewalFailure::query(), $companyId)
            ->with([
                'customer:id,display_name,company_name,first_name,last_name,email,exchange_rates',
                'recurringInvoice:id,profile_name,customer_email',
            ]);

        if ($useWindow) {
            if ($startDate) {
                $query->whereDate('renewal_date', '>=', $startDate->toDateString());
            }
            if ($endDate) {
                $query->whereDate('renewal_date', '<=', $endDate->toDateString());
            }
        } else {
            $query->whereDate('renewal_date', '<=', $asOfDate->toDateString());
        }

        $statusFilter = strtolower(trim((string) ($filters['status'] ?? 'unresolved')));
        if ($statusFilter !== '' && $statusFilter !== 'all') {
            $query->whereRaw('LOWER(status) = ?', [$statusFilter]);
        }

        if (!empty($filters['customer_id'])) {
            $query->where('customer_id', (int) $filters['customer_id']);
        }
        if (!empty($filters['recurring_invoice_id'])) {
            $query->where('recurring_invoice_id', (int) $filters['recurring_invoice_id']);
        }
        if (!empty($filters['currency']) && strtoupper((string) $filters['currency']) !== 'ALL') {
            $query->whereRaw('UPPER(COALESCE(currency, ?)) = ?', [\App\Models\RegionalSetting::getDefaultCurrency($companyId), strtoupper(trim((string) $filters['currency']))]);
        }
        if (!empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $query->where(function (Builder $q) use ($s) {
                $q->where('customer_name', 'like', "%{$s}%")
                    ->orWhere('customer_email', 'like', "%{$s}%")
                    ->orWhere('profile_name', 'like', "%{$s}%")
                    ->orWhere('error_message', 'like', "%{$s}%")
                    ->orWhere('error_code', 'like', "%{$s}%");
            });
        }

        $failures = $query->orderByDesc('renewal_date')->orderByDesc('id')->get();
        $missingRateCurrencies = [];

        $rows = $failures->map(function (AccountsRenewalFailure $failure) use ($groupBy, &$missingRateCurrencies) {
            $currency = strtoupper((string) ($failure->currency ?: \App\Models\RegionalSetting::getDefaultCurrency($companyId)));
            $rate = $this->resolveExchangeRate($failure->customer, $currency, $missingRateCurrencies);

            $customerName = $failure->customer
                ? ($this->resolveCustomerDisplayName($failure->customer) ?: ($failure->customer_name ?: '—'))
                : ($failure->customer_name ?: '—');

            $customerEmail = $failure->customer_email
                ?: ($failure->recurringInvoice?->customer_email
                    ?: ($failure->customer?->email ?? ''));

            $profileName = $failure->profile_name
                ?: ($failure->recurringInvoice?->profile_name ?? '—');

            $amountFcy = (float) $failure->amount;
            $amountBcy = round($amountFcy * $rate, 2);
            $statusLabel = ucwords(strtolower((string) ($failure->status ?: 'Unresolved')));
            $renewalDateStr = $failure->renewal_date?->toDateString();

            return [
                'id'                   => $failure->id,
                'recurring_invoice_id' => $failure->recurring_invoice_id,
                'customer_id'          => $failure->customer_id,
                'customer_name'        => $customerName,
                'customer_email'       => $customerEmail,
                'error_message'        => $failure->error_message,
                'error_code'           => $failure->error_code ?? '',
                'profile_name'         => $profileName,
                'user_notified_on'     => $failure->user_notified_on?->format('Y-m-d H:i:s'),
                'renewal_date'         => $renewalDateStr,
                'amount'               => $amountBcy,
                'amount_fcy'           => round($amountFcy, 2),
                'currency'             => $currency,
                'status'               => $statusLabel,
                'group_label'          => match ($groupBy) {
                    'customer' => $customerName,
                    'profile'  => $profileName,
                    'status'   => $statusLabel,
                    'month'    => $failure->renewal_date ? $failure->renewal_date->format('M Y') : 'Unknown',
                    'error'    => $failure->error_message,
                    default    => null,
                },
            ];
        });

        $rows = $this->sortRows(
            $rows,
            (string) ($filters['sort_by'] ?? 'renewal_date'),
            (string) ($filters['sort_dir'] ?? 'desc'),
            ['renewal_date', 'customer_name', 'customer_email', 'profile_name', 'error_message', 'user_notified_on', 'amount', 'status']
        );

        $groups = $groupBy !== 'none'
            ? $this->buildGroupedSections($rows, 'group_label', ['amount'])
            : [];

        $summary = [
            'total_failures' => $rows->count(),
            'total_amount'   => round((float) $rows->sum('amount'), 2),
            'notified_count' => $rows->filter(fn (array $r) => !empty($r['user_notified_on']))->count(),
        ];

        $chartData = $this->buildChartData($rows);

        return $this->formatPayload(
            companyId: $companyId,
            reportKey: 'renewal_failures',
            reportName: 'Renewal Failures',
            category: 'Retention',
            displayPeriod: $displayPeriod,
            columns: $activeColumns,
            availableColumns: $allColumns,
            rows: $rows->values()->all(),
            summary: $summary,
            groups: $groups,
            chartData: $chartData,
            meta: [
                'total_records'          => $rows->count(),
                'missing_exchange_rates' => array_values(array_unique($missingRateCurrencies)),
                'group_by'               => $groupBy,
            ],
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate,
            asOf: $asOfDate->toDateString()
        );
    }

    /**
     * Record or update an unresolved renewal failure idempotently for a recurring profile & renewal date.
     */
    public function recordFailure(
        AccountsRecurringInvoice $profile,
        string $errorMessage,
        ?string $errorCode = null,
        ?Carbon $userNotifiedOn = null,
        ?Carbon $renewalDate = null
    ): AccountsRenewalFailure {
        $date = ($renewalDate ?? ($profile->next_invoice_date ? Carbon::parse($profile->next_invoice_date) : Carbon::today()))
            ->toDateString();

        $email = $profile->customer_email ?: $profile->customer?->email;

        return AccountsRenewalFailure::updateOrCreate(
            [
                'company_id'           => $profile->company_id,
                'recurring_invoice_id' => $profile->id,
                'renewal_date'         => $date,
                'status'               => 'unresolved',
            ],
            [
                'customer_id'      => $profile->customer_id,
                'customer_name'    => $profile->customer_name,
                'customer_email'   => $email,
                'profile_name'     => $profile->profile_name,
                'error_message'    => $errorMessage,
                'error_code'       => $errorCode,
                'user_notified_on' => $userNotifiedOn,
                'amount'           => (float) $profile->total,
                'currency'         => $profile->currency ?: \App\Models\RegionalSetting::getDefaultCurrency($companyId),
            ]
        );
    }

    /**
     * Mark a renewal failure record as resolved.
     */
    public function resolveFailure(?int $companyId, int $id): ?AccountsRenewalFailure
    {
        $failure = $this->scopeCompany(AccountsRenewalFailure::query(), $companyId)->find($id);
        if (!$failure) {
            return null;
        }

        $failure->update([
            'status'      => 'resolved',
            'resolved_at' => now(),
        ]);

        return $failure->fresh();
    }

    private function renewalFailuresColumns(): array
    {
        return [
            ['key' => 'customer_name',    'label' => 'NAME',             'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'customer_email',   'label' => 'EMAIL',            'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'error_message',    'label' => 'ERROR MESSAGE',    'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'profile_name',     'label' => 'PROFILE NAME',     'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'user_notified_on', 'label' => 'USER NOTIFIED ON', 'align' => 'left',  'format' => 'datetime', 'default' => true],
            ['key' => 'renewal_date',     'label' => 'RENEWAL DATE',     'align' => 'left',  'format' => 'date',     'default' => true],
            ['key' => 'amount',           'label' => 'AMOUNT',           'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'status',           'label' => 'STATUS',           'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'error_code',       'label' => 'ERROR CODE',       'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'currency',         'label' => 'CURRENCY',         'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'amount_fcy',       'label' => 'AMOUNT (FCY)',     'align' => 'right', 'format' => 'currency', 'default' => false],
        ];
    }

    private function buildChartData(Collection $rows): array
    {
        $byMonth = $rows->groupBy(function (array $row) {
            return !empty($row['renewal_date'])
                ? Carbon::parse($row['renewal_date'])->format('M Y')
                : 'Unknown';
        });

        $labels = $byMonth->keys()->values()->all();
        $counts = $byMonth->map(fn (Collection $g) => $g->count())->values()->all();
        $amounts = $byMonth->map(fn (Collection $g) => round((float) $g->sum('amount'), 2))->values()->all();

        $byError = $rows->groupBy(fn (array $r) => $r['error_message'] ?: 'Unknown Error')
            ->map(fn (Collection $g, string $err) => [
                'error_message' => $err,
                'count'         => $g->count(),
                'amount'        => round((float) $g->sum('amount'), 2),
            ])
            ->sortByDesc('count')
            ->values()
            ->all();

        return [
            'labels'   => $labels,
            'datasets' => [
                ['label' => 'Failed Renewals', 'data' => $counts],
                ['label' => 'Failed Amount (INR)', 'data' => $amounts],
            ],
            'by_error' => $byError,
        ];
    }

    private function scopeCompany(Builder $query, ?int $companyId): Builder
    {
        return $companyId ? $query->where('company_id', $companyId) : $query;
    }

    private function resolveExchangeRate(?AccountsCustomer $customer, string $currency, array &$missingRateCurrencies): float
    {
        $baseCurrency = \App\Models\RegionalSetting::getDefaultCurrency($customer?->company_id);
        $cur = strtoupper(trim($currency ?: $baseCurrency));
        if ($cur === $baseCurrency) {
            return 1.0;
        }

        $rates = is_array($customer?->exchange_rates) ? $customer->exchange_rates : [];
        foreach ($rates as $k => $v) {
            if (strtoupper((string) $k) === $cur && is_numeric($v) && (float) $v > 0) {
                return (float) $v;
            }
        }

        $missingRateCurrencies[] = $cur;

        return 1.0;
    }

    private function resolveCustomerDisplayName(AccountsCustomer $c): string
    {
        return trim((string) ($c->display_name ?: ($c->company_name ?: trim(($c->first_name ?? '') . ' ' . ($c->last_name ?? '')))));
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
        $key = strtolower(trim($rangeKey ?: 'this_year'));
        $now = Carbon::today();

        if ($key === 'all') {
            return ['all', null, null, 'All Time'];
        }

        if ($key === 'custom') {
            $from = $this->helper->parseDate($customFrom) ?? $now->copy()->startOfMonth();
            $to = $this->helper->parseDate($customTo) ?? $now->copy();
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
            'previous_year', 'last_year'       => [$fyStart->copy()->subYear(), $fyEnd->copy()->subYear()],
            default                            => [$fyStart, $fyEnd],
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
