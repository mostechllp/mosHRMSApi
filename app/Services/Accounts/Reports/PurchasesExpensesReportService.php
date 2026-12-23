<?php

namespace App\Services\Accounts\Reports;

use App\Models\AccountsBill;
use App\Models\AccountsChartOfAccount;
use App\Models\AccountsCustomer;
use App\Models\AccountsExpense;
use App\Models\AccountsItem;
use App\Models\AccountsManualJournalLine;
use App\Models\AccountsVendor;
use App\Models\AccountsVendorCredit;
use App\Models\Company;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Zoho Books-aligned Purchases and Expenses Reports Engine:
 * - Purchases by Vendor
 * - Purchases by Item
 * - Expense Details
 * - Expenses by Category
 */
class PurchasesExpensesReportService
{
    public const DATE_RANGES = SalesReportService::DATE_RANGES;
    public const COMPARE_WITH_OPTIONS = SalesReportService::COMPARE_WITH_OPTIONS;

    public const EXPENSE_STATUS_OPTIONS = [
        ['value' => 'Paid',         'label' => 'Paid'],
        ['value' => 'Draft',        'label' => 'Draft'],
        ['value' => 'Unbilled',     'label' => 'Unbilled'],
        ['value' => 'Invoiced',     'label' => 'Invoiced'],
        ['value' => 'Billable',     'label' => 'Billable'],
        ['value' => 'Non-Billable', 'label' => 'Non-Billable'],
    ];

    public const CATEGORY_FILTER_BY_OPTIONS = [
        ['value' => 'expenses_only',    'label' => 'Expenses Only'],
        ['value' => 'all_transactions', 'label' => 'All Expense Transactions (Expenses, Bills & Journals)'],
    ];

    private const EXCLUDED_STATUSES = ['draft', 'void', 'cancelled'];

    public function __construct(private readonly BusinessOverviewDataHelper $helper)
    {
    }

    /**
     * Shared filter dropdown options for all Purchases and Expenses reports.
     */
    public function formOptions(?int $companyId): array
    {
        $vendors = collect();
        if (Schema::hasTable('accounts_vendors')) {
            $vendors = $this->helper->scopeCompany(AccountsVendor::query(), $companyId)
                ->orderBy('display_name')
                ->get(['id', 'display_name', 'company_name', 'first_name', 'last_name', 'name'])
                ->map(fn (AccountsVendor $v) => [
                    'id'   => $v->id,
                    'name' => $this->resolveVendorDisplayName($v),
                ])
                ->filter(fn (array $v) => $v['name'] !== '')
                ->values();
        }

        $customers = collect();
        if (Schema::hasTable('accounts_customers')) {
            $customers = $this->helper->scopeCompany(AccountsCustomer::query(), $companyId)
                ->orderBy('display_name')
                ->get(['id', 'display_name', 'company_name', 'first_name', 'last_name'])
                ->map(fn (AccountsCustomer $c) => [
                    'id'   => $c->id,
                    'name' => trim((string) ($c->display_name ?: $c->company_name ?: trim(($c->first_name ?? '') . ' ' . ($c->last_name ?? '')))),
                ])
                ->filter(fn (array $c) => $c['name'] !== '')
                ->values();
        }

        $items = collect();
        if (Schema::hasTable('accounts_items')) {
            $items = $this->helper->scopeCompany(AccountsItem::query(), $companyId)
                ->orderBy('name')
                ->get(['id', 'name', 'type', 'usage_unit'])
                ->map(fn (AccountsItem $i) => [
                    'id'         => $i->id,
                    'name'       => $i->name,
                    'type'       => $i->type,
                    'usage_unit' => $i->usage_unit,
                ])
                ->values();
        }

        $expenseAccounts = collect();
        if (Schema::hasTable('accounts_chart_of_accounts')) {
            $expenseAccounts = $this->helper->scopeCompany(AccountsChartOfAccount::query(), $companyId)
                ->whereRaw('LOWER(account_category) = ?', ['expense'])
                ->orderBy('account_name')
                ->pluck('account_name')
                ->filter()
                ->unique()
                ->values();
        }
        if (Schema::hasTable('accounts_expenses')) {
            $fromExpenses = $this->helper->scopeCompany(AccountsExpense::query(), $companyId)
                ->whereNotNull('expense_account')
                ->distinct()
                ->pluck('expense_account')
                ->filter();
            $expenseAccounts = $expenseAccounts->merge($fromExpenses)->unique()->sort()->values();
        }

        $paidThroughAccounts = [];
        $currencies = ['INR', 'USD', 'EUR', 'GBP', 'AED', 'SAR', 'JPY', 'RUB', 'CNY'];
        if (Schema::hasTable('accounts_expenses')) {
            $paidThroughAccounts = $this->helper->scopeCompany(AccountsExpense::query(), $companyId)
                ->whereNotNull('paid_through')
                ->distinct()
                ->pluck('paid_through')
                ->filter()
                ->values()
                ->all();

            $expCurrencies = $this->helper->scopeCompany(AccountsExpense::query(), $companyId)
                ->whereNotNull('currency')
                ->distinct()
                ->pluck('currency')
                ->filter()
                ->values()
                ->all();
            $currencies = array_values(array_unique(array_merge($currencies, $expCurrencies)));
        }

        return [
            'date_ranges'             => self::DATE_RANGES,
            'compare_with_options'    => self::COMPARE_WITH_OPTIONS,
            'expense_statuses'        => self::EXPENSE_STATUS_OPTIONS,
            'category_filter_options' => self::CATEGORY_FILTER_BY_OPTIONS,
            'vendors'                 => $vendors,
            'customers'               => $customers,
            'items'                   => $items,
            'expense_accounts'        => $expenseAccounts->all(),
            'paid_through_accounts'   => $paidThroughAccounts,
            'currencies'              => $currencies,
            'base_currency'           => \App\Models\RegionalSetting::getDefaultCurrency($companyId),
        ];
    }

    /* =====================================================================
     * 1. Purchases by Vendor
     * ===================================================================== */

    public function purchasesByVendor(?int $companyId, array $filters): array
    {
        [$dateRangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'this_month',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        $compareWith = $filters['compare_with'] ?? 'none';
        $current = $this->aggregatePurchasesByVendor($companyId, $startDate, $endDate, $filters);
        $rows = $current['rows'];
        $summary = $current['summary'];

        $columns = [
            ['key' => 'vendor_name',         'label' => 'VENDOR NAME',         'align' => 'left',  'format' => 'text'],
            ['key' => 'expense_count',       'label' => 'EXPENSE COUNT',       'align' => 'right', 'format' => 'number'],
            ['key' => 'bill_count',          'label' => 'BILL COUNT',          'align' => 'right', 'format' => 'number'],
            ['key' => 'vendor_credit_count', 'label' => 'VENDOR CREDIT COUNT', 'align' => 'right', 'format' => 'number'],
            ['key' => 'journal_count',       'label' => 'JOURNAL COUNT',       'align' => 'right', 'format' => 'number'],
            ['key' => 'amount',              'label' => 'AMOUNT',              'align' => 'right', 'format' => 'currency'],
            ['key' => 'amount_with_tax',     'label' => 'AMOUNT WITH TAX',     'align' => 'right', 'format' => 'currency'],
        ];

        $previousPeriod = null;
        if ($compareWith !== 'none' && $startDate && $endDate) {
            [$prevStart, $prevEnd] = $this->resolveComparisonWindow($startDate, $endDate, $compareWith);
            $previousPeriod = [
                'date_from' => $prevStart->toDateString(),
                'date_to'   => $prevEnd->toDateString(),
            ];
            $prev = $this->aggregatePurchasesByVendor($companyId, $prevStart, $prevEnd, $filters);
            [$rows, $summary, $columns] = $this->mergeComparisonColumns(
                $rows,
                $summary,
                $columns,
                $prev['rows'],
                (float) ($prev['summary']['total_amount'] ?? 0.0),
                (float) ($prev['summary']['total_amount_with_tax'] ?? 0.0),
                'amount',
                'amount_with_tax'
            );
        }

        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'amount', $filters['sort_dir'] ?? 'desc', [
            'vendor_name', 'expense_count', 'bill_count', 'vendor_credit_count', 'journal_count',
            'amount', 'amount_with_tax', 'previous_amount', 'variance',
        ]);

        $topChart = $rows->sortByDesc('amount')->take(10)->values();
        $chartData = [
            'labels'   => $topChart->pluck('vendor_name')->all(),
            'datasets' => [
                ['label' => 'Amount',          'data' => $topChart->pluck('amount')->all()],
                ['label' => 'Amount with Tax', 'data' => $topChart->pluck('amount_with_tax')->all()],
            ],
        ];

        $totalsRow = [
            'vendor_name'         => 'Total',
            'expense_count'       => $summary['total_expense_count'],
            'bill_count'          => $summary['total_bill_count'],
            'vendor_credit_count' => $summary['total_vendor_credit_count'],
            'journal_count'       => $summary['total_journal_count'],
            'amount'              => $summary['total_amount'],
            'amount_with_tax'     => $summary['total_amount_with_tax'],
        ];
        if (isset($summary['previous_total_amount'])) {
            $totalsRow['previous_amount'] = $summary['previous_total_amount'];
            $totalsRow['variance'] = $summary['variance'];
            $totalsRow['variance_percent'] = $summary['variance_percent'];
        }

        return $this->formatReportPayload(
            companyId: $companyId,
            reportKey: 'purchases-by-vendor',
            reportName: 'Purchases by Vendor',
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate,
            displayPeriod: $displayPeriod,
            columns: $columns,
            rows: $rows->map(fn (array $r) => collect($r)->except('group_key')->all())->values()->all(),
            summary: $summary,
            totalsRow: $totalsRow,
            chartData: $chartData,
            meta: [
                'compare_with'         => $compareWith,
                'previous_period'      => $previousPeriod,
                'currencies_used'      => $current['currencies'],
                'has_mixed_currencies' => count($current['currencies']) > 1,
            ]
        );
    }

    /* =====================================================================
     * 2. Purchases by Item
     * ===================================================================== */

    public function purchasesByItem(?int $companyId, array $filters): array
    {
        [$dateRangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'this_month',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        $compareWith = $filters['compare_with'] ?? 'none';
        $current = $this->aggregatePurchasesByItem($companyId, $startDate, $endDate, $filters);
        $rows = $current['rows'];
        $summary = $current['summary'];

        $columns = [
            ['key' => 'item_name',          'label' => 'ITEM NAME',          'align' => 'left',  'format' => 'text'],
            ['key' => 'usage_unit',         'label' => 'USAGE UNIT',         'align' => 'left',  'format' => 'text'],
            ['key' => 'quantity_purchased', 'label' => 'QUANTITY PURCHASED', 'align' => 'right', 'format' => 'number'],
            ['key' => 'amount',             'label' => 'AMOUNT',             'align' => 'right', 'format' => 'currency'],
            ['key' => 'amount_with_tax',    'label' => 'AMOUNT WITH TAX',    'align' => 'right', 'format' => 'currency'],
            ['key' => 'average_price',      'label' => 'AVERAGE PRICE',      'align' => 'right', 'format' => 'currency'],
        ];

        $previousPeriod = null;
        if ($compareWith !== 'none' && $startDate && $endDate) {
            [$prevStart, $prevEnd] = $this->resolveComparisonWindow($startDate, $endDate, $compareWith);
            $previousPeriod = [
                'date_from' => $prevStart->toDateString(),
                'date_to'   => $prevEnd->toDateString(),
            ];
            $prev = $this->aggregatePurchasesByItem($companyId, $prevStart, $prevEnd, $filters);
            [$rows, $summary, $columns] = $this->mergeComparisonColumns(
                $rows,
                $summary,
                $columns,
                $prev['rows'],
                (float) ($prev['summary']['total_amount'] ?? 0.0),
                (float) ($prev['summary']['total_amount_with_tax'] ?? 0.0),
                'amount',
                'amount_with_tax'
            );
        }

        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'amount', $filters['sort_dir'] ?? 'desc', [
            'item_name', 'quantity_purchased', 'amount', 'amount_with_tax', 'average_price', 'previous_amount', 'variance',
        ]);

        $topChart = $rows->sortByDesc('amount')->take(10)->values();
        $chartData = [
            'labels'   => $topChart->pluck('item_name')->all(),
            'datasets' => [
                ['label' => 'Amount',          'data' => $topChart->pluck('amount')->all()],
                ['label' => 'Amount with Tax', 'data' => $topChart->pluck('amount_with_tax')->all()],
            ],
        ];

        $totalsRow = [
            'item_name'          => 'Total',
            'usage_unit'         => '',
            'quantity_purchased' => $summary['total_quantity'],
            'amount'             => $summary['total_amount'],
            'amount_with_tax'    => $summary['total_amount_with_tax'],
            'average_price'      => $summary['overall_average_price'],
        ];
        if (isset($summary['previous_total_amount'])) {
            $totalsRow['previous_amount'] = $summary['previous_total_amount'];
            $totalsRow['variance'] = $summary['variance'];
            $totalsRow['variance_percent'] = $summary['variance_percent'];
        }

        return $this->formatReportPayload(
            companyId: $companyId,
            reportKey: 'purchases-by-item',
            reportName: 'Purchases by Item',
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate,
            displayPeriod: $displayPeriod,
            columns: $columns,
            rows: $rows->map(fn (array $r) => collect($r)->except('group_key')->all())->values()->all(),
            summary: $summary,
            totalsRow: $totalsRow,
            chartData: $chartData,
            meta: [
                'compare_with'         => $compareWith,
                'previous_period'      => $previousPeriod,
                'currencies_used'      => $current['currencies'],
                'has_mixed_currencies' => count($current['currencies']) > 1,
            ]
        );
    }

    /* =====================================================================
     * 3. Expense Details
     * ===================================================================== */

    public function expenseDetails(?int $companyId, array $filters): array
    {
        [$dateRangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'this_month',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        $rows = collect();
        $currencies = [];
        $statusFilter = trim((string) ($filters['status'] ?? ''));

        if (Schema::hasTable('accounts_expenses')) {
            $query = $this->helper->scopeCompany(AccountsExpense::with(['vendor', 'customer', 'items']), $companyId);
            $this->applyDateWindow($query, 'expense_date', $startDate, $endDate);

            if ($statusFilter !== '' && strtolower($statusFilter) !== 'all') {
                $lowerStatus = strtolower($statusFilter);
                if ($lowerStatus === 'billable') {
                    $query->where('is_billable', true);
                } elseif ($lowerStatus === 'non-billable') {
                    $query->where('is_billable', false);
                } else {
                    $query->whereRaw('LOWER(status) = ?', [$lowerStatus]);
                }
            } else {
                $this->excludeDrafts($query);
            }

            if (!empty($filters['vendor_id'])) {
                $query->where('vendor_id', (int) $filters['vendor_id']);
            }
            if (!empty($filters['customer_id'])) {
                $query->where('customer_id', (int) $filters['customer_id']);
            }
            if (!empty($filters['paid_through'])) {
                $query->where('paid_through', $filters['paid_through']);
            }
            if (!empty($filters['currency'])) {
                $query->where('currency', $filters['currency']);
            }

            $expenses = $query->orderByDesc('expense_date')->orderByDesc('id')->get();
            $accountFilter = strtolower(trim((string) ($filters['expense_account'] ?? '')));
            $search = strtolower(trim((string) ($filters['search'] ?? '')));

            foreach ($expenses as $expense) {
                $vendorName = $this->resolveExpenseVendorName($expense);
                $customerName = $expense->customer?->display_name
                    ?: ($expense->customer_name ?: '—');
                $currency = $expense->currency ?: \App\Models\RegionalSetting::getDefaultCurrency();
                $statusLabel = $this->resolveExpenseStatusLabel($expense);
                $expDate = $expense->expense_date ? Carbon::parse($expense->expense_date)->format('Y-m-d') : null;

                $lineEntries = ($expense->expense_type === 'itemized' && $expense->items->isNotEmpty())
                    ? $expense->items->map(fn ($item) => [
                        'expense_account' => $item->expense_account ?: ($expense->expense_account ?: 'Uncategorized'),
                        'description'     => $item->description ?: ($expense->notes ?? ''),
                        'amount'          => (float) $item->amount,
                    ])
                    : collect([[
                        'expense_account' => $expense->expense_account ?: 'Uncategorized',
                        'description'     => $expense->notes ?? '',
                        'amount'          => (float) $expense->amount,
                    ]]);

                foreach ($lineEntries as $entry) {
                    if ($accountFilter !== '' && strtolower($entry['expense_account']) !== $accountFilter) {
                        continue;
                    }

                    $row = [
                        'expense_id'      => $expense->id,
                        'expense_date'    => $expDate,
                        'expense_account' => $entry['expense_account'],
                        'vendor_name'     => $vendorName,
                        'paid_through'    => $expense->paid_through ?: '—',
                        'customer_name'   => $customerName,
                        'invoice_number'  => $expense->invoice_number ?: '—',
                        'project'         => $expense->project ?: '—',
                        'status'          => $statusLabel,
                        'tax_amount'      => 0.0,
                        'amount'          => round($entry['amount'], 2),
                        'amount_with_tax' => round($entry['amount'], 2),
                        'currency'        => $currency,
                    ];

                    if ($search !== '' && !$this->rowMatchesSearch($row, $search, [
                        'expense_account', 'vendor_name', 'paid_through', 'customer_name', 'invoice_number', 'status', 'project',
                    ])) {
                        continue;
                    }

                    $currencies[$currency] = true;
                    $rows->push($row);
                }
            }
        }

        $columns = [
            ['key' => 'expense_date',    'label' => 'DATE',            'align' => 'left',  'format' => 'text'],
            ['key' => 'expense_account', 'label' => 'EXPENSE ACCOUNT', 'align' => 'left',  'format' => 'text'],
            ['key' => 'vendor_name',     'label' => 'VENDOR NAME',     'align' => 'left',  'format' => 'text'],
            ['key' => 'paid_through',    'label' => 'PAID THROUGH',    'align' => 'left',  'format' => 'text'],
            ['key' => 'customer_name',   'label' => 'CUSTOMER NAME',   'align' => 'left',  'format' => 'text'],
            ['key' => 'invoice_number',  'label' => 'REFERENCE#',      'align' => 'left',  'format' => 'text'],
            ['key' => 'status',          'label' => 'STATUS',          'align' => 'left',  'format' => 'text'],
            ['key' => 'tax_amount',      'label' => 'TAX AMOUNT',      'align' => 'right', 'format' => 'currency'],
            ['key' => 'amount',          'label' => 'AMOUNT',          'align' => 'right', 'format' => 'currency'],
            ['key' => 'amount_with_tax', 'label' => 'AMOUNT WITH TAX', 'align' => 'right', 'format' => 'currency'],
        ];

        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'expense_date', $filters['sort_dir'] ?? 'desc', [
            'expense_date', 'expense_account', 'vendor_name', 'paid_through', 'customer_name', 'status', 'amount', 'amount_with_tax',
        ]);

        $totalAmount = round((float) $rows->sum('amount'), 2);
        $totalTax = round((float) $rows->sum('tax_amount'), 2);
        $totalWithTax = round((float) $rows->sum('amount_with_tax'), 2);

        $summary = [
            'expense_count'         => $rows->count(),
            'total_tax'             => $totalTax,
            'total_amount'          => $totalAmount,
            'total_amount_with_tax' => $totalWithTax,
        ];

        $totalsRow = [
            'expense_date'    => 'Total',
            'tax_amount'      => $totalTax,
            'amount'          => $totalAmount,
            'amount_with_tax' => $totalWithTax,
        ];

        return $this->formatReportPayload(
            companyId: $companyId,
            reportKey: 'expense-details',
            reportName: 'Expense Details',
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate,
            displayPeriod: $displayPeriod,
            columns: $columns,
            rows: $rows->values()->all(),
            summary: $summary,
            totalsRow: $totalsRow,
            chartData: ['labels' => [], 'datasets' => []],
            meta: [
                'currencies_used'      => array_keys($currencies),
                'has_mixed_currencies' => count($currencies) > 1,
            ]
        );
    }

    /* =====================================================================
     * 4. Expenses by Category
     * ===================================================================== */

    public function expensesByCategory(?int $companyId, array $filters): array
    {
        [$dateRangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'this_month',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        $compareWith = $filters['compare_with'] ?? 'none';
        $filterBy = $filters['filter_by'] ?? 'expenses_only';

        $current = $this->aggregateExpensesByCategory($companyId, $startDate, $endDate, $filters, $filterBy);
        $rows = $current['rows'];
        $summary = $current['summary'];

        $columns = [
            ['key' => 'category_name',       'label' => 'CATEGORY NAME',   'align' => 'left',  'format' => 'text'],
            ['key' => 'expense_count',       'label' => 'EXPENSE COUNT',   'align' => 'right', 'format' => 'number'],
            ['key' => 'amount',              'label' => 'AMOUNT',          'align' => 'right', 'format' => 'currency'],
            ['key' => 'amount_with_tax',     'label' => 'AMOUNT WITH TAX', 'align' => 'right', 'format' => 'currency'],
            ['key' => 'percentage_of_total', 'label' => '% OF TOTAL',      'align' => 'right', 'format' => 'percent'],
        ];

        $previousPeriod = null;
        if ($compareWith !== 'none' && $startDate && $endDate) {
            [$prevStart, $prevEnd] = $this->resolveComparisonWindow($startDate, $endDate, $compareWith);
            $previousPeriod = [
                'date_from' => $prevStart->toDateString(),
                'date_to'   => $prevEnd->toDateString(),
            ];
            $prev = $this->aggregateExpensesByCategory($companyId, $prevStart, $prevEnd, $filters, $filterBy);
            [$rows, $summary, $columns] = $this->mergeComparisonColumns(
                $rows,
                $summary,
                $columns,
                $prev['rows'],
                (float) ($prev['summary']['total_amount'] ?? 0.0),
                (float) ($prev['summary']['total_amount_with_tax'] ?? 0.0),
                'amount',
                'amount_with_tax'
            );
        }

        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'amount', $filters['sort_dir'] ?? 'desc', [
            'category_name', 'expense_count', 'amount', 'amount_with_tax', 'percentage_of_total', 'previous_amount', 'variance',
        ]);

        $topChart = $rows->sortByDesc('amount')->take(10)->values();
        $chartData = [
            'labels'   => $topChart->pluck('category_name')->all(),
            'datasets' => [
                ['label' => 'Amount',          'data' => $topChart->pluck('amount')->all()],
                ['label' => 'Amount with Tax', 'data' => $topChart->pluck('amount_with_tax')->all()],
            ],
        ];

        $totalsRow = [
            'category_name'       => 'Total',
            'expense_count'       => $summary['total_expense_count'],
            'amount'              => $summary['total_amount'],
            'amount_with_tax'     => $summary['total_amount_with_tax'],
            'percentage_of_total' => $summary['total_amount'] > 0 ? 100.0 : 0.0,
        ];
        if (isset($summary['previous_total_amount'])) {
            $totalsRow['previous_amount'] = $summary['previous_total_amount'];
            $totalsRow['variance'] = $summary['variance'];
            $totalsRow['variance_percent'] = $summary['variance_percent'];
        }

        return $this->formatReportPayload(
            companyId: $companyId,
            reportKey: 'expenses-by-category',
            reportName: 'Expenses by Category',
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate,
            displayPeriod: $displayPeriod,
            columns: $columns,
            rows: $rows->map(fn (array $r) => collect($r)->except('group_key')->all())->values()->all(),
            summary: $summary,
            totalsRow: $totalsRow,
            chartData: $chartData,
            meta: [
                'compare_with'         => $compareWith,
                'previous_period'      => $previousPeriod,
                'filter_by'            => $filterBy,
                'currencies_used'      => $current['currencies'],
                'has_mixed_currencies' => count($current['currencies']) > 1,
            ]
        );
    }

    /* =====================================================================
     * Aggregation Engines
     * ===================================================================== */

    private function aggregatePurchasesByVendor(
        ?int $companyId,
        ?Carbon $startDate,
        ?Carbon $endDate,
        array $filters
    ): array {
        $groups = [];
        $currencies = [];
        $vendorFilter = !empty($filters['vendor_id']) ? (int) $filters['vendor_id'] : null;
        $currencyFilter = $filters['currency'] ?? null;

        $ensureGroup = function (string $key, ?int $vendorId, string $name) use (&$groups): void {
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'group_key'           => $key,
                    'vendor_id'           => $vendorId,
                    'vendor_name'         => $name,
                    'expense_count'       => 0,
                    'bill_count'          => 0,
                    'vendor_credit_count' => 0,
                    'journal_count'       => 0,
                    'amount'              => 0.0,
                    'amount_with_tax'     => 0.0,
                ];
            }
        };

        // 1. Expenses
        if (Schema::hasTable('accounts_expenses')) {
            $expQ = $this->helper->scopeCompany(AccountsExpense::with('vendor'), $companyId);
            $this->excludeDrafts($expQ);
            $this->applyDateWindow($expQ, 'expense_date', $startDate, $endDate);
            if ($vendorFilter) {
                $expQ->where('vendor_id', $vendorFilter);
            }
            if ($currencyFilter) {
                $expQ->where('currency', $currencyFilter);
            }

            foreach ($expQ->get() as $exp) {
                [$gKey, $vId, $vName] = $this->resolveVendorGroup($exp->vendor_id, $exp->vendor, $exp->vendor_name);
                $ensureGroup($gKey, $vId, $vName);
                $amt = (float) $exp->amount;
                $groups[$gKey]['expense_count']++;
                $groups[$gKey]['amount'] += $amt;
                $groups[$gKey]['amount_with_tax'] += $amt;
                $currencies[$exp->currency ?: \App\Models\RegionalSetting::getDefaultCurrency()] = true;
            }
        }

        // 2. Bills (non-Draft/Void/Cancelled)
        if (Schema::hasTable('accounts_bills')) {
            $billQ = $this->helper->scopeCompany(AccountsBill::with('vendor'), $companyId);
            $this->excludeDrafts($billQ);
            $this->applyDateWindow($billQ, 'bill_date', $startDate, $endDate);
            if ($vendorFilter) {
                $billQ->where('vendor_id', $vendorFilter);
            }
            if ($currencyFilter) {
                $billQ->where('currency', $currencyFilter);
            }

            foreach ($billQ->get() as $bill) {
                [$gKey, $vId, $vName] = $this->resolveVendorGroup($bill->vendor_id, $bill->vendor, $bill->vendor_name);
                $ensureGroup($gKey, $vId, $vName);
                $net = (float) ($bill->subtotal ?: ((float) $bill->total - (float) ($bill->tax_total ?? 0))) - (float) ($bill->discount_amount ?? 0);
                $gross = (float) $bill->total;
                $groups[$gKey]['bill_count']++;
                $groups[$gKey]['amount'] += $net;
                $groups[$gKey]['amount_with_tax'] += $gross;
                $currencies[$bill->currency ?: \App\Models\RegionalSetting::getDefaultCurrency()] = true;
            }
        }

        // 3. Vendor Credits (subtracted)
        if (Schema::hasTable('accounts_vendor_credits')) {
            $vcQ = $this->helper->scopeCompany(AccountsVendorCredit::with('vendor'), $companyId);
            $this->excludeDrafts($vcQ);
            $this->applyDateWindow($vcQ, 'vendor_credit_date', $startDate, $endDate);
            if ($vendorFilter) {
                $vcQ->where('vendor_id', $vendorFilter);
            }
            if ($currencyFilter) {
                $vcQ->where('currency', $currencyFilter);
            }

            foreach ($vcQ->get() as $vc) {
                [$gKey, $vId, $vName] = $this->resolveVendorGroup($vc->vendor_id, $vc->vendor, $vc->vendor_name);
                $ensureGroup($gKey, $vId, $vName);
                $net = (float) ($vc->subtotal ?: ((float) $vc->total - (float) ($vc->tax_amount ?? 0))) - (float) ($vc->discount_amount ?? 0);
                $gross = (float) $vc->total;
                $groups[$gKey]['vendor_credit_count']++;
                $groups[$gKey]['amount'] -= $net;
                $groups[$gKey]['amount_with_tax'] -= $gross;
                $currencies[$vc->currency ?: \App\Models\RegionalSetting::getDefaultCurrency()] = true;
            }
        }

        // 4. Published Manual Journals linked to Vendors on Expense/COGS/Purchase accounts
        if (Schema::hasTable('accounts_manual_journal_lines') && Schema::hasTable('accounts_manual_journals')) {
            $jLinesQ = AccountsManualJournalLine::with(['journal', 'account'])
                ->whereRaw('LOWER(contact_type) = ?', ['vendor'])
                ->whereHas('journal', function (Builder $jq) use ($companyId, $startDate, $endDate, $currencyFilter) {
                    $this->helper->scopeCompany($jq, $companyId)
                        ->whereNotNull('status')
                        ->whereRaw('LOWER(status) = ?', ['published']);
                    $this->applyDateWindow($jq, 'journal_date', $startDate, $endDate);
                    if ($currencyFilter) {
                        $jq->where('currency_code', $currencyFilter);
                    }
                });

            if ($vendorFilter) {
                $jLinesQ->where('contact_id', $vendorFilter);
            }

            $vendorsById = ($vendorFilter || Schema::hasTable('accounts_vendors'))
                ? $this->helper->scopeCompany(AccountsVendor::query(), $companyId)->get()->keyBy('id')
                : collect();

            $seenJournalPerVendor = [];
            foreach ($jLinesQ->get() as $line) {
                $accCategory = strtolower((string) ($line->account?->account_category ?? ''));
                $accName = (string) ($line->account?->account_name ?? $line->account_name ?? '');
                if ($accCategory !== 'expense' && !$this->isPurchaseAccountName($accName)) {
                    continue;
                }

                $vendorModel = $line->contact_id ? $vendorsById->get((int) $line->contact_id) : null;
                [$gKey, $vId, $vName] = $this->resolveVendorGroup($line->contact_id ? (int) $line->contact_id : null, $vendorModel, $line->contact_name);
                $ensureGroup($gKey, $vId, $vName);

                $debit = (float) ($line->base_debit ?: $line->debit);
                $credit = (float) ($line->base_credit ?: $line->credit);
                $net = $debit - $credit;

                if (!isset($seenJournalPerVendor[$gKey][$line->journal_id])) {
                    $groups[$gKey]['journal_count']++;
                    $seenJournalPerVendor[$gKey][$line->journal_id] = true;
                }
                $groups[$gKey]['amount'] += $net;
                $groups[$gKey]['amount_with_tax'] += $net;
                $currencies[$line->journal?->currency_code ?: \App\Models\RegionalSetting::getDefaultCurrency()] = true;
            }
        }

        $search = strtolower(trim((string) ($filters['search'] ?? '')));
        $rows = collect($groups)
            ->map(function (array $r) {
                $r['amount'] = round($r['amount'], 2);
                $r['amount_with_tax'] = round($r['amount_with_tax'], 2);
                return $r;
            })
            ->filter(fn (array $r) => $search === '' || str_contains(strtolower($r['vendor_name']), $search))
            ->values();

        return [
            'rows'       => $rows,
            'currencies' => array_keys($currencies),
            'summary'    => [
                'vendor_count'              => $rows->count(),
                'total_expense_count'       => (int) $rows->sum('expense_count'),
                'total_bill_count'          => (int) $rows->sum('bill_count'),
                'total_vendor_credit_count' => (int) $rows->sum('vendor_credit_count'),
                'total_journal_count'       => (int) $rows->sum('journal_count'),
                'total_amount'              => round((float) $rows->sum('amount'), 2),
                'total_amount_with_tax'     => round((float) $rows->sum('amount_with_tax'), 2),
            ],
        ];
    }

    private function aggregatePurchasesByItem(
        ?int $companyId,
        ?Carbon $startDate,
        ?Carbon $endDate,
        array $filters
    ): array {
        $groups = [];
        $currencies = [];
        $itemFilter = !empty($filters['item_id']) ? (int) $filters['item_id'] : null;
        $vendorFilter = !empty($filters['vendor_id']) ? (int) $filters['vendor_id'] : null;
        $currencyFilter = $filters['currency'] ?? null;

        $ensureItem = function (string $key, ?int $itemId, string $name, string $unit) use (&$groups): void {
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'group_key'          => $key,
                    'item_id'            => $itemId,
                    'item_name'          => $name,
                    'usage_unit'         => $unit,
                    'quantity_purchased' => 0.0,
                    'amount'             => 0.0,
                    'amount_with_tax'    => 0.0,
                    'average_price'      => 0.0,
                ];
            }
        };

        // 1. Bill Items
        if (Schema::hasTable('accounts_bills') && Schema::hasTable('accounts_bill_items')) {
            $billQ = $this->helper->scopeCompany(AccountsBill::with(['items.item']), $companyId);
            $this->excludeDrafts($billQ);
            $this->applyDateWindow($billQ, 'bill_date', $startDate, $endDate);
            if ($vendorFilter) {
                $billQ->where('vendor_id', $vendorFilter);
            }
            if ($currencyFilter) {
                $billQ->where('currency', $currencyFilter);
            }

            foreach ($billQ->get() as $bill) {
                $billSubtotal = (float) $bill->items->sum('amount');
                $billDiscount = (float) ($bill->discount_amount ?? 0);
                $currency = $bill->currency ?: \App\Models\RegionalSetting::getDefaultCurrency();

                foreach ($bill->items as $bItem) {
                    if ($itemFilter && (int) $bItem->item_id !== $itemFilter) {
                        continue;
                    }

                    $itemId = $bItem->item_id ? (int) $bItem->item_id : null;
                    $itemName = $bItem->item?->name ?: ($bItem->name ?: 'Uncategorized Item');
                    $unit = (string) ($bItem->item?->usage_unit ?? '');
                    $gKey = $itemId ? "id:{$itemId}" : 'name:' . strtolower(trim($itemName));

                    $ensureItem($gKey, $itemId, $itemName, $unit);

                    $amt = (float) $bItem->amount;
                    if ($billDiscount > 0 && $billSubtotal > 0) {
                        $amt -= $billDiscount * ($amt / $billSubtotal);
                    }
                    $tax = (float) ($bItem->tax_amount ?? 0);

                    $groups[$gKey]['quantity_purchased'] += (float) $bItem->qty;
                    $groups[$gKey]['amount'] += $amt;
                    $groups[$gKey]['amount_with_tax'] += ($amt + $tax);
                    $currencies[$currency] = true;
                }
            }
        }

        // 2. Vendor Credit Items (subtracted)
        if (Schema::hasTable('accounts_vendor_credits') && Schema::hasTable('accounts_vendor_credit_items')) {
            $vcQ = $this->helper->scopeCompany(AccountsVendorCredit::with(['items.item']), $companyId);
            $this->excludeDrafts($vcQ);
            $this->applyDateWindow($vcQ, 'vendor_credit_date', $startDate, $endDate);
            if ($vendorFilter) {
                $vcQ->where('vendor_id', $vendorFilter);
            }
            if ($currencyFilter) {
                $vcQ->where('currency', $currencyFilter);
            }

            foreach ($vcQ->get() as $vc) {
                $vcSub = (float) $vc->items->sum('amount');
                $vcDiscount = (float) ($vc->discount_amount ?? 0);
                $vcTax = (float) ($vc->tax_amount ?? 0);
                $currency = $vc->currency ?: \App\Models\RegionalSetting::getDefaultCurrency();

                foreach ($vc->items as $vcItem) {
                    if ($itemFilter && (int) $vcItem->item_id !== $itemFilter) {
                        continue;
                    }

                    $itemId = $vcItem->item_id ? (int) $vcItem->item_id : null;
                    $itemName = $vcItem->item?->name ?: ($vcItem->name ?: 'Uncategorized Item');
                    $unit = (string) ($vcItem->item?->usage_unit ?? '');
                    $gKey = $itemId ? "id:{$itemId}" : 'name:' . strtolower(trim($itemName));

                    $ensureItem($gKey, $itemId, $itemName, $unit);

                    $rawAmt = (float) $vcItem->amount;
                    $amt = $rawAmt;
                    if ($vcDiscount > 0 && $vcSub > 0) {
                        $amt -= $vcDiscount * ($rawAmt / $vcSub);
                    }
                    $proratedTax = ($vcTax > 0 && $vcSub > 0) ? $vcTax * ($rawAmt / $vcSub) : 0.0;

                    $groups[$gKey]['quantity_purchased'] -= (float) $vcItem->qty;
                    $groups[$gKey]['amount'] -= $amt;
                    $groups[$gKey]['amount_with_tax'] -= ($amt + $proratedTax);
                    $currencies[$currency] = true;
                }
            }
        }

        $search = strtolower(trim((string) ($filters['search'] ?? '')));
        $rows = collect($groups)
            ->map(function (array $r) {
                $qty = round($r['quantity_purchased'], 2);
                $amt = round($r['amount'], 2);
                $r['quantity_purchased'] = $qty;
                $r['amount'] = $amt;
                $r['amount_with_tax'] = round($r['amount_with_tax'], 2);
                $r['average_price'] = $qty > 0 ? round($amt / $qty, 2) : 0.0;
                return $r;
            })
            ->filter(fn (array $r) => $search === '' || str_contains(strtolower($r['item_name']), $search))
            ->values();

        $totalQty = round((float) $rows->sum('quantity_purchased'), 2);
        $totalAmount = round((float) $rows->sum('amount'), 2);

        return [
            'rows'       => $rows,
            'currencies' => array_keys($currencies),
            'summary'    => [
                'item_count'            => $rows->count(),
                'total_quantity'        => $totalQty,
                'total_amount'          => $totalAmount,
                'total_amount_with_tax' => round((float) $rows->sum('amount_with_tax'), 2),
                'overall_average_price' => $totalQty > 0 ? round($totalAmount / $totalQty, 2) : 0.0,
            ],
        ];
    }

    private function aggregateExpensesByCategory(
        ?int $companyId,
        ?Carbon $startDate,
        ?Carbon $endDate,
        array $filters,
        string $filterBy
    ): array {
        $groups = [];
        $currencies = [];
        $vendorFilter = !empty($filters['vendor_id']) ? (int) $filters['vendor_id'] : null;
        $accountFilter = strtolower(trim((string) ($filters['expense_account'] ?? '')));
        $currencyFilter = $filters['currency'] ?? null;

        $addToCategory = function (string $category, float $amount, float $amountWithTax, bool $incrementCount = true) use (&$groups, $accountFilter): void {
            $catName = trim($category) !== '' ? trim($category) : 'Uncategorized';
            if ($accountFilter !== '' && strtolower($catName) !== $accountFilter) {
                return;
            }
            $key = strtolower($catName);
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'group_key'           => $key,
                    'category_name'       => $catName,
                    'expense_count'       => 0,
                    'amount'              => 0.0,
                    'amount_with_tax'     => 0.0,
                    'percentage_of_total' => 0.0,
                ];
            }
            if ($incrementCount) {
                $groups[$key]['expense_count']++;
            }
            $groups[$key]['amount'] += $amount;
            $groups[$key]['amount_with_tax'] += $amountWithTax;
        };

        // 1. Expenses
        if (Schema::hasTable('accounts_expenses')) {
            $expQ = $this->helper->scopeCompany(AccountsExpense::with('items'), $companyId);
            $this->excludeDrafts($expQ);
            $this->applyDateWindow($expQ, 'expense_date', $startDate, $endDate);
            if ($vendorFilter) {
                $expQ->where('vendor_id', $vendorFilter);
            }
            if ($currencyFilter) {
                $expQ->where('currency', $currencyFilter);
            }

            foreach ($expQ->get() as $exp) {
                $currencies[$exp->currency ?: \App\Models\RegionalSetting::getDefaultCurrency()] = true;
                if ($exp->expense_type === 'itemized' && $exp->items->isNotEmpty()) {
                    foreach ($exp->items as $item) {
                        $cat = $item->expense_account ?: ($exp->expense_account ?: 'Other Expenses');
                        $amt = (float) $item->amount;
                        $addToCategory($cat, $amt, $amt);
                    }
                } else {
                    $cat = $exp->expense_account ?: 'Other Expenses';
                    $amt = (float) $exp->amount;
                    $addToCategory($cat, $amt, $amt);
                }
            }
        }

        // 2. Optional: Bills & Published Manual Journals on Expense/COGS accounts
        if ($filterBy === 'all_transactions') {
            if (Schema::hasTable('accounts_bills')) {
                $billQ = $this->helper->scopeCompany(AccountsBill::with('items.item'), $companyId);
                $this->excludeDrafts($billQ);
                $this->applyDateWindow($billQ, 'bill_date', $startDate, $endDate);
                if ($vendorFilter) {
                    $billQ->where('vendor_id', $vendorFilter);
                }
                if ($currencyFilter) {
                    $billQ->where('currency', $currencyFilter);
                }

                foreach ($billQ->get() as $bill) {
                    $currencies[$bill->currency ?: \App\Models\RegionalSetting::getDefaultCurrency()] = true;
                    if ($bill->items->isEmpty()) {
                        $net = (float) ($bill->subtotal ?: ((float) $bill->total - (float) ($bill->tax_total ?? 0))) - (float) ($bill->discount_amount ?? 0);
                        $addToCategory('Cost of Goods Sold', $net, (float) $bill->total);
                    } else {
                        $billSubtotal = (float) $bill->items->sum('amount');
                        $billDiscount = (float) ($bill->discount_amount ?? 0);
                        foreach ($bill->items as $bItem) {
                            $accName = $bItem->account ?: ($bItem->item?->purchase_account ?: 'Cost of Goods Sold');
                            $amt = (float) $bItem->amount;
                            if ($billDiscount > 0 && $billSubtotal > 0) {
                                $amt -= $billDiscount * ($amt / $billSubtotal);
                            }
                            $addToCategory($accName, $amt, $amt + (float) ($bItem->tax_amount ?? 0));
                        }
                    }
                }
            }

            if (Schema::hasTable('accounts_manual_journal_lines') && Schema::hasTable('accounts_manual_journals')) {
                $jLinesQ = AccountsManualJournalLine::with(['journal', 'account'])
                    ->whereHas('journal', function (Builder $jq) use ($companyId, $startDate, $endDate, $currencyFilter) {
                        $this->helper->scopeCompany($jq, $companyId)
                            ->whereNotNull('status')
                            ->whereRaw('LOWER(status) = ?', ['published']);
                        $this->applyDateWindow($jq, 'journal_date', $startDate, $endDate);
                        if ($currencyFilter) {
                            $jq->where('currency_code', $currencyFilter);
                        }
                    });

                if ($vendorFilter) {
                    $jLinesQ->whereRaw('LOWER(contact_type) = ?', ['vendor'])
                        ->where('contact_id', $vendorFilter);
                }

                foreach ($jLinesQ->get() as $line) {
                    $accCategory = strtolower((string) ($line->account?->account_category ?? ''));
                    $accName = (string) ($line->account?->account_name ?? $line->account_name ?? '');
                    if ($accCategory !== 'expense') {
                        continue;
                    }
                    $net = (float) ($line->base_debit ?: $line->debit) - (float) ($line->base_credit ?: $line->credit);
                    $addToCategory($accName, $net, $net);
                    $currencies[$line->journal?->currency_code ?: \App\Models\RegionalSetting::getDefaultCurrency()] = true;
                }
            }
        }

        $search = strtolower(trim((string) ($filters['search'] ?? '')));
        $rawTotal = (float) collect($groups)->sum('amount');

        $rows = collect($groups)
            ->map(function (array $r) use ($rawTotal) {
                $amt = round($r['amount'], 2);
                $r['amount'] = $amt;
                $r['amount_with_tax'] = round($r['amount_with_tax'], 2);
                $r['percentage_of_total'] = abs($rawTotal) > 0.00001
                    ? round(($amt / $rawTotal) * 100, 2)
                    : 0.0;
                return $r;
            })
            ->filter(fn (array $r) => $search === '' || str_contains(strtolower($r['category_name']), $search))
            ->values();

        return [
            'rows'       => $rows,
            'currencies' => array_keys($currencies),
            'summary'    => [
                'category_count'        => $rows->count(),
                'total_expense_count'   => (int) $rows->sum('expense_count'),
                'total_amount'          => round((float) $rows->sum('amount'), 2),
                'total_amount_with_tax' => round((float) $rows->sum('amount_with_tax'), 2),
            ],
        ];
    }

    /* =====================================================================
     * Shared Helpers
     * ===================================================================== */

    private function excludeDrafts(Builder $query): void
    {
        $query->where(function (Builder $q) {
            $q->whereNull('status')
                ->orWhereNotIn(DB::raw('LOWER(status)'), self::EXCLUDED_STATUSES);
        });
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

    /**
     * @return array{0: string, 1: ?int, 2: string}
     */
    private function resolveVendorGroup(?int $vendorId, ?AccountsVendor $vendor, ?string $fallbackName): array
    {
        if ($vendorId) {
            $name = $vendor ? $this->resolveVendorDisplayName($vendor) : trim((string) $fallbackName);
            if ($name === '') {
                $name = "Vendor #{$vendorId}";
            }
            return ["id:{$vendorId}", $vendorId, $name];
        }

        $trimmed = trim((string) $fallbackName);
        if ($trimmed !== '') {
            return ['name:' . strtolower($trimmed), null, $trimmed];
        }

        return ['others', null, 'Others'];
    }

    private function resolveVendorDisplayName(AccountsVendor $vendor): string
    {
        $name = trim((string) ($vendor->display_name ?: $vendor->company_name ?: $vendor->name ?: ''));
        if ($name !== '') {
            return $name;
        }

        return trim(($vendor->first_name ?? '') . ' ' . ($vendor->last_name ?? ''));
    }

    private function resolveExpenseVendorName(AccountsExpense $expense): string
    {
        if ($expense->vendor) {
            $resolved = $this->resolveVendorDisplayName($expense->vendor);
            if ($resolved !== '') {
                return $resolved;
            }
        }

        return trim((string) ($expense->vendor_name ?: '')) ?: 'Others';
    }

    private function resolveExpenseStatusLabel(AccountsExpense $expense): string
    {
        $status = trim((string) ($expense->status ?? ''));
        if ($status !== '') {
            return $status;
        }

        return $expense->is_billable ? 'Unbilled' : 'Non-Billable';
    }

    private function isPurchaseAccountName(string $accountName): bool
    {
        $lower = strtolower(trim($accountName));
        foreach (array_merge(BusinessOverviewDataHelper::COGS_ACCOUNTS, BusinessOverviewDataHelper::PURCHASE_ACCOUNTS) as $needle) {
            if ($lower !== '' && str_contains($lower, $needle)) {
                return true;
            }
        }
        return false;
    }

    private function rowMatchesSearch(array $row, string $search, array $keys): bool
    {
        foreach ($keys as $key) {
            if (str_contains(strtolower((string) ($row[$key] ?? '')), $search)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array{0: Collection, 1: array, 2: array}
     */
    private function mergeComparisonColumns(
        Collection $rows,
        array $summary,
        array $columns,
        Collection $prevRows,
        float $prevTotalAmount,
        float $prevTotalWithTax,
        string $amountKey,
        string $withTaxKey
    ): array {
        $prevMap = $prevRows->keyBy('group_key');

        $rows = $rows->map(function (array $row) use ($prevMap, $amountKey, $withTaxKey) {
            $prevRow = $prevMap->get($row['group_key']);
            $prevAmt = (float) ($prevRow[$amountKey] ?? 0.0);
            $row['previous_amount'] = round($prevAmt, 2);
            $row['previous_amount_with_tax'] = round((float) ($prevRow[$withTaxKey] ?? 0.0), 2);
            $row['variance'] = round($row[$amountKey] - $prevAmt, 2);
            $row['variance_percent'] = $this->calcVariancePercent($row[$amountKey], $prevAmt);
            return $row;
        });

        $currentTotal = (float) ($summary['total_amount'] ?? 0.0);
        $summary['previous_total_amount'] = round($prevTotalAmount, 2);
        $summary['previous_total_amount_with_tax'] = round($prevTotalWithTax, 2);
        $summary['variance'] = round($currentTotal - $prevTotalAmount, 2);
        $summary['variance_percent'] = $this->calcVariancePercent($currentTotal, $prevTotalAmount);

        $columns[] = ['key' => 'previous_amount',  'label' => 'PREVIOUS AMOUNT', 'align' => 'right', 'format' => 'currency'];
        $columns[] = ['key' => 'variance',         'label' => 'CHANGE',          'align' => 'right', 'format' => 'currency'];
        $columns[] = ['key' => 'variance_percent', 'label' => 'CHANGE %',        'align' => 'right', 'format' => 'percent'];

        return [$rows, $summary, $columns];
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

    private function resolveComparisonWindow(Carbon $start, Carbon $end, string $compareWith): array
    {
        if ($compareWith === 'previous_year') {
            return [$start->copy()->subYear(), $end->copy()->subYear()];
        }

        $days = $start->diffInDays($end) + 1;
        $prevEnd = $start->copy()->subDay();
        $prevStart = $prevEnd->copy()->subDays($days - 1);

        return [$prevStart, $prevEnd];
    }

    private function sortRows(Collection $rows, string $sortBy, string $sortDir, array $allowed): Collection
    {
        $field = in_array($sortBy, $allowed, true) ? $sortBy : $allowed[0];
        $dir = strtolower($sortDir) === 'asc' ? 'asc' : 'desc';

        return $dir === 'asc'
            ? $rows->sortBy($field)->values()
            : $rows->sortByDesc($field)->values();
    }

    private function calcVariancePercent(float $current, float $previous): ?float
    {
        if (abs($previous) < 0.00001) {
            return $current == 0.0 ? 0.0 : null;
        }

        return round((($current - $previous) / abs($previous)) * 100, 2);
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
                'category'       => 'Purchases and Expenses',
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
