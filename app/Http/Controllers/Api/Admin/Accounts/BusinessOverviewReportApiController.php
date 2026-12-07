<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Exports\ProfitAndLossExport;
use App\Http\Controllers\Api\ApiController;
use App\Models\AccountsBill;
use App\Models\AccountsBillPayment;
use App\Models\AccountsCreditNote;
use App\Models\AccountsCurrencyAdjustment;
use App\Models\AccountsCustomer;
use App\Models\AccountsExpense;
use App\Models\AccountsInvoice;
use App\Models\AccountsInvoicePayment;
use App\Models\AccountsPaymentMade;
use App\Models\AccountsVendor;
use App\Models\AccountsVendorCredit;
use App\Models\Company;
use App\Models\PaymentReceipt;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Maatwebsite\Excel\Facades\Excel;

class BusinessOverviewReportApiController extends ApiController
{
    private const COGS_ACCOUNTS = [
        'cost of goods sold',
        'inventory',
        'job costing',
        'purchases',
        'materials',
        'subcontractor',
    ];

    private const NON_OPERATING_INCOME_ACCOUNTS = [
        'interest income',
        'late fee income',
        'dividend income',
        'exchange gain',
        'foreign exchange gain',
    ];

    private const NON_OPERATING_EXPENSE_ACCOUNTS = [
        'bank fees and charges',
        'bank charges',
        'bad debt',
        'interest expense',
        'exchange loss',
        'foreign exchange loss',
    ];

    /**
     * Form options for Profit and Loss filters UI.
     */
    public function profitAndLossOptions(Request $request): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $customers = AccountsCustomer::query()
            ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
            ->select('id', 'display_name', 'company_name')
            ->orderBy('display_name')
            ->get();

        $vendors = AccountsVendor::query()
            ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
            ->select('id', 'name', 'display_name', 'company_name')
            ->orderBy('name')
            ->get();

        return $this->success([
            'date_ranges' => [
                ['value' => 'today', 'label' => 'Today'],
                ['value' => 'this_week', 'label' => 'This week'],
                ['value' => 'this_month', 'label' => 'This month'],
                ['value' => 'this_quarter', 'label' => 'This quarter'],
                ['value' => 'this_year', 'label' => 'This year'],
                ['value' => 'yesterday', 'label' => 'Yesterday'],
                ['value' => 'last_week', 'label' => 'Last week'],
                ['value' => 'last_month', 'label' => 'Last month'],
                ['value' => 'last_quarter', 'label' => 'Last quarter'],
                ['value' => 'last_year', 'label' => 'Last year'],
                ['value' => 'custom', 'label' => 'Custom'],
            ],
            'report_basis_options' => [
                ['value' => 'accrual', 'label' => 'Accrual'],
                ['value' => 'cash', 'label' => 'Cash'],
            ],
            'compare_with_options' => [
                ['value' => 'none', 'label' => 'None'],
                ['value' => 'previous_period', 'label' => 'Previous Period'],
                ['value' => 'previous_year', 'label' => 'Previous Year'],
            ],
            'customizable_columns' => [
                ['key' => 'account', 'label' => 'ACCOUNT', 'default' => true],
                ['key' => 'total', 'label' => 'TOTAL', 'default' => true],
                ['key' => 'percentage_of_income', 'label' => '% OF INCOME', 'default' => false],
                ['key' => 'previous_total', 'label' => 'PREVIOUS PERIOD', 'default' => false],
                ['key' => 'variance', 'label' => 'CHANGE', 'default' => false],
                ['key' => 'variance_percent', 'label' => 'CHANGE %', 'default' => false],
            ],
            'customers'     => $customers,
            'vendors'       => $vendors,
            'base_currency' => 'INR',
        ]);
    }

    /**
     * Run & return Profit and Loss report (Table + Chart + Summary).
     */
    public function profitAndLoss(Request $request): JsonResponse
    {
        $report = $this->buildProfitAndLossReport($request);
        return $this->success($report);
    }

    /**
     * Unified Export for Profit and Loss (format=pdf|xlsx|csv).
     */
    public function exportProfitAndLoss(Request $request)
    {
        $this->authenticateFromToken($request);

        $format = strtolower((string) $request->input('format', 'pdf'));
        if ($format === 'pdf') {
            return $this->exportProfitAndLossPdf($request);
        }

        return $this->exportProfitAndLossExcel($request);
    }

    /**
     * Export Profit and Loss to PDF.
     */
    public function exportProfitAndLossPdf(Request $request)
    {
        $this->authenticateFromToken($request);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $report = $this->buildProfitAndLossReport($request);
        $filename = 'profit_and_loss_' . now()->format('YmdHis') . '.pdf';

        $pdf = Pdf::loadView('pdf.profit_and_loss', [
            'report' => $report,
        ])->setPaper('a4', 'portrait');

        if ($request->boolean('preview')) {
            return $pdf->stream($filename);
        }

        return $pdf->download($filename);
    }

    /**
     * Export Profit and Loss to Excel (.xlsx) or CSV (.csv).
     */
    public function exportProfitAndLossExcel(Request $request)
    {
        $this->authenticateFromToken($request);

        $report = $this->buildProfitAndLossReport($request);
        $headings = array_map(fn ($col) => $col['label'], $report['columns']);
        $rows = [];

        foreach ($report['rows'] as $row) {
            $line = [];
            foreach ($report['columns'] as $col) {
                $key = $col['key'];
                if ($key === 'account') {
                    $prefix = $row['type'] === 'account_row' ? '    ' : '';
                    $line[] = $prefix . $row['label'];
                } elseif ($row['type'] === 'section_header') {
                    $line[] = '';
                } elseif ($key === 'total') {
                    $line[] = number_format((float) ($row['total'] ?? 0), 2, '.', '');
                } elseif ($key === 'previous_total') {
                    $line[] = $row['previous_total'] !== null ? number_format((float) $row['previous_total'], 2, '.', '') : '';
                } elseif ($key === 'variance') {
                    $line[] = $row['variance'] !== null ? number_format((float) $row['variance'], 2, '.', '') : '';
                } elseif ($key === 'variance_percent') {
                    $line[] = $row['variance_percent'] !== null ? number_format((float) $row['variance_percent'], 2, '.', '') . '%' : '';
                } elseif ($key === 'percentage_of_income') {
                    $line[] = $row['percentage_of_income'] !== null ? number_format((float) $row['percentage_of_income'], 2, '.', '') . '%' : '';
                } else {
                    $line[] = '';
                }
            }
            $rows[] = $line;
        }

        $filename = 'profit_and_loss_' . now()->format('YmdHis');
        $format = strtolower((string) $request->input('format', 'xlsx'));

        if ($format === 'csv') {
            return Excel::download(new ProfitAndLossExport($rows, $headings), $filename . '.csv', \Maatwebsite\Excel\Excel::CSV);
        }

        return Excel::download(new ProfitAndLossExport($rows, $headings), $filename . '.xlsx', \Maatwebsite\Excel\Excel::XLSX);
    }

    // ── Report Calculation Engine ──────────────────────────────────────────────

    private function buildProfitAndLossReport(Request $request): array
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;
        $companyName = $companyId ? (Company::find($companyId)?->company_name ?? config('app.name', 'Company')) : config('app.name', 'Company');

        $dateRangeKey = strtolower((string) $request->input('date_range', 'this_month'));
        [$startDate, $endDate] = $this->resolveDateRange(
            $dateRangeKey,
            $request->input('start_date') ?? $request->input('date_from'),
            $request->input('end_date') ?? $request->input('date_to')
        );

        $basisInput = strtolower((string) ($request->input('report_basis') ?? $request->input('basis', 'accrual')));
        $basis = $basisInput === 'cash' ? 'Cash' : 'Accrual';

        $compareWith = strtolower((string) $request->input('compare_with', 'none'));
        $showZeroRows = filter_var($request->input('show_zero_rows', $request->input('include_zero_balance', false)), FILTER_VALIDATE_BOOLEAN);

        $filters = [
            'customer_id' => $request->input('customer_id'),
            'vendor_id'   => $request->input('vendor_id'),
            'project'     => $request->input('project'),
        ];

        $baseCurrency = strtoupper((string) ($request->input('currency') ?: 'INR'));

        // Current period breakdown
        $current = $this->computePeriodBreakdown($companyId, $startDate, $endDate, $basis, $filters);

        // Optional comparison period
        $previous = null;
        $comparisonPeriod = null;
        if ($compareWith === 'previous_period') {
            $daysDiff = $startDate->diffInDays($endDate) + 1;
            $prevEnd = $startDate->copy()->subDay();
            $prevStart = $prevEnd->copy()->subDays($daysDiff - 1);
            $previous = $this->computePeriodBreakdown($companyId, $prevStart, $prevEnd, $basis, $filters);
            $comparisonPeriod = 'From ' . $prevStart->format('d/m/Y') . ' to ' . $prevEnd->format('d/m/Y');
        } elseif ($compareWith === 'previous_year') {
            $prevStart = $startDate->copy()->subYear();
            $prevEnd = $endDate->copy()->subYear();
            $previous = $this->computePeriodBreakdown($companyId, $prevStart, $prevEnd, $basis, $filters);
            $comparisonPeriod = 'From ' . $prevStart->format('d/m/Y') . ' to ' . $prevEnd->format('d/m/Y');
        }

        // Columns configuration (supports Customize columns)
        $columns = $this->resolveColumns($request->input('columns'), $compareWith !== 'none');

        $totalIncomeBase = $current['totals']['operating_income'] + $current['totals']['non_operating_income'];

        $sectionDefs = [
            ['key' => 'operating_income', 'title' => 'Operating Income', 'total_label' => 'Total for Operating Income'],
            ['key' => 'cost_of_goods_sold', 'title' => 'Cost of Goods Sold', 'total_label' => 'Total for Cost of Goods Sold'],
            ['key' => 'gross_profit', 'type' => 'summary', 'title' => 'Gross Profit'],
            ['key' => 'operating_expense', 'title' => 'Operating Expense', 'total_label' => 'Total for Operating Expense'],
            ['key' => 'operating_profit', 'type' => 'summary', 'title' => 'Operating Profit'],
            ['key' => 'non_operating_income', 'title' => 'Non Operating Income', 'total_label' => 'Total for Non Operating Income'],
            ['key' => 'non_operating_expense', 'title' => 'Non Operating Expense', 'total_label' => 'Total for Non Operating Expense'],
            ['key' => 'net_profit_loss', 'type' => 'summary', 'title' => 'Net Profit/Loss'],
            ['key' => 'other_comprehensive_income', 'title' => 'Other Comprehensive Income', 'total_label' => 'Total for Other Comprehensive Income'],
        ];

        $sections = [];
        $flatRows = [];

        foreach ($sectionDefs as $def) {
            $key = $def['key'];

            if (($def['type'] ?? 'group') === 'summary') {
                $currVal = round((float) $current['totals'][$key], 2);
                $prevVal = $previous ? round((float) $previous['totals'][$key], 2) : null;
                $variance = $prevVal !== null ? round($currVal - $prevVal, 2) : null;
                $variancePct = ($prevVal !== null && $prevVal != 0.0) ? round(($variance / abs($prevVal)) * 100, 2) : null;
                $pctOfIncome = $totalIncomeBase != 0.0 ? round(($currVal / $totalIncomeBase) * 100, 2) : null;

                $sections[] = [
                    'key'                  => $key,
                    'type'                 => 'summary',
                    'title'                => $def['title'],
                    'total'                => $currVal,
                    'previous_total'       => $prevVal,
                    'variance'             => $variance,
                    'variance_percent'     => $variancePct,
                    'percentage_of_income' => $pctOfIncome,
                ];

                $flatRows[] = [
                    'type'                 => 'summary_row',
                    'key'                  => $key,
                    'label'                => $def['title'],
                    'total'                => $currVal,
                    'previous_total'       => $prevVal,
                    'variance'             => $variance,
                    'variance_percent'     => $variancePct,
                    'percentage_of_income' => $pctOfIncome,
                ];
                continue;
            }

            $currAccounts = $current['buckets'][$key] ?? [];
            $prevAccounts = $previous ? ($previous['buckets'][$key] ?? []) : [];
            $accountNames = array_values(array_unique(array_merge(array_keys($currAccounts), array_keys($prevAccounts))));
            sort($accountNames);

            $accountRows = [];
            foreach ($accountNames as $accName) {
                $currAmt = round((float) ($currAccounts[$accName] ?? 0.0), 2);
                $prevAmt = $previous ? round((float) ($prevAccounts[$accName] ?? 0.0), 2) : null;

                if (!$showZeroRows && $currAmt == 0.0 && ($prevAmt === null || $prevAmt == 0.0)) {
                    continue;
                }

                $variance = $prevAmt !== null ? round($currAmt - $prevAmt, 2) : null;
                $variancePct = ($prevAmt !== null && $prevAmt != 0.0) ? round(($variance / abs($prevAmt)) * 100, 2) : null;
                $pctOfIncome = $totalIncomeBase != 0.0 ? round(($currAmt / $totalIncomeBase) * 100, 2) : null;

                $accountRows[] = [
                    'account'              => $accName,
                    'total'                => $currAmt,
                    'previous_total'       => $prevAmt,
                    'variance'             => $variance,
                    'variance_percent'     => $variancePct,
                    'percentage_of_income' => $pctOfIncome,
                ];
            }

            $secTotal = round((float) $current['totals'][$key], 2);
            $secPrev = $previous ? round((float) $previous['totals'][$key], 2) : null;
            $secVar = $secPrev !== null ? round($secTotal - $secPrev, 2) : null;
            $secVarPct = ($secPrev !== null && $secPrev != 0.0) ? round(($secVar / abs($secPrev)) * 100, 2) : null;
            $secPctInc = $totalIncomeBase != 0.0 ? round(($secTotal / $totalIncomeBase) * 100, 2) : null;

            $sections[] = [
                'key'                  => $key,
                'type'                 => 'group',
                'title'                => $def['title'],
                'total_label'          => $def['total_label'],
                'total'                => $secTotal,
                'previous_total'       => $secPrev,
                'variance'             => $secVar,
                'variance_percent'     => $secVarPct,
                'percentage_of_income' => $secPctInc,
                'accounts'             => $accountRows,
            ];

            $flatRows[] = [
                'type'                 => 'section_header',
                'key'                  => $key,
                'label'                => $def['title'],
                'total'                => null,
                'previous_total'       => null,
                'variance'             => null,
                'variance_percent'     => null,
                'percentage_of_income' => null,
            ];

            foreach ($accountRows as $accRow) {
                $flatRows[] = [
                    'type'                 => 'account_row',
                    'key'                  => $key,
                    'label'                => $accRow['account'],
                    'total'                => $accRow['total'],
                    'previous_total'       => $accRow['previous_total'],
                    'variance'             => $accRow['variance'],
                    'variance_percent'     => $accRow['variance_percent'],
                    'percentage_of_income' => $accRow['percentage_of_income'],
                ];
            }

            $flatRows[] = [
                'type'                 => 'section_total',
                'key'                  => $key,
                'label'                => $def['total_label'],
                'total'                => $secTotal,
                'previous_total'       => $secPrev,
                'variance'             => $secVar,
                'variance_percent'     => $secVarPct,
                'percentage_of_income' => $secPctInc,
            ];
        }

        $chart = $this->buildChartSeries($companyId, $startDate, $endDate, $basis, $filters);

        return [
            'report_name'       => 'Profit and Loss',
            'module'            => 'BUSINESS OVERVIEW',
            'company_name'      => $companyName,
            'basis'             => $basis,
            'date_range'        => $dateRangeKey,
            'start_date'        => $startDate->format('Y-m-d'),
            'end_date'          => $endDate->format('Y-m-d'),
            'display_period'    => 'From ' . $startDate->format('d/m/Y') . ' to ' . $endDate->format('d/m/Y'),
            'compare_with'      => $compareWith,
            'comparison_period' => $comparisonPeriod,
            'base_currency'     => $baseCurrency,
            'currency_symbol'   => $this->getCurrencySymbol($baseCurrency),
            'columns'           => $columns,
            'summary'           => $current['totals'],
            'previous_summary'  => $previous ? $previous['totals'] : null,
            'sections'          => $sections,
            'rows'              => $flatRows,
            'chart'             => $chart,
            'footer_note'       => "**Amount is displayed in your base currency {$baseCurrency}",
        ];
    }

    /**
     * Compute P&L account buckets and totals for a specific date window and accounting basis.
     */
    private function computePeriodBreakdown(?int $companyId, Carbon $startDate, Carbon $endDate, string $basis, array $filters): array
    {
        $buckets = [
            'operating_income'           => [],
            'cost_of_goods_sold'         => [],
            'operating_expense'          => [],
            'non_operating_income'       => [],
            'non_operating_expense'      => [],
            'other_comprehensive_income' => [],
        ];

        $startStr = $startDate->format('Y-m-d');
        $endStr = $endDate->format('Y-m-d');
        $customerId = $filters['customer_id'] ?? null;
        $vendorId = $filters['vendor_id'] ?? null;
        $project = $filters['project'] ?? null;

        if ($basis === 'Accrual') {
            // 1. Invoices (excluding Draft)
            if (Schema::hasTable('accounts_invoices')) {
                $invoices = AccountsInvoice::with(['items.item'])
                    ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                    ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
                    ->whereRaw('LOWER(status) != ?', ['draft'])
                    ->whereDate('invoice_date', '>=', $startStr)
                    ->whereDate('invoice_date', '<=', $endStr)
                    ->get();

                foreach ($invoices as $inv) {
                    if ($inv->items->isEmpty()) {
                        $netAmount = (float) ($inv->subtotal ?: ((float) $inv->total - (float) $inv->tax_total)) - (float) ($inv->discount_amount ?? 0);
                        $this->addBucketAmount($buckets, 'operating_income', 'Sales', $netAmount);
                    } else {
                        foreach ($inv->items as $item) {
                            $accName = $item->item?->sales_account ?: 'Sales';
                            $bucketKey = $this->classifyIncomeAccount($accName);
                            $this->addBucketAmount($buckets, $bucketKey, $accName, (float) $item->amount);
                        }
                        if ((float) ($inv->discount_amount ?? 0) > 0) {
                            $this->addBucketAmount($buckets, 'operating_income', 'Discount', -1 * (float) $inv->discount_amount);
                        }
                        if ((float) ($inv->adjustment ?? 0) != 0.0) {
                            $this->addBucketAmount($buckets, 'operating_income', 'Other Charges', (float) $inv->adjustment);
                        }
                    }
                }
            }

            // 2. Credit Notes (excluding draft, void) reduce Operating Income
            if (!$vendorId && Schema::hasTable('accounts_credit_notes')) {
                $creditNotes = AccountsCreditNote::with(['items.item'])
                    ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                    ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
                    ->whereNotIn(DB::raw('LOWER(status)'), ['draft', 'void'])
                    ->whereDate('credit_note_date', '>=', $startStr)
                    ->whereDate('credit_note_date', '<=', $endStr)
                    ->get();

                foreach ($creditNotes as $cn) {
                    $netCredit = (float) ($cn->subtotal ?: ((float) $cn->total - (float) ($cn->gst_total ?? 0))) - (float) ($cn->discount_amount ?? 0);
                    if ($cn->items->isEmpty()) {
                        $this->addBucketAmount($buckets, 'operating_income', 'Sales', -$netCredit);
                    } else {
                        foreach ($cn->items as $cnItem) {
                            $accName = $cnItem->account ?: ($cnItem->item?->sales_account ?: 'Sales');
                            $bucketKey = $this->classifyIncomeAccount($accName);
                            $this->addBucketAmount($buckets, $bucketKey, $accName, -1 * (float) $cnItem->amount);
                        }
                        if ((float) ($cn->discount_amount ?? 0) > 0) {
                            $this->addBucketAmount($buckets, 'operating_income', 'Discount', (float) $cn->discount_amount);
                        }
                    }
                }
            }

            // 3. Bills (excluding Draft) -> COGS / Operating Expense / Non-Operating Expense
            if (!$customerId && Schema::hasTable('accounts_bills')) {
                $bills = AccountsBill::with(['items.item'])
                    ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                    ->when($vendorId, fn ($q) => $q->where('vendor_id', $vendorId))
                    ->whereRaw('LOWER(status) != ?', ['draft'])
                    ->whereDate('bill_date', '>=', $startStr)
                    ->whereDate('bill_date', '<=', $endStr)
                    ->get();

                foreach ($bills as $bill) {
                    if ($bill->items->isEmpty()) {
                        $netBill = (float) ($bill->subtotal ?: ((float) $bill->total - (float) ($bill->tax_total ?? 0))) - (float) ($bill->discount_amount ?? 0);
                        $this->addBucketAmount($buckets, 'cost_of_goods_sold', 'Cost of Goods Sold', $netBill);
                    } else {
                        $billSubtotal = (float) $bill->items->sum('amount');
                        $billDiscount = (float) ($bill->discount_amount ?? 0);

                        foreach ($bill->items as $bItem) {
                            $accName = $bItem->account ?: ($bItem->item?->purchase_account ?: 'Cost of Goods Sold');
                            $itemAmt = (float) $bItem->amount;
                            if ($billDiscount > 0 && $billSubtotal > 0) {
                                $itemAmt -= $billDiscount * ($itemAmt / $billSubtotal);
                            }
                            $bucketKey = $this->classifyExpenseAccount($accName);
                            $this->addBucketAmount($buckets, $bucketKey, $accName, $itemAmt);
                        }
                    }
                }
            }

            // 4. Vendor Credits (excluding Draft) reduce COGS / Expense
            if (!$customerId && Schema::hasTable('accounts_vendor_credits')) {
                $vendorCredits = AccountsVendorCredit::with(['items.item'])
                    ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                    ->when($vendorId, fn ($q) => $q->where('vendor_id', $vendorId))
                    ->whereRaw('LOWER(status) != ?', ['draft'])
                    ->whereDate('vendor_credit_date', '>=', $startStr)
                    ->whereDate('vendor_credit_date', '<=', $endStr)
                    ->get();

                foreach ($vendorCredits as $vc) {
                    if ($vc->items->isEmpty()) {
                        $netVc = (float) ($vc->subtotal ?: ((float) $vc->total - (float) ($vc->tax_amount ?? 0))) - (float) ($vc->discount_amount ?? 0);
                        $this->addBucketAmount($buckets, 'cost_of_goods_sold', 'Cost of Goods Sold', -$netVc);
                    } else {
                        foreach ($vc->items as $vcItem) {
                            $accName = $vcItem->account ?: ($vcItem->item?->purchase_account ?: 'Cost of Goods Sold');
                            $bucketKey = $this->classifyExpenseAccount($accName);
                            $this->addBucketAmount($buckets, $bucketKey, $accName, -1 * (float) $vcItem->amount);
                        }
                    }
                }
            }

            // 5. Expenses (excluding Draft)
            if (Schema::hasTable('accounts_expenses')) {
                $expenses = AccountsExpense::with('items')
                    ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                    ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
                    ->when($vendorId, fn ($q) => $q->where('vendor_id', $vendorId))
                    ->when($project, fn ($q) => $q->where('project', $project))
                    ->whereRaw('LOWER(status) != ?', ['draft'])
                    ->whereDate('expense_date', '>=', $startStr)
                    ->whereDate('expense_date', '<=', $endStr)
                    ->get();

                foreach ($expenses as $exp) {
                    if ($exp->items->isEmpty()) {
                        $accName = $exp->expense_account ?: 'Other Expenses';
                        $bucketKey = $this->classifyExpenseAccount($accName);
                        $this->addBucketAmount($buckets, $bucketKey, $accName, (float) $exp->amount);
                    } else {
                        foreach ($exp->items as $eItem) {
                            $accName = $eItem->expense_account ?: ($exp->expense_account ?: 'Other Expenses');
                            $bucketKey = $this->classifyExpenseAccount($accName);
                            $this->addBucketAmount($buckets, $bucketKey, $accName, (float) $eItem->amount);
                        }
                    }
                }
            }
        } else {
            // CASH BASIS: Revenue on payment receipt; Expense on bill payment / paid expense
            $seenPaymentNumbers = [];

            if (!$vendorId && Schema::hasTable('accounts_invoice_payments')) {
                $invPayments = AccountsInvoicePayment::with('invoice.items.item')
                    ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                    ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
                    ->whereDate('payment_date', '>=', $startStr)
                    ->whereDate('payment_date', '<=', $endStr)
                    ->get();

                foreach ($invPayments as $pay) {
                    if ($pay->payment_number) {
                        $seenPaymentNumbers[] = $pay->payment_number;
                    }
                    $inv = $pay->invoice;
                    $payAmt = (float) $pay->amount;

                    if (!$inv || $inv->items->isEmpty() || (float) $inv->total <= 0) {
                        $this->addBucketAmount($buckets, 'operating_income', 'Sales', $payAmt);
                    } else {
                        $invItemsSum = (float) $inv->items->sum('amount');
                        if ($invItemsSum <= 0) {
                            $this->addBucketAmount($buckets, 'operating_income', 'Sales', $payAmt);
                        } else {
                            // Allocate paid cash proportionally (excluding tax ratio if invoice had tax)
                            $nonTaxRatio = (float) $inv->total > 0 ? min(1.0, max(0.0, ((float) $inv->total - (float) ($inv->tax_total ?? 0)) / (float) $inv->total)) : 1.0;
                            $netCash = $payAmt * $nonTaxRatio;
                            foreach ($inv->items as $item) {
                                $share = $netCash * ((float) $item->amount / $invItemsSum);
                                $accName = $item->item?->sales_account ?: 'Sales';
                                $bucketKey = $this->classifyIncomeAccount($accName);
                                $this->addBucketAmount($buckets, $bucketKey, $accName, $share);
                            }
                        }
                    }
                }
            }

            if (!$vendorId && Schema::hasTable('payment_receipts')) {
                $receipts = PaymentReceipt::query()
                    ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                    ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
                    ->whereRaw('LOWER(status) != ?', ['void'])
                    ->whereDate('payment_date', '>=', $startStr)
                    ->whereDate('payment_date', '<=', $endStr)
                    ->get();

                foreach ($receipts as $rc) {
                    if ($rc->payment_number && in_array($rc->payment_number, $seenPaymentNumbers, true)) {
                        continue;
                    }
                    $netReceived = max(0, (float) $rc->amount_received - (float) ($rc->refunded_amount ?? 0));
                    if ($netReceived > 0) {
                        $this->addBucketAmount($buckets, 'operating_income', 'Sales', $netReceived);
                    }
                }
            }

            $seenBillPaymentNumbers = [];

            if (!$customerId && Schema::hasTable('accounts_bill_payments')) {
                $billPayments = AccountsBillPayment::with('bill.items.item')
                    ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                    ->when($vendorId, fn ($q) => $q->where('vendor_id', $vendorId))
                    ->whereDate('payment_date', '>=', $startStr)
                    ->whereDate('payment_date', '<=', $endStr)
                    ->get();

                foreach ($billPayments as $bp) {
                    if ($bp->payment_number) {
                        $seenBillPaymentNumbers[] = $bp->payment_number;
                    }
                    $bill = $bp->bill;
                    $payAmt = (float) $bp->amount;

                    if (!$bill || $bill->items->isEmpty() || (float) $bill->items->sum('amount') <= 0) {
                        $this->addBucketAmount($buckets, 'cost_of_goods_sold', 'Cost of Goods Sold', $payAmt);
                    } else {
                        $itemsSum = (float) $bill->items->sum('amount');
                        $nonTaxRatio = (float) $bill->total > 0 ? min(1.0, max(0.0, ((float) $bill->total - (float) ($bill->tax_total ?? 0)) / (float) $bill->total)) : 1.0;
                        $netPaid = $payAmt * $nonTaxRatio;
                        foreach ($bill->items as $bItem) {
                            $share = $netPaid * ((float) $bItem->amount / $itemsSum);
                            $accName = $bItem->account ?: ($bItem->item?->purchase_account ?: 'Cost of Goods Sold');
                            $bucketKey = $this->classifyExpenseAccount($accName);
                            $this->addBucketAmount($buckets, $bucketKey, $accName, $share);
                        }
                    }
                }
            }

            if (!$customerId && Schema::hasTable('accounts_payments_made')) {
                $paymentsMade = AccountsPaymentMade::query()
                    ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                    ->when($vendorId, fn ($q) => $q->where('vendor_id', $vendorId))
                    ->whereNotIn(DB::raw('LOWER(status)'), ['draft', 'void'])
                    ->whereDate('payment_date', '>=', $startStr)
                    ->whereDate('payment_date', '<=', $endStr)
                    ->get();

                foreach ($paymentsMade as $pm) {
                    if ($pm->payment_number && in_array($pm->payment_number, $seenBillPaymentNumbers, true)) {
                        continue;
                    }
                    $netPaid = max(0, (float) $pm->amount_paid - (float) ($pm->refunded_amount ?? 0));
                    if ($netPaid > 0) {
                        $this->addBucketAmount($buckets, 'cost_of_goods_sold', 'Cost of Goods Sold', $netPaid);
                    }
                }
            }

            if (Schema::hasTable('accounts_expenses')) {
                $paidExpenses = AccountsExpense::with('items')
                    ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                    ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
                    ->when($vendorId, fn ($q) => $q->where('vendor_id', $vendorId))
                    ->when($project, fn ($q) => $q->where('project', $project))
                    ->whereRaw('LOWER(status) = ?', ['paid'])
                    ->whereDate('expense_date', '>=', $startStr)
                    ->whereDate('expense_date', '<=', $endStr)
                    ->get();

                foreach ($paidExpenses as $exp) {
                    if ($exp->items->isEmpty()) {
                        $accName = $exp->expense_account ?: 'Other Expenses';
                        $bucketKey = $this->classifyExpenseAccount($accName);
                        $this->addBucketAmount($buckets, $bucketKey, $accName, (float) $exp->amount);
                    } else {
                        foreach ($exp->items as $eItem) {
                            $accName = $eItem->expense_account ?: ($exp->expense_account ?: 'Other Expenses');
                            $bucketKey = $this->classifyExpenseAccount($accName);
                            $this->addBucketAmount($buckets, $bucketKey, $accName, (float) $eItem->amount);
                        }
                    }
                }
            }
        }

        // Bank charges from Payment Receipts -> Non Operating Expense
        if (!$vendorId && Schema::hasTable('payment_receipts')) {
            $bankCharges = (float) PaymentReceipt::query()
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
                ->whereRaw('LOWER(status) != ?', ['void'])
                ->whereDate('payment_date', '>=', $startStr)
                ->whereDate('payment_date', '<=', $endStr)
                ->sum('bank_charges');

            if ($bankCharges > 0) {
                $this->addBucketAmount($buckets, 'non_operating_expense', 'Bank Fees and Charges', $bankCharges);
            }
        }

        // Currency Adjustments -> Exchange Gain / Loss
        if (!$customerId && !$vendorId && Schema::hasTable('accounts_currency_adjustments')) {
            $adjustments = AccountsCurrencyAdjustment::query()
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->whereDate('adjustment_date', '>=', $startStr)
                ->whereDate('adjustment_date', '<=', $endStr)
                ->get();

            foreach ($adjustments as $adj) {
                $gainLoss = (float) ($adj->gain_loss ?? 0);
                if ($gainLoss > 0) {
                    $this->addBucketAmount($buckets, 'non_operating_income', 'Exchange Gain', $gainLoss);
                } elseif ($gainLoss < 0) {
                    $this->addBucketAmount($buckets, 'non_operating_expense', 'Exchange Loss', abs($gainLoss));
                }
            }
        }

        $opIncome = round(array_sum($buckets['operating_income']), 2);
        $cogs = round(array_sum($buckets['cost_of_goods_sold']), 2);
        $grossProfit = round($opIncome - $cogs, 2);
        $opExpense = round(array_sum($buckets['operating_expense']), 2);
        $opProfit = round($grossProfit - $opExpense, 2);
        $nonOpIncome = round(array_sum($buckets['non_operating_income']), 2);
        $nonOpExpense = round(array_sum($buckets['non_operating_expense']), 2);
        $netProfitLoss = round($opProfit + $nonOpIncome - $nonOpExpense, 2);
        $oci = round(array_sum($buckets['other_comprehensive_income']), 2);

        return [
            'buckets' => $buckets,
            'totals'  => [
                'operating_income'           => $opIncome,
                'cost_of_goods_sold'         => $cogs,
                'gross_profit'               => $grossProfit,
                'operating_expense'          => $opExpense,
                'operating_profit'           => $opProfit,
                'non_operating_income'       => $nonOpIncome,
                'non_operating_expense'      => $nonOpExpense,
                'net_profit_loss'            => $netProfitLoss,
                'other_comprehensive_income' => $oci,
            ],
        ];
    }

    /**
     * Build time-series points for Chart View.
     */
    private function buildChartSeries(?int $companyId, Carbon $startDate, Carbon $endDate, string $basis, array $filters): array
    {
        $days = $startDate->diffInDays($endDate) + 1;
        $labels = [];
        $incomeSeries = [];
        $cogsSeries = [];
        $expenseSeries = [];
        $netProfitSeries = [];

        $cursor = $startDate->copy();
        if ($days <= 14) {
            while ($cursor->lte($endDate)) {
                $sliceEnd = $cursor->copy();
                $res = $this->computePeriodBreakdown($companyId, $cursor, $sliceEnd, $basis, $filters);
                $labels[] = $cursor->format('d M');
                $incomeSeries[] = $res['totals']['operating_income'];
                $cogsSeries[] = $res['totals']['cost_of_goods_sold'];
                $expenseSeries[] = $res['totals']['operating_expense'];
                $netProfitSeries[] = $res['totals']['net_profit_loss'];
                $cursor->addDay();
            }
        } elseif ($days <= 62) {
            while ($cursor->lte($endDate)) {
                $sliceEnd = $cursor->copy()->addDays(6);
                if ($sliceEnd->gt($endDate)) {
                    $sliceEnd = $endDate->copy();
                }
                $res = $this->computePeriodBreakdown($companyId, $cursor, $sliceEnd, $basis, $filters);
                $labels[] = $cursor->format('d M') . ' - ' . $sliceEnd->format('d M');
                $incomeSeries[] = $res['totals']['operating_income'];
                $cogsSeries[] = $res['totals']['cost_of_goods_sold'];
                $expenseSeries[] = $res['totals']['operating_expense'];
                $netProfitSeries[] = $res['totals']['net_profit_loss'];
                $cursor = $sliceEnd->copy()->addDay();
            }
        } else {
            while ($cursor->lte($endDate)) {
                $sliceEnd = $cursor->copy()->endOfMonth();
                if ($sliceEnd->gt($endDate)) {
                    $sliceEnd = $endDate->copy();
                }
                $res = $this->computePeriodBreakdown($companyId, $cursor, $sliceEnd, $basis, $filters);
                $labels[] = $cursor->format('M Y');
                $incomeSeries[] = $res['totals']['operating_income'];
                $cogsSeries[] = $res['totals']['cost_of_goods_sold'];
                $expenseSeries[] = $res['totals']['operating_expense'];
                $netProfitSeries[] = $res['totals']['net_profit_loss'];
                $cursor = $sliceEnd->copy()->addDay();
            }
        }

        return [
            'labels'             => $labels,
            'operating_income'   => $incomeSeries,
            'cost_of_goods_sold' => $cogsSeries,
            'operating_expense'  => $expenseSeries,
            'net_profit_loss'    => $netProfitSeries,
        ];
    }

    private function addBucketAmount(array &$buckets, string $bucketKey, string $accountName, float $amount): void
    {
        if (!isset($buckets[$bucketKey][$accountName])) {
            $buckets[$bucketKey][$accountName] = 0.0;
        }
        $buckets[$bucketKey][$accountName] += $amount;
    }

    private function classifyIncomeAccount(string $accountName): string
    {
        $norm = strtolower(trim($accountName));
        if (in_array($norm, self::NON_OPERATING_INCOME_ACCOUNTS, true)) {
            return 'non_operating_income';
        }
        return 'operating_income';
    }

    private function classifyExpenseAccount(string $accountName): string
    {
        $norm = strtolower(trim($accountName));
        if (in_array($norm, self::COGS_ACCOUNTS, true)) {
            return 'cost_of_goods_sold';
        }
        if (in_array($norm, self::NON_OPERATING_EXPENSE_ACCOUNTS, true)) {
            return 'non_operating_expense';
        }
        return 'operating_expense';
    }

    private function resolveDateRange(string $key, ?string $customStart, ?string $customEnd): array
    {
        $parsedStart = $this->parseDate($customStart);
        $parsedEnd = $this->parseDate($customEnd);

        if ($key === 'custom' && $parsedStart && $parsedEnd) {
            return [$parsedStart, $parsedEnd];
        }

        $now = Carbon::today();

        return match ($key) {
            'today'        => [$now->copy(), $now->copy()],
            'yesterday'    => [$now->copy()->subDay(), $now->copy()->subDay()],
            'this_week'    => [$now->copy()->startOfWeek(), $now->copy()->endOfWeek()],
            'last_week'    => [$now->copy()->subWeek()->startOfWeek(), $now->copy()->subWeek()->endOfWeek()],
            'last_month'   => [$now->copy()->subMonthNoOverflow()->startOfMonth(), $now->copy()->subMonthNoOverflow()->endOfMonth()],
            'this_quarter' => [$now->copy()->startOfQuarter(), $now->copy()->endOfQuarter()],
            'last_quarter' => [$now->copy()->subQuarterNoOverflow()->startOfQuarter(), $now->copy()->subQuarterNoOverflow()->endOfQuarter()],
            'this_year'    => [$now->copy()->startOfYear(), $now->copy()->endOfYear()],
            'last_year'    => [$now->copy()->subYear()->startOfYear(), $now->copy()->subYear()->endOfYear()],
            default        => $parsedStart && $parsedEnd
                ? [$parsedStart, $parsedEnd]
                : [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()],
        };
    }

    private function parseDate(?string $value): ?Carbon
    {
        if (!$value) {
            return null;
        }
        $trimmed = trim($value);
        try {
            if (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $trimmed)) {
                return Carbon::createFromFormat('d/m/Y', $trimmed)->startOfDay();
            }
            if (preg_match('/^\d{2}-\d{2}-\d{4}$/', $trimmed)) {
                return Carbon::createFromFormat('d-m-Y', $trimmed)->startOfDay();
            }
            return Carbon::parse($trimmed)->startOfDay();
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function resolveColumns($requestedColumns, bool $hasComparison): array
    {
        $available = [
            'account'              => 'ACCOUNT',
            'total'                => 'TOTAL',
            'percentage_of_income' => '% OF INCOME',
            'previous_total'       => 'PREVIOUS PERIOD',
            'variance'             => 'CHANGE',
            'variance_percent'     => 'CHANGE %',
        ];

        if (is_string($requestedColumns) && trim($requestedColumns) !== '') {
            $requestedColumns = array_map('trim', explode(',', $requestedColumns));
        }

        $selectedKeys = ['account', 'total'];
        if (!empty($requestedColumns) && is_array($requestedColumns)) {
            $selectedKeys = ['account'];
            foreach ($requestedColumns as $col) {
                $k = strtolower(trim((string) $col));
                if ($k !== 'account' && array_key_exists($k, $available)) {
                    $selectedKeys[] = $k;
                }
            }
            if (count($selectedKeys) === 1) {
                $selectedKeys[] = 'total';
            }
        } elseif ($hasComparison) {
            $selectedKeys = ['account', 'total', 'previous_total', 'variance', 'variance_percent'];
        }

        $selectedKeys = array_values(array_unique($selectedKeys));
        return array_map(fn ($k) => ['key' => $k, 'label' => $available[$k]], $selectedKeys);
    }

    private function getCurrencySymbol(?string $currencyCode): string
    {
        $code = strtoupper(trim((string) $currencyCode));

        return match ($code) {
            'INR' => '₹',
            'USD' => '$',
            'EUR' => '€',
            'GBP' => '£',
            'AED' => 'AED ',
            'SAR' => 'SAR ',
            'JPY' => '¥',
            'RUB' => '₽',
            'CNY' => '¥',
            default => $code ? ($code . ' ') : '₹',
        };
    }

    private function authenticateFromToken(Request $request): void
    {
        if (!$request->bearerToken() && $request->has('token')) {
            try {
                $user = auth('api')->setToken($request->token)->user();
                if ($user) {
                    auth('api')->setUser($user);
                }
            } catch (\Throwable $e) {
                // Ignore
            }
        }

        if (!auth('api')->check()) {
            abort(403, 'Forbidden - Access denied. Please provide a valid token.');
        }
    }
}
