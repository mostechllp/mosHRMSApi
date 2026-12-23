<?php

namespace App\Services\Accounts\Reports;

use App\Models\AccountsBankAccount;
use App\Models\AccountsBankTransaction;
use App\Models\Company;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Zoho Books-aligned Banking Reports Engine:
 * - Reconciliation Status (Summary & Transaction Drill-Down)
 */
class BankingReportService
{
    public const DATE_RANGES = SalesReportService::DATE_RANGES;

    public const VIEW_OPTIONS = [
        ['value' => 'summary',      'label' => 'Account Summary'],
        ['value' => 'transactions', 'label' => 'Transaction Details'],
    ];

    public const STATUS_OPTIONS = [
        ['value' => 'matched',       'label' => 'Matched'],
        ['value' => 'categorized',   'label' => 'Categorized'],
        ['value' => 'uncategorized', 'label' => 'Uncategorized'],
        ['value' => 'excluded',      'label' => 'Excluded'],
    ];

    public const TRANSACTION_TYPE_OPTIONS = [
        ['value' => 'credit', 'label' => 'Deposits (Credit)'],
        ['value' => 'debit',  'label' => 'Withdrawals (Debit)'],
    ];

    public function __construct(private readonly BusinessOverviewDataHelper $helper)
    {
    }

    /**
     * Shared filter dropdown options for Banking reports.
     */
    public function formOptions(?int $companyId): array
    {
        $baseCurrency = \App\Models\RegionalSetting::getDefaultCurrency($companyId);
        $bankAccounts = collect();
        $currencies = ['INR', 'USD', 'EUR', 'GBP', 'AED', 'SAR', 'JPY', 'RUB', 'CNY'];

        if (Schema::hasTable('accounts_bank_accounts')) {
            $accounts = $this->helper->scopeCompany(AccountsBankAccount::query(), $companyId)
                ->orderByDesc('is_primary')
                ->orderBy('account_name')
                ->get(['id', 'account_name', 'account_type', 'bank_name', 'account_number', 'currency', 'is_active']);

            $bankAccounts = $accounts->map(fn (AccountsBankAccount $acc) => [
                'id'             => $acc->id,
                'name'           => $acc->account_name,
                'account_type'   => $acc->account_type,
                'bank_name'      => $acc->bank_name,
                'account_number' => $acc->account_number,
                'currency'       => $acc->currency ?: $baseCurrency,
                'is_active'      => (bool) $acc->is_active,
            ])->values();

            $dbCurrencies = $accounts->pluck('currency')->filter()->unique()->values()->all();
            $currencies = array_values(array_unique(array_merge($currencies, $dbCurrencies)));
        }

        return [
            'date_ranges'              => self::DATE_RANGES,
            'view_options'             => self::VIEW_OPTIONS,
            'status_options'           => self::STATUS_OPTIONS,
            'transaction_type_options' => self::TRANSACTION_TYPE_OPTIONS,
            'bank_accounts'            => $bankAccounts,
            'currencies'               => $currencies,
            'base_currency'            => $baseCurrency,
        ];
    }

    /* =====================================================================
     * Reconciliation Status
     * ===================================================================== */

    public function reconciliationStatus(?int $companyId, array $filters): array
    {
        [$dateRangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'this_month',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        $view = ($filters['view'] ?? 'summary') === 'transactions' ? 'transactions' : 'summary';

        if ($view === 'transactions') {
            return $this->buildTransactionView($companyId, $filters, $dateRangeKey, $startDate, $endDate, $displayPeriod);
        }

        return $this->buildSummaryView($companyId, $filters, $dateRangeKey, $startDate, $endDate, $displayPeriod);
    }

    private function buildSummaryView(
        ?int $companyId,
        array $filters,
        string $dateRangeKey,
        ?Carbon $startDate,
        ?Carbon $endDate,
        string $displayPeriod
    ): array {
        $bankAccountFilter = !empty($filters['bank_account_id']) ? (int) $filters['bank_account_id'] : null;
        $currencyFilter = $filters['currency'] ?? null;
        $statusFilter = strtolower(trim((string) ($filters['status'] ?? '')));
        $txnTypeFilter = strtolower(trim((string) ($filters['transaction_type'] ?? '')));
        $search = strtolower(trim((string) ($filters['search'] ?? '')));

        $accounts = collect();
        if (Schema::hasTable('accounts_bank_accounts')) {
            $accQ = $this->helper->scopeCompany(AccountsBankAccount::query(), $companyId)
                ->when($bankAccountFilter, fn (Builder $q) => $q->where('id', $bankAccountFilter))
                ->when($currencyFilter, fn (Builder $q) => $q->where('currency', $currencyFilter))
                ->orderByDesc('is_primary')
                ->orderBy('account_name');

            $accounts = $accQ->get();
        }

        $txnsByAccount = collect();
        if (Schema::hasTable('accounts_bank_transactions') && $accounts->isNotEmpty()) {
            $txnQ = $this->helper->scopeCompany(AccountsBankTransaction::query(), $companyId)
                ->whereIn('bank_account_id', $accounts->pluck('id')->all());
            $this->applyDateWindow($txnQ, 'transaction_date', $startDate, $endDate);
            if ($txnTypeFilter !== '' && in_array($txnTypeFilter, ['debit', 'credit'], true)) {
                $txnQ->whereRaw('LOWER(transaction_type) = ?', [$txnTypeFilter]);
            }

            $txnsByAccount = $txnQ->orderBy('transaction_date')->orderBy('id')->get()->groupBy('bank_account_id');
        }

        $currencies = [];
        $rows = $accounts->map(function (AccountsBankAccount $acc) use ($txnsByAccount, &$currencies) {
            $txns = $txnsByAccount->get($acc->id, collect());
            $currency = $acc->currency ?: \App\Models\RegionalSetting::getDefaultCurrency($acc->company_id ?? null);
            $currencies[$currency] = true;

            $matched = 0;
            $categorized = 0;
            $uncategorized = 0;
            $excluded = 0;
            $reconciledAmt = 0.0;
            $unreconciledAmt = 0.0;
            $signedTotal = 0.0;
            $latestRunningBalance = null;

            foreach ($txns as $txn) {
                $txnStatus = strtolower(trim((string) ($txn->status ?? 'uncategorized')));
                $signed = $this->signedTransactionAmount($txn);
                $signedTotal += $signed;

                if ($txn->running_balance !== null) {
                    $latestRunningBalance = (float) $txn->running_balance;
                }

                if ($txnStatus === 'matched') {
                    $matched++;
                    $reconciledAmt += $signed;
                } elseif ($txnStatus === 'categorized') {
                    $categorized++;
                    $reconciledAmt += $signed;
                } elseif ($txnStatus === 'excluded') {
                    $excluded++;
                } else {
                    $uncategorized++;
                    $unreconciledAmt += $signed;
                }
            }

            $totalCount = $txns->count();
            $activeCount = max(0, $totalCount - $excluded);
            $reconciledCount = $matched + $categorized;
            $reconciledPct = $activeCount > 0
                ? round(($reconciledCount / $activeCount) * 100, 2)
                : 100.0;

            $recStatus = match (true) {
                $activeCount === 0      => 'No Transactions',
                $uncategorized === 0    => 'Reconciled',
                $reconciledCount === 0  => 'Unreconciled',
                default                 => 'Partially Reconciled',
            };

            $closingBalance = $latestRunningBalance !== null ? $latestRunningBalance : $signedTotal;

            return [
                'bank_account_id'       => $acc->id,
                'account_name'          => $acc->account_name,
                'account_type'          => $acc->account_type ?: 'Bank',
                'bank_name'             => $acc->bank_name ?: '—',
                'account_number'        => $acc->account_number ?: '—',
                'currency'              => $currency,
                'total_transactions'    => $totalCount,
                'matched_count'         => $matched,
                'categorized_count'     => $categorized,
                'uncategorized_count'   => $uncategorized,
                'excluded_count'        => $excluded,
                'reconciled_amount'     => round($reconciledAmt, 2),
                'unreconciled_amount'   => round($unreconciledAmt, 2),
                'closing_balance'       => round($closingBalance, 2),
                'reconciliation_percent'=> $reconciledPct,
                'status'                => $recStatus,
            ];
        });

        if ($statusFilter !== '') {
            $rows = $rows->filter(function (array $r) use ($statusFilter) {
                return match ($statusFilter) {
                    'matched'       => $r['matched_count'] > 0,
                    'categorized'   => $r['categorized_count'] > 0,
                    'uncategorized' => $r['uncategorized_count'] > 0,
                    'excluded'      => $r['excluded_count'] > 0,
                    default         => strtolower($r['status']) === $statusFilter,
                };
            });
        }

        if ($search !== '') {
            $rows = $rows->filter(function (array $r) use ($search) {
                return str_contains(strtolower($r['account_name']), $search)
                    || str_contains(strtolower($r['bank_name']), $search)
                    || str_contains(strtolower($r['account_number']), $search)
                    || str_contains(strtolower($r['status']), $search);
            });
        }

        $columns = [
            ['key' => 'account_name',           'label' => 'ACCOUNT NAME',       'align' => 'left',  'format' => 'text'],
            ['key' => 'account_type',           'label' => 'TYPE',               'align' => 'left',  'format' => 'text'],
            ['key' => 'bank_name',              'label' => 'BANK NAME',          'align' => 'left',  'format' => 'text'],
            ['key' => 'total_transactions',     'label' => 'TRANSACTIONS',       'align' => 'right', 'format' => 'number'],
            ['key' => 'matched_count',          'label' => 'MATCHED',            'align' => 'right', 'format' => 'number'],
            ['key' => 'categorized_count',      'label' => 'CATEGORIZED',        'align' => 'right', 'format' => 'number'],
            ['key' => 'uncategorized_count',    'label' => 'UNCATEGORIZED',      'align' => 'right', 'format' => 'number'],
            ['key' => 'excluded_count',         'label' => 'EXCLUDED',           'align' => 'right', 'format' => 'number'],
            ['key' => 'reconciled_amount',      'label' => 'RECONCILED AMT',     'align' => 'right', 'format' => 'currency'],
            ['key' => 'unreconciled_amount',    'label' => 'UNRECONCILED AMT',   'align' => 'right', 'format' => 'currency'],
            ['key' => 'closing_balance',        'label' => 'CLOSING BALANCE',    'align' => 'right', 'format' => 'currency'],
            ['key' => 'reconciliation_percent', 'label' => 'RECONCILED %',       'align' => 'right', 'format' => 'percent'],
            ['key' => 'status',                 'label' => 'STATUS',             'align' => 'left',  'format' => 'text'],
        ];

        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'account_name', $filters['sort_dir'] ?? 'asc', [
            'account_name', 'total_transactions', 'matched_count', 'categorized_count',
            'uncategorized_count', 'reconciled_amount', 'unreconciled_amount', 'closing_balance', 'reconciliation_percent',
        ]);

        $totalTxns = (int) $rows->sum('total_transactions');
        $totalMatched = (int) $rows->sum('matched_count');
        $totalCategorized = (int) $rows->sum('categorized_count');
        $totalUncategorized = (int) $rows->sum('uncategorized_count');
        $totalExcluded = (int) $rows->sum('excluded_count');
        $activeTotal = max(0, $totalTxns - $totalExcluded);
        $overallPct = $activeTotal > 0 ? round((($totalMatched + $totalCategorized) / $activeTotal) * 100, 2) : 100.0;

        $summary = [
            'account_count'           => $rows->count(),
            'total_transactions'      => $totalTxns,
            'total_matched'           => $totalMatched,
            'total_categorized'       => $totalCategorized,
            'total_uncategorized'     => $totalUncategorized,
            'total_excluded'          => $totalExcluded,
            'total_reconciled_amount' => round((float) $rows->sum('reconciled_amount'), 2),
            'total_unreconciled_amount'=> round((float) $rows->sum('unreconciled_amount'), 2),
            'total_closing_balance'   => round((float) $rows->sum('closing_balance'), 2),
            'overall_reconciled_pct'  => $overallPct,
        ];

        $totalsRow = [
            'account_name'           => 'Total',
            'total_transactions'     => $totalTxns,
            'matched_count'          => $totalMatched,
            'categorized_count'      => $totalCategorized,
            'uncategorized_count'    => $totalUncategorized,
            'excluded_count'         => $totalExcluded,
            'reconciled_amount'      => $summary['total_reconciled_amount'],
            'unreconciled_amount'    => $summary['total_unreconciled_amount'],
            'closing_balance'        => $summary['total_closing_balance'],
            'reconciliation_percent' => $overallPct,
        ];

        $topChart = $rows->sortByDesc('total_transactions')->take(10)->values();
        $chartData = [
            'labels'   => $topChart->pluck('account_name')->all(),
            'datasets' => [
                [
                    'label' => 'Reconciled (Matched + Categorized)',
                    'data'  => $topChart->map(fn (array $r) => $r['matched_count'] + $r['categorized_count'])->all(),
                ],
                [
                    'label' => 'Uncategorized',
                    'data'  => $topChart->pluck('uncategorized_count')->all(),
                ],
            ],
        ];

        return $this->formatReportPayload(
            companyId: $companyId,
            reportKey: 'reconciliation-status',
            reportName: 'Reconciliation Status',
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate,
            displayPeriod: $displayPeriod,
            columns: $columns,
            rows: $rows->values()->all(),
            summary: $summary,
            totalsRow: $totalsRow,
            chartData: $chartData,
            meta: [
                'view'                 => 'summary',
                'currencies_used'      => array_keys($currencies),
                'has_mixed_currencies' => count($currencies) > 1,
            ]
        );
    }

    private function buildTransactionView(
        ?int $companyId,
        array $filters,
        string $dateRangeKey,
        ?Carbon $startDate,
        ?Carbon $endDate,
        string $displayPeriod
    ): array {
        $bankAccountFilter = !empty($filters['bank_account_id']) ? (int) $filters['bank_account_id'] : null;
        $currencyFilter = $filters['currency'] ?? null;
        $statusFilter = strtolower(trim((string) ($filters['status'] ?? '')));
        $txnTypeFilter = strtolower(trim((string) ($filters['transaction_type'] ?? '')));
        $search = strtolower(trim((string) ($filters['search'] ?? '')));

        $rows = collect();
        $currencies = [];
        $sections = [
            'matched'       => ['count' => 0, 'amount' => 0.0],
            'categorized'   => ['count' => 0, 'amount' => 0.0],
            'uncategorized' => ['count' => 0, 'amount' => 0.0],
            'excluded'      => ['count' => 0, 'amount' => 0.0],
        ];

        if (Schema::hasTable('accounts_bank_transactions')) {
            $txnQ = $this->helper->scopeCompany(AccountsBankTransaction::with('bankAccount'), $companyId);
            $this->applyDateWindow($txnQ, 'transaction_date', $startDate, $endDate);

            if ($bankAccountFilter) {
                $txnQ->where('bank_account_id', $bankAccountFilter);
            }
            if ($currencyFilter) {
                $txnQ->where('currency', $currencyFilter);
            }
            if ($statusFilter !== '' && $statusFilter !== 'all') {
                $txnQ->whereRaw('LOWER(status) = ?', [$statusFilter]);
            }
            if ($txnTypeFilter !== '' && in_array($txnTypeFilter, ['debit', 'credit'], true)) {
                $txnQ->whereRaw('LOWER(transaction_type) = ?', [$txnTypeFilter]);
            }

            foreach ($txnQ->orderByDesc('transaction_date')->orderByDesc('id')->get() as $txn) {
                $txnStatus = strtolower(trim((string) ($txn->status ?? 'uncategorized')));
                $signed = $this->signedTransactionAmount($txn);
                $currency = $txn->currency ?: ($txn->bankAccount?->currency ?: \App\Models\RegionalSetting::getDefaultCurrency($txn->company_id ?? null));

                $row = [
                    'transaction_id'   => $txn->id,
                    'bank_account_id'  => $txn->bank_account_id,
                    'transaction_date' => $txn->transaction_date ? Carbon::parse($txn->transaction_date)->format('Y-m-d') : null,
                    'account_name'     => $txn->bankAccount?->account_name ?: '—',
                    'description'      => $txn->description ?: '—',
                    'reference_number' => $txn->reference_number ?: '—',
                    'transaction_type' => ucfirst(strtolower((string) ($txn->transaction_type ?? 'debit'))),
                    'amount'           => round($signed, 2),
                    'running_balance'  => $txn->running_balance !== null ? round((float) $txn->running_balance, 2) : null,
                    'status'           => ucfirst($txnStatus),
                    'matched_type'     => $txn->matched_type ? class_basename($txn->matched_type) : '—',
                    'currency'         => $currency,
                ];

                if ($search !== '' && !str_contains(strtolower($row['account_name']), $search)
                    && !str_contains(strtolower($row['description']), $search)
                    && !str_contains(strtolower($row['reference_number']), $search)
                    && !str_contains(strtolower($row['status']), $search)) {
                    continue;
                }

                $bucket = array_key_exists($txnStatus, $sections) ? $txnStatus : 'uncategorized';
                $sections[$bucket]['count']++;
                $sections[$bucket]['amount'] = round($sections[$bucket]['amount'] + $signed, 2);

                $currencies[$currency] = true;
                $rows->push($row);
            }
        }

        $columns = [
            ['key' => 'transaction_date', 'label' => 'DATE',            'align' => 'left',  'format' => 'text'],
            ['key' => 'account_name',     'label' => 'BANK ACCOUNT',    'align' => 'left',  'format' => 'text'],
            ['key' => 'description',      'label' => 'DESCRIPTION',     'align' => 'left',  'format' => 'text'],
            ['key' => 'reference_number', 'label' => 'REFERENCE#',      'align' => 'left',  'format' => 'text'],
            ['key' => 'transaction_type', 'label' => 'TYPE',            'align' => 'left',  'format' => 'text'],
            ['key' => 'amount',           'label' => 'AMOUNT',          'align' => 'right', 'format' => 'currency'],
            ['key' => 'running_balance',  'label' => 'RUNNING BALANCE', 'align' => 'right', 'format' => 'currency'],
            ['key' => 'status',           'label' => 'STATUS',          'align' => 'left',  'format' => 'text'],
            ['key' => 'matched_type',     'label' => 'MATCHED WITH',    'align' => 'left',  'format' => 'text'],
        ];

        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'transaction_date', $filters['sort_dir'] ?? 'desc', [
            'transaction_date', 'account_name', 'transaction_type', 'amount', 'running_balance', 'status',
        ]);

        $totalAmount = round((float) $rows->sum('amount'), 2);
        $summary = [
            'transaction_count' => $rows->count(),
            'total_amount'      => $totalAmount,
            'sections'          => $sections,
        ];

        $totalsRow = [
            'transaction_date' => 'Total',
            'amount'           => $totalAmount,
        ];

        $chartData = [
            'labels'   => ['Matched', 'Categorized', 'Uncategorized', 'Excluded'],
            'datasets' => [
                [
                    'label' => 'Transactions',
                    'data'  => [
                        $sections['matched']['count'],
                        $sections['categorized']['count'],
                        $sections['uncategorized']['count'],
                        $sections['excluded']['count'],
                    ],
                ],
            ],
        ];

        return $this->formatReportPayload(
            companyId: $companyId,
            reportKey: 'reconciliation-status',
            reportName: 'Reconciliation Status',
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate,
            displayPeriod: $displayPeriod,
            columns: $columns,
            rows: $rows->values()->all(),
            summary: $summary,
            totalsRow: $totalsRow,
            chartData: $chartData,
            meta: [
                'view'                 => 'transactions',
                'sections'             => $sections,
                'currencies_used'      => array_keys($currencies),
                'has_mixed_currencies' => count($currencies) > 1,
            ]
        );
    }

    /* =====================================================================
     * Shared Helpers
     * ===================================================================== */

    private function signedTransactionAmount(AccountsBankTransaction $txn): float
    {
        $amount = (float) $txn->amount;
        $type = strtolower(trim((string) ($txn->transaction_type ?? 'debit')));

        return $type === 'credit' ? $amount : -$amount;
    }

    private function applyDateWindow(Builder $query, string $column, ?Carbon $startDate, ?Carbon $endDate): void
    {
        if ($startDate) {
            $query->whereDate($column, '>=', $startDate->toDateString());
        }
        if ($endDate) {
            $query->whereDate($column, '<=', $endDate->toDateString());
        }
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
            return ['custom', $from, $to, 'From ' . $from->format('d/m/Y') . ' To ' . $to->format('d/m/Y')];
        }

        $fyStart = $this->helper->fiscalYearStartFor($now, 4);
        $fyEnd = $this->helper->fiscalYearEndFor($now, 4);

        [$start, $end] = match ($key) {
            'today'                               => [$now->copy(), $now->copy()],
            'yesterday'                           => [$now->copy()->subDay(), $now->copy()->subDay()],
            'this_week'                           => [$now->copy()->startOfWeek(), $now->copy()->endOfWeek()],
            'previous_week', 'last_week'          => [$now->copy()->subWeek()->startOfWeek(), $now->copy()->subWeek()->endOfWeek()],
            'this_month'                          => [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()],
            'previous_month', 'last_month'        => [$now->copy()->subMonthNoOverflow()->startOfMonth(), $now->copy()->subMonthNoOverflow()->endOfMonth()],
            'this_quarter'                        => [$now->copy()->startOfQuarter(), $now->copy()->endOfQuarter()],
            'previous_quarter', 'last_quarter'    => [$now->copy()->subQuarterNoOverflow()->startOfQuarter(), $now->copy()->subQuarterNoOverflow()->endOfQuarter()],
            'previous_year', 'last_year'          => [$fyStart->copy()->subYear(), $fyEnd->copy()->subYear()],
            default                               => [$fyStart, $fyEnd],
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

    private function formatReportPayload(
        ?int $companyId,
        string $reportKey,
        string $reportName,
        string $dateRangeKey,
        ?Carbon $startDate,
        ?Carbon $endDate,
        string $displayPeriod,
        array $columns,
        array $rows,
        array $summary,
        array $totalsRow,
        array $chartData,
        array $meta = []
    ): array {
        $companyName = 'All Companies';
        if ($companyId && Schema::hasTable('companies')) {
            $companyName = Company::find($companyId)?->name ?? $companyName;
        }

        return [
            'report' => [
                'key'            => $reportKey,
                'name'           => $reportName,
                'category'       => 'Banking',
                'company_name'   => $companyName,
                'date_range'     => $dateRangeKey,
                'date_from'      => $startDate?->toDateString(),
                'date_to'        => $endDate?->toDateString(),
                'display_period' => $displayPeriod,
                'base_currency'  => \App\Models\RegionalSetting::getDefaultCurrency($companyId),
            ],
            'columns'    => $columns,
            'summary'    => $summary,
            'totals_row' => $totalsRow,
            'chart_data' => $chartData,
            'rows'       => $rows,
            'meta'       => $meta,
        ];
    }
}
