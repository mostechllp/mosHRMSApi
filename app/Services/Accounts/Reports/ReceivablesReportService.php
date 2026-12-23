<?php

namespace App\Services\Accounts\Reports;

use App\Models\AccountsCreditNote;
use App\Models\AccountsCustomer;
use App\Models\AccountsInvoice;
use App\Models\AccountsInvoicePayment;
use App\Models\AccountsSalesOrder;
use App\Models\Company;
use App\Models\DeliveryChallan;
use App\Models\Employee;
use App\Models\PaymentReceipt;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Zoho Books-aligned Receivables & Order Detail Reports Engine:
 * 1. AR Aging Summary
 * 2. AR Aging Details
 * 3. Invoice Details
 * 4. Sales Order Details
 * 5. Delivery Challan Details
 */
class ReceivablesReportService
{
    public const DATE_RANGES = SalesReportService::DATE_RANGES;

    public const AGING_BY_OPTIONS = [
        ['value' => 'due_date',     'label' => 'Invoice Due Date'],
        ['value' => 'invoice_date', 'label' => 'Invoice Date'],
    ];

    public const ENTITIES_OPTIONS = [
        ['value' => 'invoice',     'label' => 'Invoice'],
        ['value' => 'credit_note', 'label' => 'Credit Note'],
        ['value' => 'all',         'label' => 'All (Invoices & Credit Notes)'],
    ];

    public const SHOW_BY_OPTIONS = [
        ['value' => 'outstanding_amount', 'label' => 'Outstanding Invoice Amount'],
        ['value' => 'invoice_count',      'label' => 'Invoice Count'],
    ];

    public function __construct(private readonly BusinessOverviewDataHelper $helper)
    {
    }

    /**
     * Shared filter dropdown options for all 5 Receivables & Order Detail reports.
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
        if (Schema::hasTable('accounts_invoices')) {
            $dbCurrencies = $this->scopeCompany(AccountsInvoice::query(), $companyId)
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
            'aging_by_options' => self::AGING_BY_OPTIONS,
            'entities_options' => self::ENTITIES_OPTIONS,
            'show_by_options'  => self::SHOW_BY_OPTIONS,
            'aging_presets'    => [
                ['interval_count' => 4, 'interval_days' => 15, 'label' => '4 X 15 Days'],
                ['interval_count' => 4, 'interval_days' => 30, 'label' => '4 X 30 Days'],
                ['interval_count' => 3, 'interval_days' => 30, 'label' => '3 X 30 Days'],
                ['interval_count' => 3, 'interval_days' => 15, 'label' => '3 X 15 Days'],
            ],
            'customers'                => $customers,
            'salespersons'             => $salespersons,
            'currencies'               => $currencies,
            'base_currency'            => \App\Models\RegionalSetting::getDefaultCurrency($companyId),
            'invoice_statuses'         => ['Draft', 'Sent', 'Unpaid', 'Overdue', 'Partially Paid', 'Paid'],
            'sales_order_statuses'     => ['draft', 'confirmed', 'invoiced'],
            'delivery_challan_statuses' => ['draft', 'sent', 'delivered', 'cancelled'],
            'challan_types'            => ['Job work', 'Supply on approval', 'Supply of liquid gas', 'Others'],
            'delivery_methods'         => ['Courier', 'Standard Shipping', 'Express Shipping', 'Hand Delivery', 'Customer Pickup'],
        ];
    }

    /* =====================================================================
     * 1. AR Aging Summary
     * ===================================================================== */

    public function arAgingSummary(?int $companyId, array $filters): array
    {
        $asOf = $this->resolveAsOfDate($filters['as_of'] ?? null);
        $agingBy = $this->normalizeEnum($filters['aging_by'] ?? 'due_date', ['due_date', 'invoice_date'], 'due_date');
        $entities = $this->normalizeEnum($filters['entities'] ?? 'invoice', ['invoice', 'credit_note', 'all'], 'invoice');
        $showBy = $this->normalizeEnum($filters['show_by'] ?? 'outstanding_amount', ['outstanding_amount', 'invoice_count'], 'outstanding_amount');
        $groupBy = $this->normalizeEnum($filters['group_by'] ?? 'none', ['none', 'salesperson', 'currency'], 'none');
        $includeZero = filter_var($filters['include_zero_balance'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $intervalCount = max(1, min(6, (int) ($filters['interval_count'] ?? 4)));
        $intervalDays = max(1, min(90, (int) ($filters['interval_days'] ?? 15)));
        $buckets = $this->buildAgingBuckets($intervalCount, $intervalDays);

        $items = $this->collectOpenReceivables($companyId, $asOf, $agingBy, $entities, $filters);
        $missingRateCurrencies = $items['missing_rate_currencies'];
        $docs = $items['rows'];

        $isCountMode = $showBy === 'invoice_count';

        // Group by customer (and optionally salesperson / currency group key)
        $groupedByCustomer = $docs->groupBy(function (array $d) use ($groupBy) {
            $custKey = $d['customer_id'] ? 'cust_' . $d['customer_id'] : 'name_' . strtolower($d['customer_name']);
            return match ($groupBy) {
                'salesperson' => $custKey . '|sp_' . $d['salesperson_key'],
                'currency'    => $custKey . '|cur_' . $d['currency'],
                default       => $custKey,
            };
        });

        $rows = $groupedByCustomer->map(function (Collection $group) use ($buckets, $isCountMode, $groupBy) {
            $first = $group->first();
            $row = [
                'customer_id'        => $first['customer_id'],
                'customer_name'      => $first['customer_name'],
                'email'              => $first['customer_email'] ?? '',
                'phone'              => $first['customer_phone'] ?? '',
                'salesperson_name'   => $first['salesperson_name'],
                'group_label'        => match ($groupBy) {
                    'salesperson' => $first['salesperson_name'],
                    'currency'    => $first['currency'],
                    default       => null,
                },
                'invoice_count'      => $group->where('entity_type', 'Invoice')->count(),
                'credit_note_count'  => $group->where('entity_type', 'Credit Note')->count(),
                'credit_note_amount' => round((float) $group->where('entity_type', 'Credit Note')->sum('balance_due'), 2),
                'current'            => 0,
            ];

            foreach ($buckets as $b) {
                $row[$b['key']] = 0;
            }

            $totalBase = 0.0;
            $fcyByCurrency = [];

            foreach ($group as $doc) {
                $bKey = $doc['bucket_key'];
                if ($isCountMode) {
                    $row[$bKey] = ($row[$bKey] ?? 0) + 1;
                } else {
                    $row[$bKey] = round((float) ($row[$bKey] ?? 0) + $doc['balance_due'], 2);
                }
                $totalBase += $doc['balance_due'];
                $cur = $doc['currency'];
                $fcyByCurrency[$cur] = round(($fcyByCurrency[$cur] ?? 0.0) + $doc['balance_due_fcy'], 2);
            }

            $row['total'] = $isCountMode ? $group->count() : round($totalBase, 2);
            $distinctCurrencies = array_keys($fcyByCurrency);
            $row['currency'] = count($distinctCurrencies) === 1 ? $distinctCurrencies[0] : 'Mixed';
            $row['total_fcy'] = count($distinctCurrencies) === 1 ? $fcyByCurrency[$distinctCurrencies[0]] : null;
            $row['fcy_breakdown'] = $fcyByCurrency;

            return $row;
        })->values();

        if (!$includeZero) {
            $rows = $rows->filter(fn (array $r) => $isCountMode ? $r['total'] > 0 : abs((float) $r['total']) > 0.004)->values();
        }

        // Columns definition
        $cellFormat = $isCountMode ? 'number' : 'currency';
        $allColumns = [
            ['key' => 'customer_name', 'label' => 'CUSTOMER NAME', 'align' => 'left', 'format' => 'text', 'default' => true],
            ['key' => 'current',       'label' => 'CURRENT',       'align' => 'right', 'format' => $cellFormat, 'default' => true],
        ];
        foreach ($buckets as $b) {
            if ($b['key'] === 'current') {
                continue;
            }
            $allColumns[] = ['key' => $b['key'], 'label' => $b['label'], 'align' => 'right', 'format' => $cellFormat, 'default' => true];
        }
        $allColumns[] = ['key' => 'total',              'label' => 'TOTAL',              'align' => 'right', 'format' => $cellFormat, 'default' => true];
        $allColumns[] = ['key' => 'total_fcy',          'label' => 'TOTAL (FCY)',        'align' => 'right', 'format' => 'currency', 'default' => true];
        $allColumns[] = ['key' => 'currency',           'label' => 'CURRENCY',           'align' => 'left',  'format' => 'text',     'default' => false];
        $allColumns[] = ['key' => 'email',              'label' => 'EMAIL',              'align' => 'left',  'format' => 'text',     'default' => false];
        $allColumns[] = ['key' => 'phone',              'label' => 'PHONE',              'align' => 'left',  'format' => 'text',     'default' => false];
        $allColumns[] = ['key' => 'invoice_count',      'label' => 'INVOICE COUNT',      'align' => 'right', 'format' => 'number',   'default' => false];
        $allColumns[] = ['key' => 'credit_note_amount', 'label' => 'CREDIT NOTE AMOUNT', 'align' => 'right', 'format' => 'currency', 'default' => false];

        $columns = $this->filterRequestedColumns($allColumns, $filters['columns'] ?? null);

        $allowedSorts = array_merge(['customer_name', 'current', 'total', 'total_fcy', 'invoice_count'], array_column($buckets, 'key'));
        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'total', $filters['sort_dir'] ?? 'desc', $allowedSorts);

        // Summary
        $bucketTotals = [];
        foreach ($buckets as $b) {
            $bucketTotals[$b['key']] = $isCountMode
                ? (int) $rows->sum($b['key'])
                : round((float) $rows->sum($b['key']), 2);
        }

        $summary = [
            'total_customers'    => $rows->count(),
            'total_transactions' => $docs->count(),
            'total_receivable'   => $isCountMode ? (int) $rows->sum('total') : round((float) $rows->sum('total'), 2),
            'bucket_totals'      => $bucketTotals,
        ];

        // Chart data across aging buckets
        $chartLabels = array_column($buckets, 'label');
        $chartValues = array_map(fn (array $b) => $bucketTotals[$b['key']] ?? 0, $buckets);
        $chartData = [
            'labels'   => $chartLabels,
            'datasets' => [
                [
                    'label' => $isCountMode ? 'Transaction Count' : 'Outstanding (INR)',
                    'data'  => $chartValues,
                ],
            ],
        ];

        $groups = $groupBy !== 'none'
            ? $this->buildGroupedSections($rows, 'group_label', array_merge(['current', 'total'], array_column($buckets, 'key')))
            : [];

        $titleSuffix = $agingBy === 'invoice_date' ? 'By Invoice Date' : 'By Invoice Due Date';

        return $this->formatPayload(
            companyId: $companyId,
            reportKey: 'ar_aging_summary',
            reportName: "AR Aging Summary {$titleSuffix}",
            category: 'Receivables',
            displayPeriod: 'As of ' . $asOf->format('d/m/Y'),
            columns: $columns,
            availableColumns: $allColumns,
            rows: $rows->values()->all(),
            summary: $summary,
            groups: $groups,
            chartData: $chartData,
            meta: [
                'as_of'                      => $asOf->toDateString(),
                'aging_by'                   => $agingBy,
                'entities'                   => $entities,
                'show_by'                    => $showBy,
                'group_by'                   => $groupBy,
                'interval_count'             => $intervalCount,
                'interval_days'              => $intervalDays,
                'buckets'                    => $buckets,
                'missing_exchange_rate_currencies' => $missingRateCurrencies,
            ],
            asOf: $asOf->toDateString()
        );
    }

    /* =====================================================================
     * 2. AR Aging Details
     * ===================================================================== */

    public function arAgingDetails(?int $companyId, array $filters): array
    {
        $asOf = $this->resolveAsOfDate($filters['as_of'] ?? null);
        $agingBy = $this->normalizeEnum($filters['aging_by'] ?? 'due_date', ['due_date', 'invoice_date'], 'due_date');
        $entities = $this->normalizeEnum($filters['entities'] ?? 'invoice', ['invoice', 'credit_note', 'all'], 'invoice');
        $groupBy = $this->normalizeEnum($filters['group_by'] ?? 'none', ['none', 'customer', 'aging_interval', 'salesperson', 'currency'], 'none');

        $intervalCount = max(1, min(6, (int) ($filters['interval_count'] ?? 4)));
        $intervalDays = max(1, min(90, (int) ($filters['interval_days'] ?? 15)));
        $buckets = $this->buildAgingBuckets($intervalCount, $intervalDays);

        $collected = $this->collectOpenReceivables($companyId, $asOf, $agingBy, $entities, $filters);
        $docs = $collected['rows'];

        if (!empty($filters['aging_bucket']) && strtolower((string) $filters['aging_bucket']) !== 'all') {
            $targetBucket = trim((string) $filters['aging_bucket']);
            $docs = $docs->filter(fn (array $d) => $d['bucket_key'] === $targetBucket)->values();
        }

        $docs = $docs->map(function (array $d) use ($groupBy) {
            $d['group_label'] = match ($groupBy) {
                'customer'       => $d['customer_name'],
                'aging_interval' => $d['bucket_label'],
                'salesperson'    => $d['salesperson_name'],
                'currency'       => $d['currency'],
                default          => null,
            };
            return $d;
        });

        $allColumns = [
            ['key' => 'date',               'label' => 'DATE',              'align' => 'left',  'format' => 'date',     'default' => true],
            ['key' => 'transaction_number', 'label' => 'TRANSACTION #',     'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'entity_type',        'label' => 'TYPE',              'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'status',             'label' => 'STATUS',            'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'customer_name',      'label' => 'CUSTOMER NAME',     'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'due_date',           'label' => 'DUE DATE',          'align' => 'left',  'format' => 'date',     'default' => true],
            ['key' => 'age_label',          'label' => 'AGE',               'align' => 'right', 'format' => 'text',     'default' => true],
            ['key' => 'bucket_label',       'label' => 'AGING INTERVAL',    'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'amount',             'label' => 'AMOUNT',            'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'balance_due',        'label' => 'BALANCE DUE',       'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'balance_due_fcy',    'label' => 'BALANCE DUE (FCY)', 'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'age_days',           'label' => 'AGE (DAYS)',        'align' => 'right', 'format' => 'number',   'default' => false],
            ['key' => 'order_number',       'label' => 'ORDER NUMBER',      'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'salesperson_name',   'label' => 'SALESPERSON',       'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'payment_terms',      'label' => 'PAYMENT TERMS',     'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'currency',           'label' => 'CURRENCY',          'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'amount_fcy',         'label' => 'AMOUNT (FCY)',      'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'amount_paid',        'label' => 'AMOUNT PAID',       'align' => 'right', 'format' => 'currency', 'default' => false],
        ];

        $columns = $this->filterRequestedColumns($allColumns, $filters['columns'] ?? null);

        $docs = $this->sortRows($docs, $filters['sort_by'] ?? 'age_days', $filters['sort_dir'] ?? 'desc', [
            'date', 'transaction_number', 'customer_name', 'due_date', 'age_days', 'amount', 'balance_due', 'status',
        ]);

        $overdueDocs = $docs->filter(fn (array $d) => $d['age_days'] > 0);
        $summary = [
            'total_transactions'   => $docs->count(),
            'total_amount'         => round((float) $docs->sum('amount'), 2),
            'total_balance_due'    => round((float) $docs->sum('balance_due'), 2),
            'overdue_balance_due'  => round((float) $overdueDocs->sum('balance_due'), 2),
            'average_days_overdue' => $overdueDocs->isNotEmpty() ? round((float) $overdueDocs->avg('age_days'), 1) : 0.0,
        ];

        $bucketSummary = [];
        foreach ($buckets as $b) {
            $bDocs = $docs->where('bucket_key', $b['key']);
            $bucketSummary[] = [
                'key'         => $b['key'],
                'label'       => $b['label'],
                'count'       => $bDocs->count(),
                'balance_due' => round((float) $bDocs->sum('balance_due'), 2),
            ];
        }

        $chartData = [
            'labels'   => array_column($bucketSummary, 'label'),
            'datasets' => [
                [
                    'label' => 'Balance Due (INR)',
                    'data'  => array_column($bucketSummary, 'balance_due'),
                ],
            ],
        ];

        $groups = $groupBy !== 'none'
            ? $this->buildGroupedSections($docs, 'group_label', ['amount', 'balance_due'])
            : [];

        $titleSuffix = $agingBy === 'invoice_date' ? 'By Invoice Date' : 'By Invoice Due Date';

        return $this->formatPayload(
            companyId: $companyId,
            reportKey: 'ar_aging_details',
            reportName: "AR Aging Details {$titleSuffix}",
            category: 'Receivables',
            displayPeriod: 'As of ' . $asOf->format('d/m/Y'),
            columns: $columns,
            availableColumns: $allColumns,
            rows: $docs->values()->all(),
            summary: $summary,
            groups: $groups,
            chartData: $chartData,
            meta: [
                'as_of'                            => $asOf->toDateString(),
                'aging_by'                         => $agingBy,
                'entities'                         => $entities,
                'group_by'                         => $groupBy,
                'interval_count'                   => $intervalCount,
                'interval_days'                    => $intervalDays,
                'buckets'                          => $buckets,
                'by_bucket'                        => $bucketSummary,
                'missing_exchange_rate_currencies' => $collected['missing_rate_currencies'],
            ],
            asOf: $asOf->toDateString()
        );
    }

    /* =====================================================================
     * 3. Invoice Details
     * ===================================================================== */

    public function invoiceDetails(?int $companyId, array $filters): array
    {
        [$dateRangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'this_year',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        $dateBy = $this->normalizeEnum($filters['date_by'] ?? 'invoice_date', ['invoice_date', 'due_date'], 'invoice_date');
        $groupBy = $this->normalizeEnum($filters['group_by'] ?? 'none', ['none', 'customer', 'status', 'salesperson', 'month'], 'none');
        $includeItems = filter_var($filters['include_items'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if (!Schema::hasTable('accounts_invoices')) {
            return $this->emptyDetailPayload($companyId, 'invoice_details', 'Invoice Details', 'Receivables', $dateRangeKey, $startDate, $endDate, $displayPeriod);
        }

        $query = $this->scopeCompany(AccountsInvoice::query(), $companyId)
            ->with(['customer:id,display_name,company_name,first_name,last_name,exchange_rates']);

        if ($includeItems) {
            $query->with(['items']);
        }

        $dateColumn = $dateBy === 'due_date' ? 'due_date' : 'invoice_date';
        if ($startDate) {
            $query->whereDate($dateColumn, '>=', $startDate->toDateString());
        }
        if ($endDate) {
            $query->whereDate($dateColumn, '<=', $endDate->toDateString());
        }

        $statusFilter = trim((string) ($filters['status'] ?? ''));
        if ($statusFilter !== '') {
            if (strtolower($statusFilter) !== 'all') {
                $query->whereRaw('LOWER(status) = ?', [strtolower($statusFilter)]);
            }
        } else {
            // Zoho Books Invoice Details excludes Draft & Void by default
            $query->whereRaw("LOWER(COALESCE(status, 'draft')) NOT IN ('draft', 'void')");
        }

        if (!empty($filters['customer_id'])) {
            $query->where('customer_id', (int) $filters['customer_id']);
        }
        if (!empty($filters['salesperson_id'])) {
            $query->where('salesperson_id', (int) $filters['salesperson_id']);
        }
        if (!empty($filters['currency']) && strtoupper((string) $filters['currency']) !== 'ALL') {
            $query->whereRaw('UPPER(COALESCE(currency, ?)) = ?', [\App\Models\RegionalSetting::getDefaultCurrency($companyId), strtoupper(trim((string) $filters['currency']))]);
        }
        if (!empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $query->where(function ($q) use ($s) {
                $q->where('invoice_number', 'like', "%{$s}%")
                    ->orWhere('order_number', 'like', "%{$s}%")
                    ->orWhere('customer_name', 'like', "%{$s}%")
                    ->orWhere('subject', 'like', "%{$s}%");
            });
        }

        $invoices = $query->orderByDesc($dateColumn)->orderByDesc('id')->get();
        $empNames = $this->loadEmployeeNamesMap($invoices->pluck('salesperson_id')->filter()->unique()->all());
        $today = Carbon::today()->startOfDay();
        $missingRateCurrencies = [];

        $rows = $invoices->map(function (AccountsInvoice $inv) use ($empNames, $today, $groupBy, $includeItems, &$missingRateCurrencies) {
            $currency = strtoupper((string) ($inv->currency ?: \App\Models\RegionalSetting::getDefaultCurrency()));
            $rate = $this->resolveExchangeRate($inv->customer, $currency, $missingRateCurrencies);
            $customerName = $inv->customer
                ? ($this->resolveCustomerDisplayName($inv->customer) ?: ($inv->customer_name ?? '—'))
                : ($inv->customer_name ?? '—');

            [, , $spName] = $this->resolveSalespersonBucket($inv->salesperson_id, $inv->salesperson, $empNames);

            $totalFcy = (float) $inv->total;
            $balanceFcy = (float) $inv->balance_due;
            $paidFcy = (float) $inv->amount_paid;
            $dueDate = $inv->due_date ? $inv->due_date->copy()->startOfDay() : null;
            $daysOverdue = ($balanceFcy > 0 && $dueDate && $dueDate->lt($today))
                ? (int) $dueDate->diffInDays($today, false)
                : 0;

            $invDateStr = $inv->invoice_date?->toDateString();
            $statusLabel = ucwords(strtolower((string) ($inv->status ?: 'Draft')));

            $row = [
                'id'              => $inv->id,
                'status'          => $statusLabel,
                'invoice_date'    => $invDateStr,
                'due_date'        => $inv->due_date?->toDateString(),
                'invoice_number'  => $inv->invoice_number,
                'order_number'    => $inv->order_number ?? '',
                'customer_id'     => $inv->customer_id,
                'customer_name'   => $customerName,
                'salesperson'     => $spName,
                'payment_terms'   => $inv->payment_terms ?? '',
                'currency'        => $currency,
                'subtotal'        => round((float) $inv->subtotal * $rate, 2),
                'discount_amount' => round((float) $inv->discount_amount * $rate, 2),
                'tax_total'       => round((float) $inv->tax_total * $rate, 2),
                'adjustment'      => round((float) $inv->adjustment * $rate, 2),
                'total'           => round($totalFcy * $rate, 2),
                'amount_paid'     => round($paidFcy * $rate, 2),
                'balance_due'     => round($balanceFcy * $rate, 2),
                'total_fcy'       => round($totalFcy, 2),
                'balance_due_fcy' => round($balanceFcy, 2),
                'days_overdue'    => $daysOverdue,
                'group_label'     => match ($groupBy) {
                    'customer'    => $customerName,
                    'status'      => $statusLabel,
                    'salesperson' => $spName,
                    'month'       => $inv->invoice_date ? $inv->invoice_date->format('M Y') : 'Unknown',
                    default       => null,
                },
            ];

            if ($includeItems) {
                $row['items'] = $inv->items->map(fn ($it) => [
                    'item_id'     => $it->item_id,
                    'name'        => $it->name,
                    'qty'         => (float) $it->qty,
                    'rate'        => (float) $it->rate,
                    'tax'         => (float) $it->tax,
                    'amount'      => (float) $it->amount,
                ])->values()->all();
            }

            return $row;
        });

        $allColumns = [
            ['key' => 'status',          'label' => 'STATUS',            'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'invoice_date',    'label' => 'INVOICE DATE',      'align' => 'left',  'format' => 'date',     'default' => true],
            ['key' => 'due_date',        'label' => 'DUE DATE',          'align' => 'left',  'format' => 'date',     'default' => true],
            ['key' => 'invoice_number',  'label' => 'INVOICE #',         'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'order_number',    'label' => 'ORDER NUMBER',      'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'customer_name',   'label' => 'CUSTOMER NAME',     'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'total',           'label' => 'TOTAL',             'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'balance_due',     'label' => 'BALANCE DUE',       'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'salesperson',     'label' => 'SALESPERSON',       'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'payment_terms',   'label' => 'PAYMENT TERMS',     'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'currency',        'label' => 'CURRENCY',          'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'subtotal',        'label' => 'SUBTOTAL',          'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'discount_amount', 'label' => 'DISCOUNT',          'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'tax_total',       'label' => 'TAX TOTAL',         'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'adjustment',      'label' => 'ADJUSTMENT',        'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'amount_paid',     'label' => 'AMOUNT PAID',       'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'total_fcy',       'label' => 'TOTAL (FCY)',       'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'balance_due_fcy', 'label' => 'BALANCE DUE (FCY)', 'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'days_overdue',    'label' => 'DAYS OVERDUE',      'align' => 'right', 'format' => 'number',   'default' => false],
        ];

        $columns = $this->filterRequestedColumns($allColumns, $filters['columns'] ?? null);
        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'invoice_date', $filters['sort_dir'] ?? 'desc', [
            'invoice_date', 'due_date', 'invoice_number', 'customer_name', 'status', 'total', 'balance_due', 'days_overdue',
        ]);

        $byStatus = $rows->groupBy('status')->map(fn (Collection $g, string $status) => [
            'status'      => $status,
            'count'       => $g->count(),
            'total'       => round((float) $g->sum('total'), 2),
            'balance_due' => round((float) $g->sum('balance_due'), 2),
        ])->values();

        $summary = [
            'total_invoices'    => $rows->count(),
            'total_amount'      => round((float) $rows->sum('total'), 2),
            'total_tax'         => round((float) $rows->sum('tax_total'), 2),
            'total_paid'        => round((float) $rows->sum('amount_paid'), 2),
            'total_balance_due' => round((float) $rows->sum('balance_due'), 2),
        ];

        $chartData = [
            'labels'   => $byStatus->pluck('status')->all(),
            'datasets' => [
                ['label' => 'Total (INR)', 'data' => $byStatus->pluck('total')->all()],
                ['label' => 'Balance Due (INR)', 'data' => $byStatus->pluck('balance_due')->all()],
            ],
        ];

        $groups = $groupBy !== 'none'
            ? $this->buildGroupedSections($rows, 'group_label', ['total', 'amount_paid', 'balance_due'])
            : [];

        return $this->formatPayload(
            companyId: $companyId,
            reportKey: 'invoice_details',
            reportName: 'Invoice Details',
            category: 'Receivables',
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
                'missing_exchange_rate_currencies' => array_values(array_unique($missingRateCurrencies)),
            ],
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate
        );
    }

    /* =====================================================================
     * 4. Sales Order Details
     * ===================================================================== */

    public function salesOrderDetails(?int $companyId, array $filters): array
    {
        [$dateRangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'this_year',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        $dateBy = $this->normalizeEnum($filters['date_by'] ?? 'order_date', ['order_date', 'shipment_date'], 'order_date');
        $groupBy = $this->normalizeEnum($filters['group_by'] ?? 'none', ['none', 'customer', 'status', 'salesperson', 'month'], 'none');
        $includeItems = filter_var($filters['include_items'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if (!Schema::hasTable('accounts_sales_orders')) {
            return $this->emptyDetailPayload($companyId, 'sales_order_details', 'Sales Order Details', 'Receivables', $dateRangeKey, $startDate, $endDate, $displayPeriod);
        }

        $query = $this->scopeCompany(AccountsSalesOrder::query(), $companyId)
            ->with(['customer:id,display_name,company_name,first_name,last_name,exchange_rates'])
            ->withCount('items as item_count');

        if ($includeItems) {
            $query->with(['items']);
        }

        $dateColumn = $dateBy === 'shipment_date' ? 'shipment_date' : 'order_date';
        if ($startDate) {
            $query->whereDate($dateColumn, '>=', $startDate->toDateString());
        }
        if ($endDate) {
            $query->whereDate($dateColumn, '<=', $endDate->toDateString());
        }

        if (!empty($filters['status']) && strtolower((string) $filters['status']) !== 'all') {
            $query->whereRaw('LOWER(status) = ?', [strtolower(trim((string) $filters['status']))]);
        }
        if (!empty($filters['customer_id'])) {
            $query->where('customer_id', (int) $filters['customer_id']);
        }
        if (!empty($filters['salesperson_id'])) {
            $query->where('salesperson_id', (int) $filters['salesperson_id']);
        }
        if (!empty($filters['delivery_method'])) {
            $query->where('delivery_method', trim((string) $filters['delivery_method']));
        }
        if (!empty($filters['currency']) && strtoupper((string) $filters['currency']) !== 'ALL') {
            $query->whereRaw('UPPER(COALESCE(currency, ?)) = ?', [\App\Models\RegionalSetting::getDefaultCurrency($companyId), strtoupper(trim((string) $filters['currency']))]);
        }
        if (!empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $query->where(function ($q) use ($s) {
                $q->where('sales_order_number', 'like', "%{$s}%")
                    ->orWhere('reference_number', 'like', "%{$s}%")
                    ->orWhere('customer_name', 'like', "%{$s}%");
            });
        }

        $orders = $query->orderByDesc($dateColumn)->orderByDesc('id')->get();
        $empNames = $this->loadEmployeeNamesMap($orders->pluck('salesperson_id')->filter()->unique()->all());
        $missingRateCurrencies = [];

        $rows = $orders->map(function (AccountsSalesOrder $so) use ($empNames, $groupBy, $includeItems, &$missingRateCurrencies) {
            $currency = strtoupper((string) ($so->currency ?: \App\Models\RegionalSetting::getDefaultCurrency()));
            $rate = $this->resolveExchangeRate($so->customer, $currency, $missingRateCurrencies);
            $customerName = $so->customer
                ? ($this->resolveCustomerDisplayName($so->customer) ?: ($so->customer_name ?? '—'))
                : ($so->customer_name ?? '—');

            [, , $spName] = $this->resolveSalespersonBucket($so->salesperson_id, $so->salesperson_name, $empNames);
            $statusLabel = ucwords(strtolower((string) ($so->status ?: 'draft')));
            $totalFcy = (float) $so->total;

            $row = [
                'id'                 => $so->id,
                'status'             => $statusLabel,
                'order_date'         => $so->order_date?->toDateString(),
                'shipment_date'      => $so->shipment_date?->toDateString(),
                'sales_order_number' => $so->sales_order_number,
                'reference_number'   => $so->reference_number ?? '',
                'customer_id'        => $so->customer_id,
                'customer_name'      => $customerName,
                'salesperson_name'   => $spName,
                'delivery_method'    => $so->delivery_method ?? '',
                'payment_terms'      => $so->payment_terms ?? '',
                'currency'           => $currency,
                'subtotal'           => round((float) $so->subtotal * $rate, 2),
                'discount_amount'    => round((float) $so->discount_amount * $rate, 2),
                'gst_total'          => round((float) $so->gst_total * $rate, 2),
                'adjustment'         => round((float) $so->adjustment * $rate, 2),
                'total'              => round($totalFcy * $rate, 2),
                'total_fcy'          => round($totalFcy, 2),
                'item_count'         => (int) ($so->item_count ?? 0),
                'group_label'        => match ($groupBy) {
                    'customer'    => $customerName,
                    'status'      => $statusLabel,
                    'salesperson' => $spName,
                    'month'       => $so->order_date ? $so->order_date->format('M Y') : 'Unknown',
                    default       => null,
                },
            ];

            if ($includeItems) {
                $row['items'] = $so->items->map(fn ($it) => [
                    'item_id'     => $it->item_id,
                    'item_name'   => $it->item_name,
                    'quantity'    => (float) $it->quantity,
                    'rate'        => (float) $it->rate,
                    'gst_percent' => (float) $it->gst_percent,
                    'gst_amount'  => (float) $it->gst_amount,
                    'amount'      => (float) $it->amount,
                ])->values()->all();
            }

            return $row;
        });

        $allColumns = [
            ['key' => 'status',             'label' => 'STATUS',             'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'order_date',         'label' => 'ORDER DATE',         'align' => 'left',  'format' => 'date',     'default' => true],
            ['key' => 'shipment_date',      'label' => 'SHIPMENT DATE',      'align' => 'left',  'format' => 'date',     'default' => true],
            ['key' => 'sales_order_number', 'label' => 'SALES ORDER #',      'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'reference_number',   'label' => 'REFERENCE #',        'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'customer_name',      'label' => 'CUSTOMER NAME',      'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'total',              'label' => 'AMOUNT',             'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'salesperson_name',   'label' => 'SALESPERSON',        'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'delivery_method',    'label' => 'DELIVERY METHOD',    'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'payment_terms',      'label' => 'PAYMENT TERMS',      'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'currency',           'label' => 'CURRENCY',           'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'subtotal',           'label' => 'SUBTOTAL',           'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'discount_amount',    'label' => 'DISCOUNT',           'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'gst_total',          'label' => 'GST TOTAL',          'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'adjustment',         'label' => 'ADJUSTMENT',         'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'total_fcy',          'label' => 'AMOUNT (FCY)',       'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'item_count',         'label' => 'ITEM COUNT',         'align' => 'right', 'format' => 'number',   'default' => false],
        ];

        $columns = $this->filterRequestedColumns($allColumns, $filters['columns'] ?? null);
        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'order_date', $filters['sort_dir'] ?? 'desc', [
            'order_date', 'shipment_date', 'sales_order_number', 'customer_name', 'status', 'total',
        ]);

        $byStatus = $rows->groupBy('status')->map(fn (Collection $g, string $status) => [
            'status' => $status,
            'count'  => $g->count(),
            'total'  => round((float) $g->sum('total'), 2),
        ])->values();

        $summary = [
            'total_sales_orders' => $rows->count(),
            'total_amount'       => round((float) $rows->sum('total'), 2),
            'total_gst'          => round((float) $rows->sum('gst_total'), 2),
        ];

        $chartData = [
            'labels'   => $byStatus->pluck('status')->all(),
            'datasets' => [
                ['label' => 'Order Amount (INR)', 'data' => $byStatus->pluck('total')->all()],
            ],
        ];

        $groups = $groupBy !== 'none'
            ? $this->buildGroupedSections($rows, 'group_label', ['total'])
            : [];

        return $this->formatPayload(
            companyId: $companyId,
            reportKey: 'sales_order_details',
            reportName: 'Sales Order Details',
            category: 'Receivables',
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
                'missing_exchange_rate_currencies' => array_values(array_unique($missingRateCurrencies)),
            ],
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate
        );
    }

    /* =====================================================================
     * 5. Delivery Challan Details
     * ===================================================================== */

    public function deliveryChallanDetails(?int $companyId, array $filters): array
    {
        [$dateRangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'this_year',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        $groupBy = $this->normalizeEnum($filters['group_by'] ?? 'none', ['none', 'customer', 'status', 'challan_type', 'month'], 'none');
        $includeItems = filter_var($filters['include_items'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if (!Schema::hasTable('delivery_challans')) {
            return $this->emptyDetailPayload($companyId, 'delivery_challan_details', 'Delivery Challan Details', 'Receivables', $dateRangeKey, $startDate, $endDate, $displayPeriod);
        }

        $query = $this->scopeCompany(DeliveryChallan::query(), $companyId)
            ->with(['customer:id,display_name,company_name,first_name,last_name,exchange_rates'])
            ->withCount('items as item_count')
            ->withSum('items as total_quantity', 'quantity');

        if ($includeItems) {
            $query->with(['items']);
        }

        if ($startDate) {
            $query->whereDate('challan_date', '>=', $startDate->toDateString());
        }
        if ($endDate) {
            $query->whereDate('challan_date', '<=', $endDate->toDateString());
        }
        if (!empty($filters['status']) && strtolower((string) $filters['status']) !== 'all') {
            $query->whereRaw('LOWER(status) = ?', [strtolower(trim((string) $filters['status']))]);
        }
        if (!empty($filters['challan_type']) && strtolower((string) $filters['challan_type']) !== 'all') {
            $query->whereRaw('LOWER(challan_type) = ?', [strtolower(trim((string) $filters['challan_type']))]);
        }
        if (!empty($filters['customer_id'])) {
            $query->where('customer_id', (int) $filters['customer_id']);
        }
        if (!empty($filters['currency']) && strtoupper((string) $filters['currency']) !== 'ALL') {
            $query->whereRaw('UPPER(COALESCE(currency, ?)) = ?', [\App\Models\RegionalSetting::getDefaultCurrency($companyId), strtoupper(trim((string) $filters['currency']))]);
        }
        if (!empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $query->where(function ($q) use ($s) {
                $q->where('challan_number', 'like', "%{$s}%")
                    ->orWhere('customer_name', 'like', "%{$s}%")
                    ->orWhere('challan_type', 'like', "%{$s}%")
                    ->orWhere('subject', 'like', "%{$s}%");
            });
        }

        $challans = $query->orderByDesc('challan_date')->orderByDesc('id')->get();
        $missingRateCurrencies = [];

        $rows = $challans->map(function (DeliveryChallan $dc) use ($groupBy, $includeItems, &$missingRateCurrencies) {
            $currency = strtoupper((string) ($dc->currency ?: \App\Models\RegionalSetting::getDefaultCurrency()));
            $rate = $this->resolveExchangeRate($dc->customer, $currency, $missingRateCurrencies);
            $customerName = $dc->customer
                ? ($this->resolveCustomerDisplayName($dc->customer) ?: ($dc->customer_name ?? '—'))
                : ($dc->customer_name ?? '—');

            $statusLabel = ucwords(strtolower((string) ($dc->status ?: 'draft')));
            $challanType = $dc->challan_type ?: 'Others';
            $totalFcy = (float) $dc->total;

            $row = [
                'id'             => $dc->id,
                'status'         => $statusLabel,
                'challan_date'   => $dc->challan_date?->toDateString(),
                'challan_number' => $dc->challan_number,
                'challan_type'   => $challanType,
                'customer_id'    => $dc->customer_id,
                'customer_name'  => $customerName,
                'subject'        => $dc->subject ?? '',
                'currency'       => $currency,
                'total_quantity' => round((float) ($dc->total_quantity ?? 0), 2),
                'item_count'     => (int) ($dc->item_count ?? 0),
                'subtotal'       => round((float) $dc->subtotal * $rate, 2),
                'gst_amount'     => round((float) $dc->gst_amount * $rate, 2),
                'total'          => round($totalFcy * $rate, 2),
                'total_fcy'      => round($totalFcy, 2),
                'group_label'    => match ($groupBy) {
                    'customer'     => $customerName,
                    'status'       => $statusLabel,
                    'challan_type' => $challanType,
                    'month'        => $dc->challan_date ? $dc->challan_date->format('M Y') : 'Unknown',
                    default        => null,
                },
            ];

            if ($includeItems) {
                $row['items'] = $dc->items->map(fn ($it) => [
                    'item_id'    => $it->item_id,
                    'item_name'  => $it->item_name,
                    'quantity'   => (float) $it->quantity,
                    'rate'       => (float) $it->rate,
                    'gst_rate'   => (float) $it->gst_rate,
                    'gst_amount' => (float) $it->gst_amount,
                    'amount'     => (float) $it->amount,
                ])->values()->all();
            }

            return $row;
        });

        $allColumns = [
            ['key' => 'status',         'label' => 'STATUS',             'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'challan_date',   'label' => 'CHALLAN DATE',       'align' => 'left',  'format' => 'date',     'default' => true],
            ['key' => 'challan_number', 'label' => 'DELIVERY CHALLAN #', 'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'challan_type',   'label' => 'CHALLAN TYPE',       'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'customer_name',  'label' => 'CUSTOMER NAME',      'align' => 'left',  'format' => 'text',     'default' => true],
            ['key' => 'total_quantity', 'label' => 'TOTAL QUANTITY',     'align' => 'right', 'format' => 'number',   'default' => true],
            ['key' => 'total',          'label' => 'AMOUNT',             'align' => 'right', 'format' => 'currency', 'default' => true],
            ['key' => 'subject',        'label' => 'SUBJECT',            'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'currency',       'label' => 'CURRENCY',           'align' => 'left',  'format' => 'text',     'default' => false],
            ['key' => 'item_count',     'label' => 'ITEM COUNT',         'align' => 'right', 'format' => 'number',   'default' => false],
            ['key' => 'subtotal',       'label' => 'SUBTOTAL',           'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'gst_amount',     'label' => 'GST AMOUNT',         'align' => 'right', 'format' => 'currency', 'default' => false],
            ['key' => 'total_fcy',      'label' => 'AMOUNT (FCY)',       'align' => 'right', 'format' => 'currency', 'default' => false],
        ];

        $columns = $this->filterRequestedColumns($allColumns, $filters['columns'] ?? null);
        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'challan_date', $filters['sort_dir'] ?? 'desc', [
            'challan_date', 'challan_number', 'challan_type', 'customer_name', 'status', 'total_quantity', 'total',
        ]);

        $byStatus = $rows->groupBy('status')->map(fn (Collection $g, string $status) => [
            'status'         => $status,
            'count'          => $g->count(),
            'total_quantity' => round((float) $g->sum('total_quantity'), 2),
            'total'          => round((float) $g->sum('total'), 2),
        ])->values();

        $byType = $rows->groupBy('challan_type')->map(fn (Collection $g, string $type) => [
            'challan_type'   => $type,
            'count'          => $g->count(),
            'total_quantity' => round((float) $g->sum('total_quantity'), 2),
            'total'          => round((float) $g->sum('total'), 2),
        ])->values();

        $summary = [
            'total_challans' => $rows->count(),
            'total_quantity' => round((float) $rows->sum('total_quantity'), 2),
            'total_amount'   => round((float) $rows->sum('total'), 2),
            'total_gst'      => round((float) $rows->sum('gst_amount'), 2),
        ];

        $chartData = [
            'labels'   => $byType->pluck('challan_type')->all(),
            'datasets' => [
                ['label' => 'Challan Amount (INR)', 'data' => $byType->pluck('total')->all()],
            ],
        ];

        $groups = $groupBy !== 'none'
            ? $this->buildGroupedSections($rows, 'group_label', ['total_quantity', 'total'])
            : [];

        return $this->formatPayload(
            companyId: $companyId,
            reportKey: 'delivery_challan_details',
            reportName: 'Delivery Challan Details',
            category: 'Receivables',
            displayPeriod: $displayPeriod,
            columns: $columns,
            availableColumns: $allColumns,
            rows: $rows->values()->all(),
            summary: $summary,
            groups: $groups,
            chartData: $chartData,
            meta: [
                'group_by'                         => $groupBy,
                'by_status'                        => $byStatus->all(),
                'by_challan_type'                  => $byType->all(),
                'missing_exchange_rate_currencies' => array_values(array_unique($missingRateCurrencies)),
            ],
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate
        );
    }

    /* =====================================================================
     * Shared Aging & Point-in-Time Collection Engine
     * ===================================================================== */

    private function collectOpenReceivables(
        ?int $companyId,
        Carbon $asOf,
        string $agingBy,
        string $entities,
        array $filters
    ): array {
        $rows = collect();
        $missingRateCurrencies = [];
        $buckets = $this->buildAgingBuckets(
            max(1, min(6, (int) ($filters['interval_count'] ?? 4))),
            max(1, min(90, (int) ($filters['interval_days'] ?? 15)))
        );

        $today = Carbon::today()->startOfDay();
        $asOfStr = $asOf->toDateString();
        $needHistoricalReconstruction = $asOf->lt($today);
        $empNames = [];

        // 1. Invoices
        if (in_array($entities, ['invoice', 'all'], true) && Schema::hasTable('accounts_invoices')) {
            $invQuery = $this->scopeCompany(AccountsInvoice::query(), $companyId)
                ->with(['customer:id,display_name,company_name,first_name,last_name,email,mobile,work_phone,exchange_rates'])
                ->whereDate('invoice_date', '<=', $asOfStr)
                ->whereRaw("LOWER(COALESCE(status, 'draft')) NOT IN ('draft', 'void')");

            if (!empty($filters['customer_id'])) {
                $invQuery->where('customer_id', (int) $filters['customer_id']);
            }
            if (!empty($filters['salesperson_id'])) {
                $invQuery->where('salesperson_id', (int) $filters['salesperson_id']);
            }
            if (!empty($filters['currency']) && strtoupper((string) $filters['currency']) !== 'ALL') {
                $invQuery->whereRaw('UPPER(COALESCE(currency, ?)) = ?', [\App\Models\RegionalSetting::getDefaultCurrency($companyId), strtoupper(trim((string) $filters['currency']))]);
            }
            if (!empty($filters['status']) && strtolower((string) $filters['status']) !== 'all') {
                $invQuery->whereRaw('LOWER(status) = ?', [strtolower(trim((string) $filters['status']))]);
            }
            if (!empty($filters['search'])) {
                $s = trim((string) $filters['search']);
                $invQuery->where(function ($q) use ($s) {
                    $q->where('invoice_number', 'like', "%{$s}%")
                        ->orWhere('customer_name', 'like', "%{$s}%")
                        ->orWhere('order_number', 'like', "%{$s}%");
                });
            }
            if (!$needHistoricalReconstruction) {
                $invQuery->where('balance_due', '>', 0);
            }

            $invoices = $invQuery->get();
            $empNames = $this->loadEmployeeNamesMap($invoices->pluck('salesperson_id')->filter()->unique()->all());

            $afterPaymentsByInvoice = $needHistoricalReconstruction
                ? $this->loadPaymentsAfterAsOf($companyId, $asOfStr, $invoices)
                : [];

            foreach ($invoices as $inv) {
                $totalFcy = (float) $inv->total;
                $balanceFcy = $needHistoricalReconstruction
                    ? min($totalFcy, max(0.0, round((float) $inv->balance_due + ($afterPaymentsByInvoice[$inv->id] ?? 0.0), 2)))
                    : round((float) $inv->balance_due, 2);

                if ($balanceFcy <= 0.004) {
                    continue;
                }

                $currency = strtoupper((string) ($inv->currency ?: \App\Models\RegionalSetting::getDefaultCurrency()));
                $rate = $this->resolveExchangeRate($inv->customer, $currency, $missingRateCurrencies);

                $basisDate = ($agingBy === 'due_date' && $inv->due_date)
                    ? $inv->due_date->copy()->startOfDay()
                    : $inv->invoice_date->copy()->startOfDay();

                $ageDays = (int) $basisDate->diffInDays($asOf, false);
                $bucket = $this->matchBucket($ageDays, $buckets);

                $customerName = $inv->customer
                    ? ($this->resolveCustomerDisplayName($inv->customer) ?: ($inv->customer_name ?? '—'))
                    : ($inv->customer_name ?? '—');
                [$spKey, , $spName] = $this->resolveSalespersonBucket($inv->salesperson_id, $inv->salesperson, $empNames);

                $paidFcy = max(0.0, round($totalFcy - $balanceFcy, 2));

                $rows->push([
                    'id'                 => 'inv_' . $inv->id,
                    'entity_id'          => $inv->id,
                    'entity_type'        => 'Invoice',
                    'date'               => $inv->invoice_date?->toDateString(),
                    'due_date'           => $inv->due_date?->toDateString(),
                    'transaction_number' => $inv->invoice_number,
                    'order_number'       => $inv->order_number ?? '',
                    'status'             => ucwords(strtolower((string) ($inv->status ?: 'Sent'))),
                    'customer_id'        => $inv->customer_id,
                    'customer_name'      => $customerName,
                    'customer_email'     => $inv->customer?->email ?? ($inv->customer_email ?? ''),
                    'customer_phone'     => $inv->customer?->mobile ?? ($inv->customer?->work_phone ?? ''),
                    'salesperson_key'    => $spKey,
                    'salesperson_name'   => $spName,
                    'payment_terms'      => $inv->payment_terms ?? '',
                    'currency'           => $currency,
                    'age_days'           => $ageDays,
                    'age_label'          => $ageDays <= 0 ? 'Current' : "{$ageDays} Days",
                    'bucket_key'         => $bucket['key'],
                    'bucket_label'       => $bucket['label'],
                    'amount'             => round($totalFcy * $rate, 2),
                    'amount_paid'        => round($paidFcy * $rate, 2),
                    'balance_due'        => round($balanceFcy * $rate, 2),
                    'amount_fcy'         => round($totalFcy, 2),
                    'balance_due_fcy'    => round($balanceFcy, 2),
                ]);
            }
        }

        // 2. Credit Notes (represented as negative receivable balances when open)
        if (in_array($entities, ['credit_note', 'all'], true) && Schema::hasTable('accounts_credit_notes')) {
            $cnQuery = $this->scopeCompany(AccountsCreditNote::query(), $companyId)
                ->with(['customer:id,display_name,company_name,first_name,last_name,email,mobile,work_phone,exchange_rates'])
                ->whereDate('credit_note_date', '<=', $asOfStr)
                ->whereRaw("LOWER(COALESCE(status, 'draft')) = 'open'")
                ->where('credits_remaining', '>', 0);

            if (!empty($filters['customer_id'])) {
                $cnQuery->where('customer_id', (int) $filters['customer_id']);
            }
            if (!empty($filters['salesperson_id'])) {
                $cnQuery->where('salesperson_id', (int) $filters['salesperson_id']);
            }
            if (!empty($filters['currency']) && strtoupper((string) $filters['currency']) !== 'ALL') {
                $cnQuery->whereRaw('UPPER(COALESCE(currency, ?)) = ?', [\App\Models\RegionalSetting::getDefaultCurrency($companyId), strtoupper(trim((string) $filters['currency']))]);
            }
            if (!empty($filters['search'])) {
                $s = trim((string) $filters['search']);
                $cnQuery->where(function ($q) use ($s) {
                    $q->where('credit_note_number', 'like', "%{$s}%")
                        ->orWhere('customer_name', 'like', "%{$s}%")
                        ->orWhere('reference_number', 'like', "%{$s}%");
                });
            }

            $creditNotes = $cnQuery->get();
            if ($creditNotes->isNotEmpty()) {
                $cnEmpNames = $this->loadEmployeeNamesMap($creditNotes->pluck('salesperson_id')->filter()->unique()->all());
                $empNames = $empNames + $cnEmpNames;
            }

            foreach ($creditNotes as $cn) {
                $remFcy = round((float) $cn->credits_remaining, 2);
                if ($remFcy <= 0.004) {
                    continue;
                }

                $currency = strtoupper((string) ($cn->currency ?: \App\Models\RegionalSetting::getDefaultCurrency()));
                $rate = $this->resolveExchangeRate($cn->customer, $currency, $missingRateCurrencies);
                $basisDate = $cn->credit_note_date->copy()->startOfDay();
                $ageDays = (int) $basisDate->diffInDays($asOf, false);
                $bucket = $this->matchBucket($ageDays, $buckets);

                $customerName = $cn->customer
                    ? ($this->resolveCustomerDisplayName($cn->customer) ?: ($cn->customer_name ?? '—'))
                    : ($cn->customer_name ?? '—');
                [$spKey, , $spName] = $this->resolveSalespersonBucket($cn->salesperson_id, $cn->salesperson_name, $empNames);

                $totalFcy = (float) $cn->total;

                $rows->push([
                    'id'                 => 'cn_' . $cn->id,
                    'entity_id'          => $cn->id,
                    'entity_type'        => 'Credit Note',
                    'date'               => $cn->credit_note_date?->toDateString(),
                    'due_date'           => null,
                    'transaction_number' => $cn->credit_note_number,
                    'order_number'       => $cn->reference_number ?? '',
                    'status'             => 'Open',
                    'customer_id'        => $cn->customer_id,
                    'customer_name'      => $customerName,
                    'customer_email'     => $cn->customer?->email ?? '',
                    'customer_phone'     => $cn->customer?->mobile ?? ($cn->customer?->work_phone ?? ''),
                    'salesperson_key'    => $spKey,
                    'salesperson_name'   => $spName,
                    'payment_terms'      => '',
                    'currency'           => $currency,
                    'age_days'           => $ageDays,
                    'age_label'          => $ageDays <= 0 ? 'Current' : "{$ageDays} Days",
                    'bucket_key'         => $bucket['key'],
                    'bucket_label'       => $bucket['label'],
                    'amount'             => round(-$totalFcy * $rate, 2),
                    'amount_paid'        => round((float) $cn->credits_used * $rate, 2),
                    'balance_due'        => round(-$remFcy * $rate, 2),
                    'amount_fcy'         => round(-$totalFcy, 2),
                    'balance_due_fcy'    => round(-$remFcy, 2),
                ]);
            }
        }

        return [
            'rows'                    => $rows,
            'missing_rate_currencies' => array_values(array_unique($missingRateCurrencies)),
        ];
    }

    /**
     * Sum payments recorded AFTER as_of per invoice ID, deduplicating across
     * accounts_invoice_payments and payment_receipt_invoices.
     *
     * @return array<int, float>
     */
    private function loadPaymentsAfterAsOf(?int $companyId, string $asOfStr, Collection $invoices): array
    {
        if ($invoices->isEmpty()) {
            return [];
        }

        $invoiceIds = $invoices->pluck('id')->all();
        $byInv = [];
        $seenPaymentNumbers = [];

        if (Schema::hasTable('accounts_invoice_payments')) {
            $pays = $this->scopeCompany(AccountsInvoicePayment::query(), $companyId)
                ->whereIn('invoice_id', $invoiceIds)
                ->whereDate('payment_date', '>', $asOfStr)
                ->get(['invoice_id', 'payment_number', 'amount']);

            foreach ($pays as $p) {
                $invId = (int) $p->invoice_id;
                $byInv[$invId] = ($byInv[$invId] ?? 0.0) + (float) $p->amount;
                if (!empty($p->payment_number)) {
                    $seenPaymentNumbers[strtolower(trim((string) $p->payment_number))] = true;
                }
            }
        }

        if (Schema::hasTable('payment_receipts') && Schema::hasTable('payment_receipt_invoices')) {
            $invNumberToIds = [];
            foreach ($invoices as $inv) {
                $numKey = strtolower(trim((string) $inv->invoice_number));
                if ($numKey !== '') {
                    $invNumberToIds[$numKey][] = [
                        'id'          => (int) $inv->id,
                        'customer_id' => $inv->customer_id ? (int) $inv->customer_id : null,
                    ];
                }
            }

            if (!empty($invNumberToIds)) {
                $receiptRows = DB::table('payment_receipt_invoices as pri')
                    ->join('payment_receipts as pr', 'pr.id', '=', 'pri.payment_receipt_id')
                    ->whereNull('pr.deleted_at')
                    ->whereDate('pr.payment_date', '>', $asOfStr)
                    ->where(function ($q) {
                        $q->whereNull('pr.status')
                            ->orWhereNotIn(DB::raw('LOWER(pr.status)'), ['draft', 'void', 'cancelled']);
                    })
                    ->when($companyId !== null, fn ($q) => $q->where(fn ($sq) => $sq->where('pr.company_id', $companyId)->orWhereNull('pr.company_id')))
                    ->when($companyId === null, fn ($q) => $q->whereNull('pr.company_id'))
                    ->select([
                        'pr.payment_number',
                        'pr.customer_id',
                        'pri.invoice_number',
                        'pri.applied_amount',
                    ])
                    ->get();

                foreach ($receiptRows as $rr) {
                    $pNum = strtolower(trim((string) ($rr->payment_number ?? '')));
                    if ($pNum !== '' && isset($seenPaymentNumbers[$pNum])) {
                        continue;
                    }
                    $invNum = strtolower(trim((string) ($rr->invoice_number ?? '')));
                    $candidates = $invNumberToIds[$invNum] ?? [];
                    foreach ($candidates as $cand) {
                        if ($cand['customer_id'] === null || $rr->customer_id === null || $cand['customer_id'] === (int) $rr->customer_id) {
                            $byInv[$cand['id']] = ($byInv[$cand['id']] ?? 0.0) + (float) $rr->applied_amount;
                            break;
                        }
                    }
                }
            }
        }

        return $byInv;
    }

    private function buildAgingBuckets(int $intervalCount, int $intervalDays): array
    {
        $buckets = [
            ['key' => 'current', 'label' => 'CURRENT', 'min' => null, 'max' => 0],
        ];

        for ($i = 1; $i <= $intervalCount; $i++) {
            $min = (($i - 1) * $intervalDays) + 1;
            $max = $i * $intervalDays;
            $buckets[] = [
                'key'   => "bucket_{$i}",
                'label' => "{$min}-{$max} DAYS",
                'min'   => $min,
                'max'   => $max,
            ];
        }

        $overThreshold = $intervalCount * $intervalDays;
        $buckets[] = [
            'key'   => 'bucket_over',
            'label' => "> {$overThreshold} DAYS",
            'min'   => $overThreshold + 1,
            'max'   => null,
        ];

        return $buckets;
    }

    private function matchBucket(int $ageDays, array $buckets): array
    {
        if ($ageDays <= 0) {
            return $buckets[0];
        }

        foreach ($buckets as $b) {
            if ($b['min'] === null) {
                continue;
            }
            if ($b['max'] === null && $ageDays >= $b['min']) {
                return $b;
            }
            if ($b['max'] !== null && $ageDays >= $b['min'] && $ageDays <= $b['max']) {
                return $b;
            }
        }

        return $buckets[count($buckets) - 1];
    }

    /* =====================================================================
     * Helpers
     * ===================================================================== */

    private function scopeCompany(Builder $query, ?int $companyId): Builder
    {
        if ($companyId !== null) {
            return $query->where(function (Builder $q) use ($companyId) {
                $q->where('company_id', $companyId)->orWhereNull('company_id');
            });
        }

        return $query->whereNull('company_id');
    }

    private function resolveAsOfDate(?string $asOf): Carbon
    {
        $parsed = $this->helper->parseDate($asOf);

        return ($parsed ?? Carbon::today())->copy()->startOfDay();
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
            'today'                          => [$now->copy(), $now->copy()],
            'yesterday'                      => [$now->copy()->subDay(), $now->copy()->subDay()],
            'this_week'                      => [$now->copy()->startOfWeek(), $now->copy()->endOfWeek()],
            'previous_week', 'last_week'     => [$now->copy()->subWeek()->startOfWeek(), $now->copy()->subWeek()->endOfWeek()],
            'this_month'                     => [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()],
            'previous_month', 'last_month'   => [$now->copy()->subMonthNoOverflow()->startOfMonth(), $now->copy()->subMonthNoOverflow()->endOfMonth()],
            'this_quarter'                   => [$now->copy()->startOfQuarter(), $now->copy()->endOfQuarter()],
            'previous_quarter', 'last_quarter' => [$now->copy()->subQuarterNoOverflow()->startOfQuarter(), $now->copy()->subQuarterNoOverflow()->endOfQuarter()],
            'previous_year', 'last_year'     => [$fyStart->copy()->subYear(), $fyEnd->copy()->subYear()],
            default                          => [$fyStart, $fyEnd],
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

    private function emptyDetailPayload(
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
