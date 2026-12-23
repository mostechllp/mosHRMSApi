<?php

namespace App\Services\Accounts\Reports;

use App\Models\AccountsCreditNote;
use App\Models\AccountsCreditNoteItem;
use App\Models\AccountsCustomer;
use App\Models\AccountsInvoice;
use App\Models\AccountsInvoiceItem;
use App\Models\AccountsItem;
use App\Models\AccountsSalesChannelIntegration;
use App\Models\Company;
use App\Models\Employee;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SalesReportService
{
    public const DATE_RANGES = [
        ['value' => 'today',            'key' => 'today',            'label' => 'Today'],
        ['value' => 'yesterday',        'key' => 'yesterday',        'label' => 'Yesterday'],
        ['value' => 'this_week',        'key' => 'this_week',        'label' => 'This Week'],
        ['value' => 'previous_week',    'key' => 'previous_week',    'label' => 'Previous Week'],
        ['value' => 'this_month',       'key' => 'this_month',       'label' => 'This Month'],
        ['value' => 'previous_month',   'key' => 'previous_month',   'label' => 'Previous Month'],
        ['value' => 'this_quarter',     'key' => 'this_quarter',     'label' => 'This Quarter'],
        ['value' => 'previous_quarter', 'key' => 'previous_quarter', 'label' => 'Previous Quarter'],
        ['value' => 'this_year',        'key' => 'this_year',        'label' => 'This Year'],
        ['value' => 'previous_year',    'key' => 'previous_year',    'label' => 'Previous Year'],
        ['value' => 'all',              'key' => 'all',              'label' => 'All Time'],
        ['value' => 'custom',           'key' => 'custom',           'label' => 'Custom'],
    ];

    public const COMPARE_WITH_OPTIONS = [
        ['value' => 'none',            'label' => 'None'],
        ['value' => 'previous_period', 'label' => 'Previous Period'],
        ['value' => 'previous_year',   'label' => 'Previous Year'],
    ];

    public const GROUP_BY_OPTIONS = [
        ['value' => 'day',     'label' => 'Day'],
        ['value' => 'week',    'label' => 'Week'],
        ['value' => 'month',   'label' => 'Month'],
        ['value' => 'quarter', 'label' => 'Quarter'],
        ['value' => 'year',    'label' => 'Year'],
    ];

    public function __construct(private readonly BusinessOverviewDataHelper $helper)
    {
    }

    /**
     * Form filter options shared across the 5 Sales Reports.
     */
    public function formOptions(?int $companyId): array
    {
        $customers = collect();
        if (Schema::hasTable('accounts_customers')) {
            $customers = $this->helper->scopeCompany(AccountsCustomer::query(), $companyId)
                ->orderBy('display_name')
                ->get(['id', 'display_name', 'company_name', 'first_name', 'last_name'])
                ->map(fn (AccountsCustomer $c) => [
                    'id'   => $c->id,
                    'name' => $this->resolveCustomerDisplayName($c),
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

        $channelTypes = [
            ['value' => 'shopify',     'label' => 'Shopify'],
            ['value' => 'amazon',      'label' => 'Amazon'],
            ['value' => 'woocommerce', 'label' => 'WooCommerce'],
            ['value' => 'flipkart',    'label' => 'Flipkart'],
            ['value' => 'custom',      'label' => 'Custom'],
        ];

        $currencies = ['INR', 'USD', 'EUR', 'GBP', 'AED', 'SAR', 'JPY', 'RUB', 'CNY'];
        if (Schema::hasTable('accounts_invoices')) {
            $dbCurrencies = $this->helper->scopeCompany(AccountsInvoice::query(), $companyId)
                ->whereNotNull('currency')
                ->distinct()
                ->pluck('currency')
                ->filter()
                ->values()
                ->all();
            $currencies = array_values(array_unique(array_merge($currencies, $dbCurrencies)));
        }

        return [
            'date_ranges'          => self::DATE_RANGES,
            'compare_with_options' => self::COMPARE_WITH_OPTIONS,
            'group_by_options'     => self::GROUP_BY_OPTIONS,
            'customers'            => $customers,
            'items'                => $items,
            'salespersons'         => $salespersons,
            'channel_types'        => $channelTypes,
            'channel_statuses'     => ['active', 'inactive', 'disconnected', 'error'],
            'invoice_statuses'     => ['Sent', 'Unpaid', 'Overdue', 'Partially Paid', 'Paid'],
            'currencies'           => $currencies,
            'base_currency'        => \App\Models\RegionalSetting::getDefaultCurrency($companyId),
        ];
    }

    /**
     * 1. Sales by Customer
     */
    public function salesByCustomer(?int $companyId, array $filters): array
    {
        [$dateRangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'this_year',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        $compareWith = $filters['compare_with'] ?? 'none';
        $includeCreditNotes = filter_var($filters['include_credit_notes'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $current = $this->aggregateSalesByCustomer($companyId, $startDate, $endDate, $filters, $includeCreditNotes);
        $rows = $current['rows'];
        $summary = $current['summary'];

        $columns = [
            ['key' => 'name',           'label' => 'NAME',           'align' => 'left',  'format' => 'text'],
            ['key' => 'invoice_count',  'label' => 'INVOICE COUNT',  'align' => 'right', 'format' => 'number'],
            ['key' => 'sales',          'label' => 'SALES',          'align' => 'right', 'format' => 'currency'],
            ['key' => 'sales_with_tax', 'label' => 'SALES WITH TAX', 'align' => 'right', 'format' => 'currency'],
        ];

        $previousPeriod = null;
        if ($compareWith !== 'none' && $startDate && $endDate) {
            [$prevStart, $prevEnd] = $this->resolveComparisonWindow($startDate, $endDate, $compareWith);
            $previousPeriod = [
                'date_from' => $prevStart->toDateString(),
                'date_to'   => $prevEnd->toDateString(),
            ];
            $prev = $this->aggregateSalesByCustomer($companyId, $prevStart, $prevEnd, $filters, $includeCreditNotes);
            $prevMap = $prev['rows']->keyBy('group_key');

            $rows = $rows->map(function (array $row) use ($prevMap) {
                $prevRow = $prevMap->get($row['group_key']);
                $prevSales = (float) ($prevRow['sales'] ?? 0.0);
                $variance = round($row['sales'] - $prevSales, 2);
                $row['previous_sales'] = round($prevSales, 2);
                $row['previous_sales_with_tax'] = round((float) ($prevRow['sales_with_tax'] ?? 0.0), 2);
                $row['variance'] = $variance;
                $row['variance_percent'] = $this->calcVariancePercent($row['sales'], $prevSales);
                return $row;
            });

            $prevTotalSales = (float) ($prev['summary']['total_sales'] ?? 0.0);
            $summary['previous_total_sales'] = round($prevTotalSales, 2);
            $summary['previous_total_sales_with_tax'] = round((float) ($prev['summary']['total_sales_with_tax'] ?? 0.0), 2);
            $summary['variance'] = round($summary['total_sales'] - $prevTotalSales, 2);
            $summary['variance_percent'] = $this->calcVariancePercent($summary['total_sales'], $prevTotalSales);

            $columns[] = ['key' => 'previous_sales',   'label' => 'PREVIOUS SALES', 'align' => 'right', 'format' => 'currency'];
            $columns[] = ['key' => 'variance',         'label' => 'CHANGE',         'align' => 'right', 'format' => 'currency'];
            $columns[] = ['key' => 'variance_percent', 'label' => 'CHANGE %',       'align' => 'right', 'format' => 'percent'];
        }

        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'sales', $filters['sort_dir'] ?? 'desc', [
            'name', 'invoice_count', 'sales', 'sales_with_tax', 'previous_sales', 'variance',
        ]);

        $topChart = $rows->sortByDesc('sales')->take(10)->values();
        $chartData = [
            'labels'   => $topChart->pluck('name')->all(),
            'datasets' => [
                ['label' => 'Sales',          'data' => $topChart->pluck('sales')->all()],
                ['label' => 'Sales with Tax', 'data' => $topChart->pluck('sales_with_tax')->all()],
            ],
        ];

        return $this->formatReportPayload(
            companyId: $companyId,
            reportKey: 'sales-by-customer',
            reportName: 'Sales by Customer',
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate,
            displayPeriod: $displayPeriod,
            columns: $columns,
            rows: $rows->map(fn (array $r) => collect($r)->except('group_key')->all())->values()->all(),
            summary: $summary,
            chartData: $chartData,
            meta: [
                'compare_with'         => $compareWith,
                'previous_period'      => $previousPeriod,
                'include_credit_notes' => $includeCreditNotes,
                'currencies_used'      => $current['currencies'],
                'has_mixed_currencies' => count($current['currencies']) > 1,
            ]
        );
    }

    /**
     * 2. Sales by Item
     */
    public function salesByItem(?int $companyId, array $filters): array
    {
        [$dateRangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'this_year',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        $compareWith = $filters['compare_with'] ?? 'none';
        $includeCreditNotes = filter_var($filters['include_credit_notes'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $current = $this->aggregateSalesByItem($companyId, $startDate, $endDate, $filters, $includeCreditNotes);
        $rows = $current['rows'];
        $summary = $current['summary'];

        $columns = [
            ['key' => 'item_name',       'label' => 'ITEM NAME',       'align' => 'left',  'format' => 'text'],
            ['key' => 'quantity_sold',   'label' => 'QUANTITY SOLD',   'align' => 'right', 'format' => 'number'],
            ['key' => 'amount',          'label' => 'AMOUNT',          'align' => 'right', 'format' => 'currency'],
            ['key' => 'amount_with_tax', 'label' => 'AMOUNT WITH TAX', 'align' => 'right', 'format' => 'currency'],
            ['key' => 'average_price',   'label' => 'AVERAGE PRICE',   'align' => 'right', 'format' => 'currency'],
        ];

        $previousPeriod = null;
        if ($compareWith !== 'none' && $startDate && $endDate) {
            [$prevStart, $prevEnd] = $this->resolveComparisonWindow($startDate, $endDate, $compareWith);
            $previousPeriod = [
                'date_from' => $prevStart->toDateString(),
                'date_to'   => $prevEnd->toDateString(),
            ];
            $prev = $this->aggregateSalesByItem($companyId, $prevStart, $prevEnd, $filters, $includeCreditNotes);
            $prevMap = $prev['rows']->keyBy('group_key');

            $rows = $rows->map(function (array $row) use ($prevMap) {
                $prevRow = $prevMap->get($row['group_key']);
                $prevAmt = (float) ($prevRow['amount'] ?? 0.0);
                $row['previous_amount'] = round($prevAmt, 2);
                $row['variance'] = round($row['amount'] - $prevAmt, 2);
                $row['variance_percent'] = $this->calcVariancePercent($row['amount'], $prevAmt);
                return $row;
            });

            $prevTotalAmt = (float) ($prev['summary']['total_amount'] ?? 0.0);
            $summary['previous_total_amount'] = round($prevTotalAmt, 2);
            $summary['variance'] = round($summary['total_amount'] - $prevTotalAmt, 2);
            $summary['variance_percent'] = $this->calcVariancePercent($summary['total_amount'], $prevTotalAmt);

            $columns[] = ['key' => 'previous_amount',  'label' => 'PREVIOUS AMOUNT', 'align' => 'right', 'format' => 'currency'];
            $columns[] = ['key' => 'variance',         'label' => 'CHANGE',          'align' => 'right', 'format' => 'currency'];
            $columns[] = ['key' => 'variance_percent', 'label' => 'CHANGE %',        'align' => 'right', 'format' => 'percent'];
        }

        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'amount', $filters['sort_dir'] ?? 'desc', [
            'item_name', 'quantity_sold', 'amount', 'amount_with_tax', 'average_price', 'previous_amount', 'variance',
        ]);

        $topChart = $rows->sortByDesc('amount')->take(10)->values();
        $chartData = [
            'labels'   => $topChart->pluck('item_name')->all(),
            'datasets' => [
                ['label' => 'Amount',        'data' => $topChart->pluck('amount')->all()],
                ['label' => 'Quantity Sold', 'data' => $topChart->pluck('quantity_sold')->all()],
            ],
        ];

        return $this->formatReportPayload(
            companyId: $companyId,
            reportKey: 'sales-by-item',
            reportName: 'Sales by Item',
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate,
            displayPeriod: $displayPeriod,
            columns: $columns,
            rows: $rows->map(fn (array $r) => collect($r)->except('group_key')->all())->values()->all(),
            summary: $summary,
            chartData: $chartData,
            meta: [
                'compare_with'         => $compareWith,
                'previous_period'      => $previousPeriod,
                'include_credit_notes' => $includeCreditNotes,
                'currencies_used'      => $current['currencies'],
                'has_mixed_currencies' => count($current['currencies']) > 1,
            ]
        );
    }

    /**
     * 3. Sales by Salesperson
     */
    public function salesBySalesperson(?int $companyId, array $filters): array
    {
        [$dateRangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'this_year',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        $compareWith = $filters['compare_with'] ?? 'none';
        $current = $this->aggregateSalesBySalesperson($companyId, $startDate, $endDate, $filters);
        $rows = $current['rows'];
        $summary = $current['summary'];

        $columns = [
            ['key' => 'name',                       'label' => 'NAME',                       'align' => 'left',  'format' => 'text'],
            ['key' => 'invoice_count',              'label' => 'INVOICE COUNT',              'align' => 'right', 'format' => 'number'],
            ['key' => 'invoice_sales',              'label' => 'INVOICE SALES',              'align' => 'right', 'format' => 'currency'],
            ['key' => 'invoice_sales_with_tax',     'label' => 'INVOICE SALES WITH TAX',     'align' => 'right', 'format' => 'currency'],
            ['key' => 'credit_note_count',          'label' => 'CREDIT NOTE COUNT',          'align' => 'right', 'format' => 'number'],
            ['key' => 'credit_note_sales',          'label' => 'CREDIT NOTE SALES',          'align' => 'right', 'format' => 'currency'],
            ['key' => 'credit_note_sales_with_tax', 'label' => 'CREDIT NOTE SALES WITH TAX', 'align' => 'right', 'format' => 'currency'],
            ['key' => 'total_sales',                'label' => 'TOTAL SALES',                'align' => 'right', 'format' => 'currency'],
            ['key' => 'total_sales_with_tax',       'label' => 'TOTAL SALES WITH TAX',       'align' => 'right', 'format' => 'currency'],
        ];

        $previousPeriod = null;
        if ($compareWith !== 'none' && $startDate && $endDate) {
            [$prevStart, $prevEnd] = $this->resolveComparisonWindow($startDate, $endDate, $compareWith);
            $previousPeriod = [
                'date_from' => $prevStart->toDateString(),
                'date_to'   => $prevEnd->toDateString(),
            ];
            $prev = $this->aggregateSalesBySalesperson($companyId, $prevStart, $prevEnd, $filters);
            $prevMap = $prev['rows']->keyBy('group_key');

            $rows = $rows->map(function (array $row) use ($prevMap) {
                $prevRow = $prevMap->get($row['group_key']);
                $prevTotal = (float) ($prevRow['total_sales'] ?? 0.0);
                $row['previous_total_sales'] = round($prevTotal, 2);
                $row['variance'] = round($row['total_sales'] - $prevTotal, 2);
                $row['variance_percent'] = $this->calcVariancePercent($row['total_sales'], $prevTotal);
                return $row;
            });

            $prevNet = (float) ($prev['summary']['total_sales'] ?? 0.0);
            $summary['previous_total_sales'] = round($prevNet, 2);
            $summary['variance'] = round($summary['total_sales'] - $prevNet, 2);
            $summary['variance_percent'] = $this->calcVariancePercent($summary['total_sales'], $prevNet);

            $columns[] = ['key' => 'previous_total_sales', 'label' => 'PREVIOUS SALES', 'align' => 'right', 'format' => 'currency'];
            $columns[] = ['key' => 'variance',             'label' => 'CHANGE',         'align' => 'right', 'format' => 'currency'];
            $columns[] = ['key' => 'variance_percent',     'label' => 'CHANGE %',       'align' => 'right', 'format' => 'percent'];
        }

        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'total_sales', $filters['sort_dir'] ?? 'desc', [
            'name', 'invoice_count', 'invoice_sales', 'invoice_sales_with_tax',
            'credit_note_count', 'credit_note_sales', 'total_sales', 'total_sales_with_tax',
        ]);

        $topChart = $rows->sortByDesc('total_sales')->take(10)->values();
        $chartData = [
            'labels'   => $topChart->pluck('name')->all(),
            'datasets' => [
                ['label' => 'Invoice Sales',     'data' => $topChart->pluck('invoice_sales')->all()],
                ['label' => 'Credit Note Sales', 'data' => $topChart->pluck('credit_note_sales')->all()],
                ['label' => 'Total Sales',       'data' => $topChart->pluck('total_sales')->all()],
            ],
        ];

        return $this->formatReportPayload(
            companyId: $companyId,
            reportKey: 'sales-by-salesperson',
            reportName: 'Sales by Salesperson',
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate,
            displayPeriod: $displayPeriod,
            columns: $columns,
            rows: $rows->map(fn (array $r) => collect($r)->except('group_key')->all())->values()->all(),
            summary: $summary,
            chartData: $chartData,
            meta: [
                'compare_with'         => $compareWith,
                'previous_period'      => $previousPeriod,
                'currencies_used'      => $current['currencies'],
                'has_mixed_currencies' => count($current['currencies']) > 1,
            ]
        );
    }

    /**
     * 4. Sales Summary
     */
    public function salesSummary(?int $companyId, array $filters): array
    {
        [$dateRangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'this_month',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        $groupBy = in_array($filters['group_by'] ?? 'day', ['day', 'week', 'month', 'quarter', 'year'], true)
            ? $filters['group_by']
            : 'day';
        $compareWith = $filters['compare_with'] ?? 'none';

        $current = $this->aggregateSalesSummary($companyId, $startDate, $endDate, $filters, $groupBy);
        $rows = $current['rows'];
        $summary = $current['summary'];

        $columns = [
            ['key' => 'period_label',               'label' => 'DATE / PERIOD',              'align' => 'left',  'format' => 'text'],
            ['key' => 'invoice_count',              'label' => 'INVOICE COUNT',              'align' => 'right', 'format' => 'number'],
            ['key' => 'invoice_sales',              'label' => 'INVOICE SALES',              'align' => 'right', 'format' => 'currency'],
            ['key' => 'invoice_sales_with_tax',     'label' => 'INVOICE SALES WITH TAX',     'align' => 'right', 'format' => 'currency'],
            ['key' => 'credit_note_count',          'label' => 'CREDIT NOTE COUNT',          'align' => 'right', 'format' => 'number'],
            ['key' => 'credit_note_sales',          'label' => 'CREDIT NOTE SALES',          'align' => 'right', 'format' => 'currency'],
            ['key' => 'credit_note_sales_with_tax', 'label' => 'CREDIT NOTE SALES WITH TAX', 'align' => 'right', 'format' => 'currency'],
            ['key' => 'total_sales',                'label' => 'TOTAL SALES',                'align' => 'right', 'format' => 'currency'],
            ['key' => 'total_sales_with_tax',       'label' => 'TOTAL SALES WITH TAX',       'align' => 'right', 'format' => 'currency'],
        ];

        $previousPeriod = null;
        if ($compareWith !== 'none' && $startDate && $endDate) {
            [$prevStart, $prevEnd] = $this->resolveComparisonWindow($startDate, $endDate, $compareWith);
            $previousPeriod = [
                'date_from' => $prevStart->toDateString(),
                'date_to'   => $prevEnd->toDateString(),
            ];
            $prev = $this->aggregateSalesSummary($companyId, $prevStart, $prevEnd, $filters, $groupBy);
            $prevTotal = (float) ($prev['summary']['total_sales'] ?? 0.0);
            $summary['previous_total_sales'] = round($prevTotal, 2);
            $summary['previous_total_sales_with_tax'] = round((float) ($prev['summary']['total_sales_with_tax'] ?? 0.0), 2);
            $summary['variance'] = round($summary['total_sales'] - $prevTotal, 2);
            $summary['variance_percent'] = $this->calcVariancePercent($summary['total_sales'], $prevTotal);
        }

        $sortDir = strtolower((string) ($filters['sort_dir'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';
        $rows = $sortDir === 'desc'
            ? $rows->sortByDesc('period_key')->values()
            : $rows->sortBy('period_key')->values();

        $chartRows = $rows->sortBy('period_key')->values();
        $chartData = [
            'labels'   => $chartRows->pluck('period_label')->all(),
            'datasets' => [
                ['label' => 'Invoice Sales',     'data' => $chartRows->pluck('invoice_sales')->all()],
                ['label' => 'Credit Note Sales', 'data' => $chartRows->pluck('credit_note_sales')->all()],
                ['label' => 'Total Sales',       'data' => $chartRows->pluck('total_sales')->all()],
            ],
        ];

        return $this->formatReportPayload(
            companyId: $companyId,
            reportKey: 'sales-summary',
            reportName: 'Sales Summary',
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate,
            displayPeriod: $displayPeriod,
            columns: $columns,
            rows: $rows->all(),
            summary: $summary,
            chartData: $chartData,
            meta: [
                'group_by'             => $groupBy,
                'compare_with'         => $compareWith,
                'previous_period'      => $previousPeriod,
                'currencies_used'      => $current['currencies'],
                'has_mixed_currencies' => count($current['currencies']) > 1,
            ]
        );
    }

    /**
     * 5. Sales Channel Integrations Sync Summary
     */
    public function salesChannelSyncSummary(?int $companyId, array $filters): array
    {
        [$dateRangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'this_month',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        $columns = [
            ['key' => 'channel_name',     'label' => 'CHANNEL',          'align' => 'left',  'format' => 'text'],
            ['key' => 'channel_type',     'label' => 'TYPE',             'align' => 'left',  'format' => 'text'],
            ['key' => 'store_name',       'label' => 'STORE',            'align' => 'left',  'format' => 'text'],
            ['key' => 'status',           'label' => 'STATUS',           'align' => 'left',  'format' => 'text'],
            ['key' => 'last_sync_status', 'label' => 'LAST SYNC STATUS', 'align' => 'left',  'format' => 'text'],
            ['key' => 'last_synced_at',   'label' => 'LAST SYNCED AT',   'align' => 'left',  'format' => 'text'],
            ['key' => 'total_syncs',      'label' => 'TOTAL SYNCS',      'align' => 'right', 'format' => 'number'],
            ['key' => 'successful_syncs', 'label' => 'SUCCESS',          'align' => 'right', 'format' => 'number'],
            ['key' => 'failed_syncs',     'label' => 'FAILED',           'align' => 'right', 'format' => 'number'],
            ['key' => 'orders_synced',    'label' => 'ORDERS SYNCED',    'align' => 'right', 'format' => 'number'],
            ['key' => 'invoices_synced',  'label' => 'INVOICES SYNCED',  'align' => 'right', 'format' => 'number'],
            ['key' => 'items_synced',     'label' => 'ITEMS SYNCED',     'align' => 'right', 'format' => 'number'],
            ['key' => 'customers_synced', 'label' => 'CUSTOMERS SYNCED', 'align' => 'right', 'format' => 'number'],
            ['key' => 'failed_records',   'label' => 'FAILED RECORDS',   'align' => 'right', 'format' => 'number'],
        ];

        $emptySummary = [
            'total_channels'        => 0,
            'active_channels'       => 0,
            'total_syncs'           => 0,
            'successful_syncs'      => 0,
            'failed_syncs'          => 0,
            'total_orders_synced'   => 0,
            'total_invoices_synced' => 0,
            'total_items_synced'    => 0,
            'total_customers_synced'=> 0,
            'total_failed_records'  => 0,
        ];

        if (!Schema::hasTable('accounts_sales_channel_integrations')) {
            return $this->formatReportPayload(
                companyId: $companyId,
                reportKey: 'sales-channel-integrations-sync-summary',
                reportName: 'Sales Channel Integrations Sync Summary',
                dateRangeKey: $dateRangeKey,
                startDate: $startDate,
                endDate: $endDate,
                displayPeriod: $displayPeriod,
                columns: $columns,
                rows: [],
                summary: $emptySummary,
                chartData: ['labels' => [], 'datasets' => []],
                meta: ['schema_ready' => false]
            );
        }

        $hasLogs = Schema::hasTable('accounts_sales_channel_sync_logs');
        $query = $this->helper->scopeCompany(AccountsSalesChannelIntegration::query(), $companyId);

        if (!empty($filters['channel_type']) && strtolower((string) $filters['channel_type']) !== 'all') {
            $query->whereRaw('LOWER(channel_type) = ?', [strtolower(trim((string) $filters['channel_type']))]);
        }
        if (!empty($filters['status']) && strtolower((string) $filters['status']) !== 'all') {
            $query->whereRaw('LOWER(status) = ?', [strtolower(trim((string) $filters['status']))]);
        }
        if (!empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function (Builder $q) use ($search) {
                $q->where('channel_name', 'like', "%{$search}%")
                    ->orWhere('store_name', 'like', "%{$search}%")
                    ->orWhere('channel_type', 'like', "%{$search}%");
            });
        }

        $integrations = $query->orderBy('channel_name')->get();

        $logsByIntegration = collect();
        if ($hasLogs && $integrations->isNotEmpty()) {
            $logsQuery = DB::table('accounts_sales_channel_sync_logs')
                ->whereIn('integration_id', $integrations->pluck('id'))
                ->when($startDate, fn ($q) => $q->whereDate('sync_started_at', '>=', $startDate->toDateString()))
                ->when($endDate, fn ($q) => $q->whereDate('sync_started_at', '<=', $endDate->toDateString()))
                ->selectRaw("
                    integration_id,
                    COUNT(*) as total_syncs,
                    SUM(CASE WHEN LOWER(status) IN ('success', 'partial') THEN 1 ELSE 0 END) as successful_syncs,
                    SUM(CASE WHEN LOWER(status) = 'failed' THEN 1 ELSE 0 END) as failed_syncs,
                    COALESCE(SUM(orders_synced), 0) as orders_synced,
                    COALESCE(SUM(invoices_synced), 0) as invoices_synced,
                    COALESCE(SUM(items_synced), 0) as items_synced,
                    COALESCE(SUM(customers_synced), 0) as customers_synced,
                    COALESCE(SUM(failed_count), 0) as failed_records
                ")
                ->groupBy('integration_id')
                ->get()
                ->keyBy('integration_id');
            $logsByIntegration = $logsQuery;
        }

        $rows = $integrations->map(function (AccountsSalesChannelIntegration $integration) use ($logsByIntegration) {
            $stats = $logsByIntegration->get($integration->id);
            return [
                'integration_id'   => $integration->id,
                'channel_name'     => $integration->channel_name,
                'channel_type'     => $integration->channel_type,
                'store_name'       => $integration->store_name ?? '—',
                'status'           => $integration->status,
                'last_sync_status' => $integration->last_sync_status ?? 'never',
                'last_synced_at'   => $integration->last_synced_at?->toDateTimeString() ?? '—',
                'total_syncs'      => (int) ($stats->total_syncs ?? 0),
                'successful_syncs' => (int) ($stats->successful_syncs ?? 0),
                'failed_syncs'     => (int) ($stats->failed_syncs ?? 0),
                'orders_synced'    => (int) ($stats->orders_synced ?? 0),
                'invoices_synced'  => (int) ($stats->invoices_synced ?? 0),
                'items_synced'     => (int) ($stats->items_synced ?? 0),
                'customers_synced' => (int) ($stats->customers_synced ?? 0),
                'failed_records'   => (int) ($stats->failed_records ?? 0),
            ];
        });

        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'channel_name', $filters['sort_dir'] ?? 'asc', [
            'channel_name', 'channel_type', 'status', 'last_synced_at', 'total_syncs',
            'successful_syncs', 'failed_syncs', 'orders_synced', 'invoices_synced', 'failed_records',
        ]);

        $summary = [
            'total_channels'         => $rows->count(),
            'active_channels'        => $rows->filter(fn ($r) => strtolower((string) $r['status']) === 'active')->count(),
            'total_syncs'            => (int) $rows->sum('total_syncs'),
            'successful_syncs'       => (int) $rows->sum('successful_syncs'),
            'failed_syncs'           => (int) $rows->sum('failed_syncs'),
            'total_orders_synced'    => (int) $rows->sum('orders_synced'),
            'total_invoices_synced'  => (int) $rows->sum('invoices_synced'),
            'total_items_synced'     => (int) $rows->sum('items_synced'),
            'total_customers_synced' => (int) $rows->sum('customers_synced'),
            'total_failed_records'   => (int) $rows->sum('failed_records'),
        ];

        $chartData = [
            'labels'   => $rows->pluck('channel_name')->all(),
            'datasets' => [
                ['label' => 'Orders Synced',   'data' => $rows->pluck('orders_synced')->all()],
                ['label' => 'Invoices Synced', 'data' => $rows->pluck('invoices_synced')->all()],
                ['label' => 'Failed Records',  'data' => $rows->pluck('failed_records')->all()],
            ],
        ];

        return $this->formatReportPayload(
            companyId: $companyId,
            reportKey: 'sales-channel-integrations-sync-summary',
            reportName: 'Sales Channel Integrations Sync Summary',
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate,
            displayPeriod: $displayPeriod,
            columns: $columns,
            rows: $rows->values()->all(),
            summary: $summary,
            chartData: $chartData,
            meta: ['schema_ready' => true]
        );
    }

    /* ------------------------------------------------------------------
     * Internal Aggregators
     * ------------------------------------------------------------------ */

    private function aggregateSalesByCustomer(
        ?int $companyId,
        ?Carbon $startDate,
        ?Carbon $endDate,
        array $filters,
        bool $includeCreditNotes
    ): array {
        $buckets = [];
        $currencies = [];

        if (Schema::hasTable('accounts_invoices')) {
            $invAgg = $this->baseInvoiceQuery($companyId, $startDate, $endDate, $filters)
                ->selectRaw('
                    customer_id,
                    MAX(customer_name) as snapshot_name,
                    COUNT(*) as invoice_count,
                    COALESCE(SUM(COALESCE(total, 0) - COALESCE(tax_total, 0)), 0) as sales,
                    COALESCE(SUM(COALESCE(total, 0)), 0) as sales_with_tax
                ')
                ->groupBy('customer_id')
                ->get();

            $currencies = $this->collectInvoiceCurrencies($companyId, $startDate, $endDate, $filters);

            $customerNames = $this->loadCustomerNamesMap($invAgg->pluck('customer_id')->filter()->unique()->all());

            foreach ($invAgg as $row) {
                $cid = $row->customer_id ? (int) $row->customer_id : null;
                $name = $cid && isset($customerNames[$cid])
                    ? $customerNames[$cid]
                    : (trim((string) ($row->snapshot_name ?? '')) ?: 'Walk-in / Unassigned');
                $key = $cid ? 'cust_' . $cid : 'name_' . strtolower($name);

                if (!isset($buckets[$key])) {
                    $buckets[$key] = [
                        'group_key'      => $key,
                        'customer_id'    => $cid,
                        'name'           => $name,
                        'invoice_count'  => 0,
                        'sales'          => 0.0,
                        'sales_with_tax' => 0.0,
                    ];
                }
                $buckets[$key]['invoice_count'] += (int) $row->invoice_count;
                $buckets[$key]['sales'] += (float) $row->sales;
                $buckets[$key]['sales_with_tax'] += (float) $row->sales_with_tax;
            }
        }

        if ($includeCreditNotes && Schema::hasTable('accounts_credit_notes')) {
            $cnAgg = $this->baseCreditNoteQuery($companyId, $startDate, $endDate, $filters)
                ->selectRaw('
                    customer_id,
                    MAX(customer_name) as snapshot_name,
                    COALESCE(SUM(COALESCE(total, 0) - COALESCE(gst_total, 0)), 0) as cn_sales,
                    COALESCE(SUM(COALESCE(total, 0)), 0) as cn_sales_with_tax
                ')
                ->groupBy('customer_id')
                ->get();

            $customerNames = $this->loadCustomerNamesMap($cnAgg->pluck('customer_id')->filter()->unique()->all());

            foreach ($cnAgg as $row) {
                $cid = $row->customer_id ? (int) $row->customer_id : null;
                $name = $cid && isset($customerNames[$cid])
                    ? $customerNames[$cid]
                    : (trim((string) ($row->snapshot_name ?? '')) ?: 'Walk-in / Unassigned');
                $key = $cid ? 'cust_' . $cid : 'name_' . strtolower($name);

                if (!isset($buckets[$key])) {
                    $buckets[$key] = [
                        'group_key'      => $key,
                        'customer_id'    => $cid,
                        'name'           => $name,
                        'invoice_count'  => 0,
                        'sales'          => 0.0,
                        'sales_with_tax' => 0.0,
                    ];
                }
                $buckets[$key]['sales'] -= (float) $row->cn_sales;
                $buckets[$key]['sales_with_tax'] -= (float) $row->cn_sales_with_tax;
            }
        }

        $search = strtolower(trim((string) ($filters['search'] ?? '')));
        $rows = collect($buckets)
            ->map(function (array $r) {
                $r['sales'] = round($r['sales'], 2);
                $r['sales_with_tax'] = round($r['sales_with_tax'], 2);
                return $r;
            })
            ->when($search !== '', fn (Collection $c) => $c->filter(
                fn (array $r) => str_contains(strtolower($r['name']), $search)
            ))
            ->values();

        return [
            'rows'       => $rows,
            'currencies' => $currencies,
            'summary'    => [
                'total_customers'      => $rows->count(),
                'total_invoices'       => (int) $rows->sum('invoice_count'),
                'total_sales'          => round((float) $rows->sum('sales'), 2),
                'total_sales_with_tax' => round((float) $rows->sum('sales_with_tax'), 2),
            ],
        ];
    }

    private function aggregateSalesByItem(
        ?int $companyId,
        ?Carbon $startDate,
        ?Carbon $endDate,
        array $filters,
        bool $includeCreditNotes
    ): array {
        $buckets = [];
        $currencies = [];

        if (Schema::hasTable('accounts_invoices') && Schema::hasTable('accounts_invoice_items')) {
            $invoices = $this->baseInvoiceQuery($companyId, $startDate, $endDate, $filters)
                ->with('items')
                ->get(['id', 'subtotal', 'discount_amount', 'currency']);

            $currencies = $invoices->pluck('currency')->filter()->unique()->values()->all();

            $itemIds = $invoices->flatMap(fn (AccountsInvoice $inv) => $inv->items->pluck('item_id'))
                ->filter()->unique()->all();
            $itemMap = $this->loadItemsMap($itemIds);

            $filterItemId = !empty($filters['item_id']) ? (int) $filters['item_id'] : null;

            foreach ($invoices as $inv) {
                $invSubtotal = (float) $inv->items->sum('amount');
                $invDiscount = (float) ($inv->discount_amount ?? 0);

                foreach ($inv->items as $line) {
                    if ($filterItemId && (int) $line->item_id !== $filterItemId) {
                        continue;
                    }
                    $iid = $line->item_id ? (int) $line->item_id : null;
                    $itemModel = $iid ? ($itemMap[$iid] ?? null) : null;
                    $name = $itemModel?->name ?: (trim((string) $line->name) ?: 'Unnamed Item');
                    $unit = $itemModel?->usage_unit ?? '';
                    $key = $iid ? 'item_' . $iid : 'name_' . strtolower($name);

                    $lineAmount = (float) $line->amount;
                    $netAmount = ($invDiscount > 0 && $invSubtotal > 0)
                        ? $lineAmount - ($lineAmount / $invSubtotal) * $invDiscount
                        : $lineAmount;
                    $withTax = $netAmount + (float) ($line->tax_amount ?? 0);

                    if (!isset($buckets[$key])) {
                        $buckets[$key] = [
                            'group_key'       => $key,
                            'item_id'         => $iid,
                            'item_name'       => $name,
                            'usage_unit'      => $unit,
                            'quantity_sold'   => 0.0,
                            'amount'          => 0.0,
                            'amount_with_tax' => 0.0,
                        ];
                    }
                    $buckets[$key]['quantity_sold'] += (float) $line->qty;
                    $buckets[$key]['amount'] += $netAmount;
                    $buckets[$key]['amount_with_tax'] += $withTax;
                }
            }
        }

        if ($includeCreditNotes && Schema::hasTable('accounts_credit_notes') && Schema::hasTable('accounts_credit_note_items')) {
            $creditNotes = $this->baseCreditNoteQuery($companyId, $startDate, $endDate, $filters)
                ->with('items')
                ->get(['id', 'subtotal', 'discount_amount']);

            $cnItemIds = $creditNotes->flatMap(fn (AccountsCreditNote $cn) => $cn->items->pluck('item_id'))
                ->filter()->unique()->all();
            $itemMap = $this->loadItemsMap($cnItemIds);
            $filterItemId = !empty($filters['item_id']) ? (int) $filters['item_id'] : null;

            foreach ($creditNotes as $cn) {
                $cnSubtotal = (float) $cn->items->sum('amount');
                $cnDiscount = (float) ($cn->discount_amount ?? 0);

                foreach ($cn->items as $line) {
                    if ($filterItemId && (int) $line->item_id !== $filterItemId) {
                        continue;
                    }
                    $iid = $line->item_id ? (int) $line->item_id : null;
                    $itemModel = $iid ? ($itemMap[$iid] ?? null) : null;
                    $name = $itemModel?->name ?: (trim((string) $line->item_name) ?: 'Unnamed Item');
                    $unit = $itemModel?->usage_unit ?? '';
                    $key = $iid ? 'item_' . $iid : 'name_' . strtolower($name);

                    $lineAmount = (float) $line->amount;
                    $netAmount = ($cnDiscount > 0 && $cnSubtotal > 0)
                        ? $lineAmount - ($lineAmount / $cnSubtotal) * $cnDiscount
                        : $lineAmount;
                    $withTax = $netAmount + (float) ($line->gst_amount ?? 0);

                    if (!isset($buckets[$key])) {
                        $buckets[$key] = [
                            'group_key'       => $key,
                            'item_id'         => $iid,
                            'item_name'       => $name,
                            'usage_unit'      => $unit,
                            'quantity_sold'   => 0.0,
                            'amount'          => 0.0,
                            'amount_with_tax' => 0.0,
                        ];
                    }
                    $buckets[$key]['quantity_sold'] -= (float) $line->quantity;
                    $buckets[$key]['amount'] -= $netAmount;
                    $buckets[$key]['amount_with_tax'] -= $withTax;
                }
            }
        }

        $search = strtolower(trim((string) ($filters['search'] ?? '')));
        $rows = collect($buckets)
            ->map(function (array $r) {
                $qty = round($r['quantity_sold'], 2);
                $amt = round($r['amount'], 2);
                $r['quantity_sold'] = $qty;
                $r['amount'] = $amt;
                $r['amount_with_tax'] = round($r['amount_with_tax'], 2);
                $r['average_price'] = $qty > 0 ? round($amt / $qty, 2) : 0.0;
                return $r;
            })
            ->when($search !== '', fn (Collection $c) => $c->filter(
                fn (array $r) => str_contains(strtolower($r['item_name']), $search)
            ))
            ->values();

        return [
            'rows'       => $rows,
            'currencies' => $currencies,
            'summary'    => [
                'total_items'           => $rows->count(),
                'total_quantity_sold'   => round((float) $rows->sum('quantity_sold'), 2),
                'total_amount'          => round((float) $rows->sum('amount'), 2),
                'total_amount_with_tax' => round((float) $rows->sum('amount_with_tax'), 2),
            ],
        ];
    }

    private function aggregateSalesBySalesperson(
        ?int $companyId,
        ?Carbon $startDate,
        ?Carbon $endDate,
        array $filters
    ): array {
        $buckets = [];
        $currencies = [];

        $invRows = Schema::hasTable('accounts_invoices')
            ? $this->baseInvoiceQuery($companyId, $startDate, $endDate, $filters)
                ->selectRaw('
                    salesperson_id,
                    MAX(salesperson) as snapshot_name,
                    COUNT(*) as invoice_count,
                    COALESCE(SUM(COALESCE(total, 0) - COALESCE(tax_total, 0)), 0) as invoice_sales,
                    COALESCE(SUM(COALESCE(total, 0)), 0) as invoice_sales_with_tax
                ')
                ->groupBy('salesperson_id', 'salesperson')
                ->get()
            : collect();

        if (Schema::hasTable('accounts_invoices')) {
            $currencies = $this->collectInvoiceCurrencies($companyId, $startDate, $endDate, $filters);
        }

        $cnRows = Schema::hasTable('accounts_credit_notes')
            ? $this->baseCreditNoteQuery($companyId, $startDate, $endDate, $filters)
                ->selectRaw('
                    salesperson_id,
                    MAX(salesperson_name) as snapshot_name,
                    COUNT(*) as credit_note_count,
                    COALESCE(SUM(COALESCE(total, 0) - COALESCE(gst_total, 0)), 0) as credit_note_sales,
                    COALESCE(SUM(COALESCE(total, 0)), 0) as credit_note_sales_with_tax
                ')
                ->groupBy('salesperson_id', 'salesperson_name')
                ->get()
            : collect();

        $empIds = $invRows->pluck('salesperson_id')
            ->merge($cnRows->pluck('salesperson_id'))
            ->filter()->unique()->all();
        $empNames = $this->loadEmployeeNamesMap($empIds);

        $initBucket = function (string $key, ?int $sid, string $name) use (&$buckets): void {
            if (!isset($buckets[$key])) {
                $buckets[$key] = [
                    'group_key'                  => $key,
                    'salesperson_id'             => $sid,
                    'name'                       => $name,
                    'invoice_count'              => 0,
                    'invoice_sales'              => 0.0,
                    'invoice_sales_with_tax'     => 0.0,
                    'credit_note_count'          => 0,
                    'credit_note_sales'          => 0.0,
                    'credit_note_sales_with_tax' => 0.0,
                    'total_sales'                => 0.0,
                    'total_sales_with_tax'       => 0.0,
                ];
            }
        };

        foreach ($invRows as $row) {
            [$key, $sid, $name] = $this->resolveSalespersonBucket($row->salesperson_id, $row->snapshot_name, $empNames);
            $initBucket($key, $sid, $name);
            $buckets[$key]['invoice_count'] += (int) $row->invoice_count;
            $buckets[$key]['invoice_sales'] += (float) $row->invoice_sales;
            $buckets[$key]['invoice_sales_with_tax'] += (float) $row->invoice_sales_with_tax;
        }

        foreach ($cnRows as $row) {
            [$key, $sid, $name] = $this->resolveSalespersonBucket($row->salesperson_id, $row->snapshot_name, $empNames);
            $initBucket($key, $sid, $name);
            $buckets[$key]['credit_note_count'] += (int) $row->credit_note_count;
            $buckets[$key]['credit_note_sales'] += (float) $row->credit_note_sales;
            $buckets[$key]['credit_note_sales_with_tax'] += (float) $row->credit_note_sales_with_tax;
        }

        $search = strtolower(trim((string) ($filters['search'] ?? '')));
        $rows = collect($buckets)
            ->map(function (array $r) {
                $r['invoice_sales'] = round($r['invoice_sales'], 2);
                $r['invoice_sales_with_tax'] = round($r['invoice_sales_with_tax'], 2);
                $r['credit_note_sales'] = round($r['credit_note_sales'], 2);
                $r['credit_note_sales_with_tax'] = round($r['credit_note_sales_with_tax'], 2);
                $r['total_sales'] = round($r['invoice_sales'] - $r['credit_note_sales'], 2);
                $r['total_sales_with_tax'] = round($r['invoice_sales_with_tax'] - $r['credit_note_sales_with_tax'], 2);
                return $r;
            })
            ->when($search !== '', fn (Collection $c) => $c->filter(
                fn (array $r) => str_contains(strtolower($r['name']), $search)
            ))
            ->values();

        return [
            'rows'       => $rows,
            'currencies' => $currencies,
            'summary'    => [
                'total_salespersons'         => $rows->count(),
                'invoice_count'              => (int) $rows->sum('invoice_count'),
                'invoice_sales'              => round((float) $rows->sum('invoice_sales'), 2),
                'invoice_sales_with_tax'     => round((float) $rows->sum('invoice_sales_with_tax'), 2),
                'credit_note_count'          => (int) $rows->sum('credit_note_count'),
                'credit_note_sales'          => round((float) $rows->sum('credit_note_sales'), 2),
                'credit_note_sales_with_tax' => round((float) $rows->sum('credit_note_sales_with_tax'), 2),
                'total_sales'                => round((float) $rows->sum('total_sales'), 2),
                'total_sales_with_tax'       => round((float) $rows->sum('total_sales_with_tax'), 2),
            ],
        ];
    }

    private function aggregateSalesSummary(
        ?int $companyId,
        ?Carbon $startDate,
        ?Carbon $endDate,
        array $filters,
        string $groupBy
    ): array {
        $buckets = [];
        $currencies = [];

        $initPeriod = function (Carbon $date) use (&$buckets, $groupBy): string {
            [$key, $label] = $this->formatPeriodBucket($date, $groupBy);
            if (!isset($buckets[$key])) {
                $buckets[$key] = [
                    'period_key'                 => $key,
                    'period_label'               => $label,
                    'invoice_count'              => 0,
                    'invoice_sales'              => 0.0,
                    'invoice_sales_with_tax'     => 0.0,
                    'credit_note_count'          => 0,
                    'credit_note_sales'          => 0.0,
                    'credit_note_sales_with_tax' => 0.0,
                    'total_sales'                => 0.0,
                    'total_sales_with_tax'       => 0.0,
                ];
            }
            return $key;
        };

        if (Schema::hasTable('accounts_invoices')) {
            $currencies = $this->collectInvoiceCurrencies($companyId, $startDate, $endDate, $filters);

            $invoices = $this->baseInvoiceQuery($companyId, $startDate, $endDate, $filters)
                ->selectRaw('DATE(invoice_date) as tx_date, COUNT(*) as cnt, COALESCE(SUM(COALESCE(total, 0) - COALESCE(tax_total, 0)), 0) as net_sales, COALESCE(SUM(COALESCE(total, 0)), 0) as gross_sales')
                ->groupBy(DB::raw('DATE(invoice_date)'))
                ->get();

            foreach ($invoices as $row) {
                $key = $initPeriod(Carbon::parse($row->tx_date));
                $buckets[$key]['invoice_count'] += (int) $row->cnt;
                $buckets[$key]['invoice_sales'] += (float) $row->net_sales;
                $buckets[$key]['invoice_sales_with_tax'] += (float) $row->gross_sales;
            }
        }

        if (Schema::hasTable('accounts_credit_notes')) {
            $creditNotes = $this->baseCreditNoteQuery($companyId, $startDate, $endDate, $filters)
                ->selectRaw('DATE(credit_note_date) as tx_date, COUNT(*) as cnt, COALESCE(SUM(COALESCE(total, 0) - COALESCE(gst_total, 0)), 0) as net_sales, COALESCE(SUM(COALESCE(total, 0)), 0) as gross_sales')
                ->groupBy(DB::raw('DATE(credit_note_date)'))
                ->get();

            foreach ($creditNotes as $row) {
                $key = $initPeriod(Carbon::parse($row->tx_date));
                $buckets[$key]['credit_note_count'] += (int) $row->cnt;
                $buckets[$key]['credit_note_sales'] += (float) $row->net_sales;
                $buckets[$key]['credit_note_sales_with_tax'] += (float) $row->gross_sales;
            }
        }

        $rows = collect($buckets)->map(function (array $r) {
            $r['invoice_sales'] = round($r['invoice_sales'], 2);
            $r['invoice_sales_with_tax'] = round($r['invoice_sales_with_tax'], 2);
            $r['credit_note_sales'] = round($r['credit_note_sales'], 2);
            $r['credit_note_sales_with_tax'] = round($r['credit_note_sales_with_tax'], 2);
            $r['total_sales'] = round($r['invoice_sales'] - $r['credit_note_sales'], 2);
            $r['total_sales_with_tax'] = round($r['invoice_sales_with_tax'] - $r['credit_note_sales_with_tax'], 2);
            return $r;
        })->values();

        return [
            'rows'       => $rows,
            'currencies' => $currencies,
            'summary'    => [
                'total_periods'              => $rows->count(),
                'invoice_count'              => (int) $rows->sum('invoice_count'),
                'invoice_sales'              => round((float) $rows->sum('invoice_sales'), 2),
                'invoice_sales_with_tax'     => round((float) $rows->sum('invoice_sales_with_tax'), 2),
                'credit_note_count'          => (int) $rows->sum('credit_note_count'),
                'credit_note_sales'          => round((float) $rows->sum('credit_note_sales'), 2),
                'credit_note_sales_with_tax' => round((float) $rows->sum('credit_note_sales_with_tax'), 2),
                'total_sales'                => round((float) $rows->sum('total_sales'), 2),
                'total_sales_with_tax'       => round((float) $rows->sum('total_sales_with_tax'), 2),
            ],
        ];
    }

    /* ------------------------------------------------------------------
     * Shared Query & Formatting Helpers
     * ------------------------------------------------------------------ */

    private function baseInvoiceQuery(?int $companyId, ?Carbon $startDate, ?Carbon $endDate, array $filters): Builder
    {
        $query = $this->helper->scopeCompany(AccountsInvoice::query(), $companyId);

        if (!empty($filters['status']) && strtolower((string) $filters['status']) !== 'all') {
            $query->whereRaw('LOWER(status) = ?', [strtolower(trim((string) $filters['status']))]);
        } else {
            $query->where(function (Builder $q) {
                $q->whereNull('status')
                    ->orWhereNotIn(DB::raw('LOWER(status)'), ['draft', 'void', 'cancelled']);
            });
        }

        if ($startDate) {
            $query->whereDate('invoice_date', '>=', $startDate->toDateString());
        }
        if ($endDate) {
            $query->whereDate('invoice_date', '<=', $endDate->toDateString());
        }
        if (!empty($filters['customer_id'])) {
            $query->where('customer_id', (int) $filters['customer_id']);
        }
        if (!empty($filters['salesperson_id'])) {
            $query->where('salesperson_id', (int) $filters['salesperson_id']);
        }
        if (!empty($filters['currency']) && strtoupper((string) $filters['currency']) !== 'ALL') {
            $query->where('currency', strtoupper(trim((string) $filters['currency'])));
        }

        return $query;
    }

    private function baseCreditNoteQuery(?int $companyId, ?Carbon $startDate, ?Carbon $endDate, array $filters): Builder
    {
        $query = $this->helper->scopeCompany(AccountsCreditNote::query(), $companyId)
            ->where(function (Builder $q) {
                $q->whereNull('status')
                    ->orWhereNotIn(DB::raw('LOWER(status)'), ['draft', 'void', 'cancelled']);
            });

        if ($startDate) {
            $query->whereDate('credit_note_date', '>=', $startDate->toDateString());
        }
        if ($endDate) {
            $query->whereDate('credit_note_date', '<=', $endDate->toDateString());
        }
        if (!empty($filters['customer_id'])) {
            $query->where('customer_id', (int) $filters['customer_id']);
        }
        if (!empty($filters['salesperson_id'])) {
            $query->where('salesperson_id', (int) $filters['salesperson_id']);
        }
        if (!empty($filters['currency']) && strtoupper((string) $filters['currency']) !== 'ALL') {
            $query->where('currency', strtoupper(trim((string) $filters['currency'])));
        }

        return $query;
    }

    private function collectInvoiceCurrencies(?int $companyId, ?Carbon $startDate, ?Carbon $endDate, array $filters): array
    {
        return $this->baseInvoiceQuery($companyId, $startDate, $endDate, $filters)
            ->whereNotNull('currency')
            ->distinct()
            ->pluck('currency')
            ->filter()
            ->values()
            ->all();
    }

    private function loadCustomerNamesMap(array $customerIds): array
    {
        if (empty($customerIds) || !Schema::hasTable('accounts_customers')) {
            return [];
        }

        return AccountsCustomer::withTrashed()
            ->whereIn('id', $customerIds)
            ->get(['id', 'display_name', 'company_name', 'first_name', 'last_name'])
            ->mapWithKeys(fn (AccountsCustomer $c) => [$c->id => $this->resolveCustomerDisplayName($c)])
            ->all();
    }

    private function resolveCustomerDisplayName(AccountsCustomer $c): string
    {
        return trim((string) ($c->display_name ?: ($c->company_name ?: trim(($c->first_name ?? '') . ' ' . ($c->last_name ?? '')))));
    }

    private function loadItemsMap(array $itemIds): array
    {
        if (empty($itemIds) || !Schema::hasTable('accounts_items')) {
            return [];
        }

        return AccountsItem::withTrashed()
            ->whereIn('id', $itemIds)
            ->get(['id', 'name', 'usage_unit'])
            ->keyBy('id')
            ->all();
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
            'today'            => [$now->copy(), $now->copy()],
            'yesterday'        => [$now->copy()->subDay(), $now->copy()->subDay()],
            'this_week'        => [$now->copy()->startOfWeek(), $now->copy()->endOfWeek()],
            'previous_week', 'last_week' => [$now->copy()->subWeek()->startOfWeek(), $now->copy()->subWeek()->endOfWeek()],
            'this_month'       => [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()],
            'previous_month', 'last_month' => [$now->copy()->subMonthNoOverflow()->startOfMonth(), $now->copy()->subMonthNoOverflow()->endOfMonth()],
            'this_quarter'     => [$now->copy()->startOfQuarter(), $now->copy()->endOfQuarter()],
            'previous_quarter', 'last_quarter' => [$now->copy()->subQuarterNoOverflow()->startOfQuarter(), $now->copy()->subQuarterNoOverflow()->endOfQuarter()],
            'previous_year', 'last_year' => [$fyStart->copy()->subYear(), $fyEnd->copy()->subYear()],
            default            => [$fyStart, $fyEnd],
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

    private function formatPeriodBucket(Carbon $date, string $groupBy): array
    {
        return match ($groupBy) {
            'week'    => [$date->format('o-\WW'), 'Week ' . $date->format('W, o') . ' (' . $date->copy()->startOfWeek()->format('d/m') . ')'],
            'month'   => [$date->format('Y-m'), $date->format('M Y')],
            'quarter' => [$date->format('Y') . '-Q' . $date->quarter, 'Q' . $date->quarter . ' ' . $date->format('Y')],
            'year'    => [$date->format('Y'), $date->format('Y')],
            default   => [$date->format('Y-m-d'), $date->format('d/m/Y')],
        };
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
                'category'       => 'Sales',
                'company_name'   => $companyName,
                'date_range'     => $dateRangeKey,
                'date_from'      => $startDate?->toDateString(),
                'date_to'        => $endDate?->toDateString(),
                'display_period' => $displayPeriod,
                'base_currency'  => \App\Models\RegionalSetting::getDefaultCurrency($companyId),
            ],
            'columns'    => $columns,
            'summary'    => $summary,
            'chart_data' => $chartData,
            'rows'       => $rows,
            'meta'       => $meta,
        ];
    }
}
