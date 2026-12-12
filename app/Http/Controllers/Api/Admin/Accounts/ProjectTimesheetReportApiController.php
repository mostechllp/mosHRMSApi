<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Http\Controllers\Api\ApiController;
use App\Models\AccountsCustomer;
use App\Models\AccountsExpense;
use App\Models\AccountsProject;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProjectTimesheetReportApiController extends ApiController
{
    private const DATE_RANGES = [
        ['value' => 'this_week',      'label' => 'This Week'],
        ['value' => 'today',          'label' => 'Today'],
        ['value' => 'this_month',     'label' => 'This Month'],
        ['value' => 'previous_month', 'label' => 'Previous Month'],
        ['value' => 'this_quarter',   'label' => 'This Quarter'],
        ['value' => 'this_year',      'label' => 'This Year'],
        ['value' => 'previous_year',  'label' => 'Previous Year'],
        ['value' => 'all',            'label' => 'All Time'],
        ['value' => 'custom',         'label' => 'Custom'],
    ];

    /**
     * Dropdown filter options for Projects and Timesheet reports.
     */
    public function formOptions(): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $projects = AccountsProject::query()
            ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
            ->orderBy('project_name')
            ->get(['id', 'project_name', 'project_code', 'customer_id', 'customer_name', 'status']);

        $customers = AccountsCustomer::query()
            ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
            ->orderBy('display_name')
            ->get(['id', 'display_name', 'company_name', 'first_name', 'last_name'])
            ->map(function (AccountsCustomer $c) {
                $name = $c->display_name
                    ?: ($c->company_name ?: trim(($c->first_name ?? '') . ' ' . ($c->last_name ?? '')));
                return ['id' => $c->id, 'name' => $name];
            })
            ->filter(fn ($c) => $c['name'] !== '')
            ->values();

        return $this->success([
            'date_ranges' => self::DATE_RANGES,
            'projects'    => $projects,
            'customers'   => $customers,
            'statuses'    => ['all', 'active', 'inactive', 'completed'],
        ]);
    }

    /* =====================================================================
     * 1. Project Details (r59)
     * ===================================================================== */

    public function projectDetails(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'project_id'      => 'nullable|integer',
            'customer_id'     => 'nullable|integer',
            'status'          => 'nullable|string|max:50',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:project_name,customer_name,logged_hours,billable_hours,billable_amount,expense_amount',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $rows = $this->collectProjectMetrics($request, $dateFrom, $dateTo);

        $sortBy = $request->input('sort_by', 'project_name');
        $sortDir = $request->input('sort_dir', 'asc');
        $rows = $sortDir === 'asc'
            ? $rows->sortBy($sortBy)->values()
            : $rows->sortByDesc($sortBy)->values();

        $totalBillableAmount = round((float) $rows->sum('billable_amount'), 2);
        $comparison = $this->buildComparison(
            $request,
            $compareWith,
            $comparePeriods,
            $dateFrom,
            $dateTo,
            $rows->count(),
            $totalBillableAmount,
            function (string $from, string $to) use ($request) {
                $r = $this->collectProjectMetrics($request, $from, $to);
                return [
                    'count'  => $r->count(),
                    'amount' => round((float) $r->sum('billable_amount'), 2),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r59',
                'name'            => 'Project Details',
                'category'        => 'Projects and Timesheet',
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_projects'     => $rows->count(),
                'total_logged_hours' => round((float) $rows->sum('logged_hours'), 2),
                'total_billable_hrs' => round((float) $rows->sum('billable_hours'), 2),
                'total_billed_amt'   => round((float) $rows->sum('billed_amount'), 2),
                'total_unbilled_amt' => round((float) $rows->sum('unbilled_amount'), 2),
                'total_expense_amt'  => round((float) $rows->sum('expense_amount'), 2),
            ],
            'comparison' => $comparison,
            'rows'       => $rows,
        ]);
    }

    public function exportProjectDetails(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectProjectMetrics($request, $dateFrom, $dateTo)
            ->sortBy('project_name')
            ->values();

        $columnDefs = [
            'project_name'             => ['Project Name', fn ($r) => $r['project_name']],
            'project_code'             => ['Project Code', fn ($r) => $r['project_code']],
            'customer_name'            => ['Customer Name', fn ($r) => $r['customer_name']],
            'billing_method'           => ['Billing Method', fn ($r) => $r['billing_method']],
            'status'                   => ['Status', fn ($r) => $r['status']],
            'logged_hours_formatted'   => ['Logged Hours', fn ($r) => $r['logged_hours_formatted']],
            'billable_hours_formatted' => ['Billable Hours', fn ($r) => $r['billable_hours_formatted']],
            'billed_hours_formatted'   => ['Billed Hours', fn ($r) => $r['billed_hours_formatted']],
            'unbilled_hours_formatted' => ['Unbilled Hours', fn ($r) => $r['unbilled_hours_formatted']],
            'billable_amount'          => ['Billable Amount', fn ($r) => number_format((float) $r['billable_amount'], 2, '.', '')],
            'billed_amount'            => ['Billed Amount', fn ($r) => number_format((float) $r['billed_amount'], 2, '.', '')],
            'unbilled_amount'          => ['Unbilled Amount', fn ($r) => number_format((float) $r['unbilled_amount'], 2, '.', '')],
            'expense_amount'           => ['Expenses', fn ($r) => number_format((float) $r['expense_amount'], 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'project_details_report_' . now()->format('Ymd_His') . '.csv'
        );
    }

    /* =====================================================================
     * 2. Projects Cost Summary (r60)
     * ===================================================================== */

    public function projectsCostSummary(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'project_id'      => 'nullable|integer',
            'customer_id'     => 'nullable|integer',
            'status'          => 'nullable|string|max:50',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:project_name,customer_name,cost_budget,actual_cost,budget_variance',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $rows = $this->collectProjectCostRows($request, $dateFrom, $dateTo);

        $sortBy = $request->input('sort_by', 'actual_cost');
        $sortDir = $request->input('sort_dir', 'desc');
        $rows = $sortDir === 'asc'
            ? $rows->sortBy($sortBy)->values()
            : $rows->sortByDesc($sortBy)->values();

        $totalActualCost = round((float) $rows->sum('actual_cost'), 2);
        $comparison = $this->buildComparison(
            $request,
            $compareWith,
            $comparePeriods,
            $dateFrom,
            $dateTo,
            $rows->count(),
            $totalActualCost,
            function (string $from, string $to) use ($request) {
                $r = $this->collectProjectCostRows($request, $from, $to);
                return [
                    'count'  => $r->count(),
                    'amount' => round((float) $r->sum('actual_cost'), 2),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r60',
                'name'            => 'Projects Cost Summary',
                'category'        => 'Projects and Timesheet',
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_projects'          => $rows->count(),
                'total_cost_budget'       => round((float) $rows->sum('cost_budget'), 2),
                'total_billable_expense'  => round((float) $rows->sum('billable_expense_cost'), 2),
                'total_non_billable_exp'  => round((float) $rows->sum('non_billable_expense_cost'), 2),
                'total_actual_cost'       => $totalActualCost,
            ],
            'comparison' => $comparison,
            'rows'       => $rows,
        ]);
    }

    public function exportProjectsCostSummary(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectProjectCostRows($request, $dateFrom, $dateTo)
            ->sortByDesc('actual_cost')
            ->values();

        $columnDefs = [
            'project_name'              => ['Project Name', fn ($r) => $r['project_name']],
            'project_code'              => ['Project Code', fn ($r) => $r['project_code']],
            'customer_name'             => ['Customer Name', fn ($r) => $r['customer_name']],
            'status'                    => ['Status', fn ($r) => $r['status']],
            'logged_hours_formatted'    => ['Logged Hours', fn ($r) => $r['logged_hours_formatted']],
            'cost_budget'               => ['Cost Budget', fn ($r) => number_format((float) $r['cost_budget'], 2, '.', '')],
            'billable_expense_cost'     => ['Billable Expense', fn ($r) => number_format((float) $r['billable_expense_cost'], 2, '.', '')],
            'non_billable_expense_cost' => ['Non-Billable Expense', fn ($r) => number_format((float) $r['non_billable_expense_cost'], 2, '.', '')],
            'actual_cost'               => ['Total Cost', fn ($r) => number_format((float) $r['actual_cost'], 2, '.', '')],
            'budget_variance'           => ['Budget Variance', fn ($r) => number_format((float) $r['budget_variance'], 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'projects_cost_summary_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function collectProjectCostRows(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        return $this->collectProjectMetrics($request, $dateFrom, $dateTo)->map(function (array $p) {
            $costBudget = (float) ($p['cost_budget'] ?? 0);
            $actualCost = (float) $p['expense_amount'];
            return [
                'project_id'                => $p['project_id'],
                'project_code'              => $p['project_code'],
                'project_name'              => $p['project_name'],
                'customer_id'               => $p['customer_id'],
                'customer_name'             => $p['customer_name'],
                'status'                    => $p['status'],
                'logged_hours'              => $p['logged_hours'],
                'logged_hours_formatted'    => $p['logged_hours_formatted'],
                'cost_budget'               => round($costBudget, 2),
                'billable_expense_cost'     => $p['billable_expense_amount'],
                'non_billable_expense_cost' => $p['non_billable_expense_amount'],
                'actual_cost'               => round($actualCost, 2),
                'budget_variance'           => round($costBudget - $actualCost, 2),
            ];
        })->values();
    }

    /* =====================================================================
     * 3. Projects Revenue Summary (r61)
     * ===================================================================== */

    public function projectsRevenueSummary(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'project_id'      => 'nullable|integer',
            'customer_id'     => 'nullable|integer',
            'status'          => 'nullable|string|max:50',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:project_name,customer_name,revenue_budget,billed_revenue,unbilled_revenue,total_revenue',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $rows = $this->collectProjectRevenueRows($request, $dateFrom, $dateTo);

        $sortBy = $request->input('sort_by', 'total_revenue');
        $sortDir = $request->input('sort_dir', 'desc');
        $rows = $sortDir === 'asc'
            ? $rows->sortBy($sortBy)->values()
            : $rows->sortByDesc($sortBy)->values();

        $totalRevenue = round((float) $rows->sum('total_revenue'), 2);
        $comparison = $this->buildComparison(
            $request,
            $compareWith,
            $comparePeriods,
            $dateFrom,
            $dateTo,
            $rows->count(),
            $totalRevenue,
            function (string $from, string $to) use ($request) {
                $r = $this->collectProjectRevenueRows($request, $from, $to);
                return [
                    'count'  => $r->count(),
                    'amount' => round((float) $r->sum('total_revenue'), 2),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r61',
                'name'            => 'Projects Revenue Summary',
                'category'        => 'Projects and Timesheet',
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_projects'       => $rows->count(),
                'total_revenue_budget' => round((float) $rows->sum('revenue_budget'), 2),
                'total_billed_rev'     => round((float) $rows->sum('billed_revenue'), 2),
                'total_unbilled_rev'   => round((float) $rows->sum('unbilled_revenue'), 2),
                'total_revenue'        => $totalRevenue,
            ],
            'comparison' => $comparison,
            'rows'       => $rows,
        ]);
    }

    public function exportProjectsRevenueSummary(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectProjectRevenueRows($request, $dateFrom, $dateTo)
            ->sortByDesc('total_revenue')
            ->values();

        $columnDefs = [
            'project_name'             => ['Project Name', fn ($r) => $r['project_name']],
            'project_code'             => ['Project Code', fn ($r) => $r['project_code']],
            'customer_name'            => ['Customer Name', fn ($r) => $r['customer_name']],
            'billing_method'           => ['Billing Method', fn ($r) => $r['billing_method']],
            'status'                   => ['Status', fn ($r) => $r['status']],
            'billable_hours_formatted' => ['Billable Hours', fn ($r) => $r['billable_hours_formatted']],
            'revenue_budget'           => ['Revenue Budget', fn ($r) => number_format((float) $r['revenue_budget'], 2, '.', '')],
            'billable_time_revenue'    => ['Time Revenue', fn ($r) => number_format((float) $r['billable_time_revenue'], 2, '.', '')],
            'billable_expense_revenue' => ['Billable Expenses', fn ($r) => number_format((float) $r['billable_expense_revenue'], 2, '.', '')],
            'billed_revenue'           => ['Billed Revenue', fn ($r) => number_format((float) $r['billed_revenue'], 2, '.', '')],
            'unbilled_revenue'         => ['Unbilled Revenue', fn ($r) => number_format((float) $r['unbilled_revenue'], 2, '.', '')],
            'total_revenue'            => ['Total Revenue', fn ($r) => number_format((float) $r['total_revenue'], 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'projects_revenue_summary_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function collectProjectRevenueRows(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        return $this->collectProjectMetrics($request, $dateFrom, $dateTo)->map(function (array $p) {
            $revBudget = (float) ($p['revenue_budget'] ?? 0);
            $timeBillable = (float) $p['billable_amount'];
            $expBillable = (float) $p['billable_expense_amount'];
            $totalRev = round($timeBillable + $expBillable, 2);

            // If fixed cost project has a revenue budget and no hourly time rate revenue, use revenue_budget as fixed revenue base
            if (strtolower((string) $p['billing_method']) === 'fixed cost' && $timeBillable == 0.0 && $revBudget > 0) {
                $totalRev = round($revBudget + $expBillable, 2);
            }

            $billedRev = round((float) $p['billed_amount'] + (float) $p['invoiced_expense_amount'], 2);
            $unbilledRev = round(max(0.0, $totalRev - $billedRev), 2);

            return [
                'project_id'               => $p['project_id'],
                'project_code'             => $p['project_code'],
                'project_name'             => $p['project_name'],
                'customer_id'              => $p['customer_id'],
                'customer_name'            => $p['customer_name'],
                'billing_method'           => $p['billing_method'],
                'status'                   => $p['status'],
                'billable_hours'           => $p['billable_hours'],
                'billable_hours_formatted' => $p['billable_hours_formatted'],
                'revenue_budget'           => round($revBudget, 2),
                'billable_time_revenue'    => round($timeBillable, 2),
                'billable_expense_revenue' => round($expBillable, 2),
                'billed_revenue'           => $billedRev,
                'unbilled_revenue'         => $unbilledRev,
                'total_revenue'            => $totalRev,
                'budget_variance'          => round($totalRev - $revBudget, 2),
            ];
        })->values();
    }

    /* =====================================================================
     * 4. Projects Performance Summary (r62)
     * ===================================================================== */

    public function projectsPerformanceSummary(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'project_id'      => 'nullable|integer',
            'customer_id'     => 'nullable|integer',
            'status'          => 'nullable|string|max:50',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:project_name,customer_name,logged_hours,actual_cost,actual_revenue,profit,profit_margin_pct',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $rows = $this->collectProjectPerformanceRows($request, $dateFrom, $dateTo);

        $sortBy = $request->input('sort_by', 'profit');
        $sortDir = $request->input('sort_dir', 'desc');
        $rows = $sortDir === 'asc'
            ? $rows->sortBy($sortBy)->values()
            : $rows->sortByDesc($sortBy)->values();

        $totalProfit = round((float) $rows->sum('profit'), 2);
        $totalRevenue = round((float) $rows->sum('actual_revenue'), 2);
        $totalCost = round((float) $rows->sum('actual_cost'), 2);

        $comparison = $this->buildComparison(
            $request,
            $compareWith,
            $comparePeriods,
            $dateFrom,
            $dateTo,
            $rows->count(),
            $totalProfit,
            function (string $from, string $to) use ($request) {
                $r = $this->collectProjectPerformanceRows($request, $from, $to);
                return [
                    'count'  => $r->count(),
                    'amount' => round((float) $r->sum('profit'), 2),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r62',
                'name'            => 'Projects Performance Summary',
                'category'        => 'Projects and Timesheet',
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_projects'     => $rows->count(),
                'total_logged_hours' => round((float) $rows->sum('logged_hours'), 2),
                'total_revenue'      => $totalRevenue,
                'total_cost'         => $totalCost,
                'total_profit'       => $totalProfit,
                'overall_margin_pct' => $totalRevenue > 0 ? round(($totalProfit / $totalRevenue) * 100, 1) : 0.0,
            ],
            'comparison' => $comparison,
            'rows'       => $rows,
        ]);
    }

    public function exportProjectsPerformanceSummary(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectProjectPerformanceRows($request, $dateFrom, $dateTo)
            ->sortByDesc('profit')
            ->values();

        $columnDefs = [
            'project_name'             => ['Project Name', fn ($r) => $r['project_name']],
            'project_code'             => ['Project Code', fn ($r) => $r['project_code']],
            'customer_name'            => ['Customer Name', fn ($r) => $r['customer_name']],
            'status'                   => ['Status', fn ($r) => $r['status']],
            'budget_hours'             => ['Budget Hours', fn ($r) => number_format((float) $r['budget_hours'], 2, '.', '')],
            'logged_hours_formatted'   => ['Logged Hours', fn ($r) => $r['logged_hours_formatted']],
            'billable_hours_formatted' => ['Billable Hours', fn ($r) => $r['billable_hours_formatted']],
            'hours_utilization_pct'    => ['Hours Utilization %', fn ($r) => number_format((float) $r['hours_utilization_pct'], 1, '.', '') . '%'],
            'cost_budget'              => ['Cost Budget', fn ($r) => number_format((float) $r['cost_budget'], 2, '.', '')],
            'actual_cost'              => ['Actual Cost', fn ($r) => number_format((float) $r['actual_cost'], 2, '.', '')],
            'revenue_budget'           => ['Revenue Budget', fn ($r) => number_format((float) $r['revenue_budget'], 2, '.', '')],
            'actual_revenue'           => ['Actual Revenue', fn ($r) => number_format((float) $r['actual_revenue'], 2, '.', '')],
            'profit'                   => ['Profit', fn ($r) => number_format((float) $r['profit'], 2, '.', '')],
            'profit_margin_pct'        => ['Profit Margin %', fn ($r) => number_format((float) $r['profit_margin_pct'], 1, '.', '') . '%'],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'projects_performance_summary_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function collectProjectPerformanceRows(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        return $this->collectProjectMetrics($request, $dateFrom, $dateTo)->map(function (array $p) {
            $budgetHours = (float) ($p['budget_hours'] ?? 0);
            $loggedHours = (float) $p['logged_hours'];
            $costBudget = (float) ($p['cost_budget'] ?? 0);
            $actualCost = (float) $p['expense_amount'];
            $revBudget = (float) ($p['revenue_budget'] ?? 0);

            $actualRevenue = (float) $p['billable_amount'] + (float) $p['billable_expense_amount'];
            if (strtolower((string) $p['billing_method']) === 'fixed cost' && (float) $p['billable_amount'] == 0.0 && $revBudget > 0) {
                $actualRevenue = $revBudget + (float) $p['billable_expense_amount'];
            }
            $actualRevenue = round($actualRevenue, 2);

            $profit = round($actualRevenue - $actualCost, 2);
            $marginPct = $actualRevenue > 0 ? round(($profit / $actualRevenue) * 100, 1) : 0.0;
            $utilizationPct = $budgetHours > 0 ? round(($loggedHours / $budgetHours) * 100, 1) : 0.0;

            return [
                'project_id'               => $p['project_id'],
                'project_code'             => $p['project_code'],
                'project_name'             => $p['project_name'],
                'customer_id'              => $p['customer_id'],
                'customer_name'            => $p['customer_name'],
                'billing_method'           => $p['billing_method'],
                'status'                   => $p['status'],
                'budget_hours'             => round($budgetHours, 2),
                'logged_hours'             => $loggedHours,
                'logged_hours_formatted'   => $p['logged_hours_formatted'],
                'billable_hours'           => $p['billable_hours'],
                'billable_hours_formatted' => $p['billable_hours_formatted'],
                'hours_utilization_pct'    => $utilizationPct,
                'cost_budget'              => round($costBudget, 2),
                'actual_cost'              => round($actualCost, 2),
                'revenue_budget'           => round($revBudget, 2),
                'actual_revenue'           => $actualRevenue,
                'profit'                   => $profit,
                'profit_margin_pct'        => $marginPct,
            ];
        })->values();
    }

    /* =====================================================================
     * Shared Project Aggregation, Date Window, Comparison & CSV Export
     * ===================================================================== */

    private function collectProjectMetrics(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $companyId = auth('api')->user()?->company_id;

        $projectQuery = AccountsProject::query()
            ->with([
                'customer:id,display_name,company_name',
                'tasks:id,project_id,name,billable,rate_per_hour',
                'users:id,project_id',
                'timeLogs' => function ($q) use ($dateFrom, $dateTo) {
                    $q->where('is_running', false)->with('task:id,rate_per_hour');
                    if ($dateFrom) {
                        $q->whereDate('date', '>=', $dateFrom);
                    }
                    if ($dateTo) {
                        $q->whereDate('date', '<=', $dateTo);
                    }
                },
            ]);

        if ($companyId) {
            $projectQuery->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
        }
        if ($request->filled('project_id')) {
            $projectQuery->where('id', (int) $request->project_id);
        }
        if ($request->filled('customer_id')) {
            $projectQuery->where('customer_id', (int) $request->customer_id);
        }
        if ($request->filled('status') && strtolower($request->status) !== 'all') {
            $projectQuery->whereRaw('LOWER(status) = ?', [strtolower((string) $request->status)]);
        }
        if ($request->filled('search')) {
            $s = trim((string) $request->search);
            $projectQuery->where(function ($q) use ($s) {
                $q->where('project_name', 'like', "%{$s}%")
                    ->orWhere('project_code', 'like', "%{$s}%")
                    ->orWhere('customer_name', 'like', "%{$s}%");
            });
        }

        $projects = $projectQuery->get();

        // Load expenses tagged to projects inside the selected date window
        $expQuery = AccountsExpense::query()
            ->whereNotNull('project')
            ->where('project', '!=', '')
            ->whereNotIn('status', ['void', 'Void']);

        if ($companyId) {
            $expQuery->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
        }
        if ($dateFrom) {
            $expQuery->whereDate('expense_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $expQuery->whereDate('expense_date', '<=', $dateTo);
        }
        $expensesByProject = $expQuery->get()->groupBy(fn (AccountsExpense $e) => strtolower(trim((string) $e->project)));

        return $projects->map(function (AccountsProject $project) use ($expensesByProject) {
            $loggedSeconds = 0;
            $billableSeconds = 0;
            $billedSeconds = 0;
            $unbilledSeconds = 0;
            $loggedAmount = 0.0;
            $billableAmount = 0.0;
            $billedAmount = 0.0;
            $unbilledAmount = 0.0;

            $projectRate = (float) ($project->rate_per_hour ?? 0);
            $isHourlyProject = strtolower((string) $project->billing_method) === 'hourly rate per project';
            $isHourlyTask = strtolower((string) $project->billing_method) === 'hourly rate per task';

            foreach ($project->timeLogs as $log) {
                $sec = (int) ($log->duration_seconds ?? 0);
                $hours = $sec / 3600;
                $rate = $isHourlyTask
                    ? (float) ($log->task?->rate_per_hour ?? $projectRate)
                    : ($isHourlyProject ? $projectRate : 0.0);
                $amt = $hours * $rate;

                $loggedSeconds += $sec;
                $loggedAmount += $amt;

                if ($log->billable) {
                    $billableSeconds += $sec;
                    $billableAmount += $amt;

                    if ($log->billed) {
                        $billedSeconds += $sec;
                        $billedAmount += $amt;
                    } else {
                        $unbilledSeconds += $sec;
                        $unbilledAmount += $amt;
                    }
                }
            }

            $nonBillableSeconds = max(0, $loggedSeconds - $billableSeconds);
            $projExpenses = $expensesByProject->get(strtolower(trim((string) $project->project_name)), collect());
            $expenseAmount = round((float) $projExpenses->sum('amount'), 2);
            $billableExpense = round((float) $projExpenses->where('is_billable', true)->sum('amount'), 2);
            $nonBillableExpense = round((float) $projExpenses->where('is_billable', false)->sum('amount'), 2);
            $invoicedExpense = round((float) $projExpenses->filter(fn ($e) => $e->is_billable && strtolower((string) $e->status) === 'invoiced')->sum('amount'), 2);

            $customerName = $project->customer_name
                ?: ($project->customer?->display_name ?: ($project->customer?->company_name ?: '—'));

            return [
                'project_id'                  => $project->id,
                'project_code'                => $project->project_code ?? '',
                'project_name'                => $project->project_name ?? '—',
                'customer_id'                 => $project->customer_id,
                'customer_name'               => $customerName,
                'billing_method'              => $project->billing_method ?? 'Fixed Cost',
                'rate_per_hour'               => round($projectRate, 2),
                'status'                      => ucfirst((string) ($project->status ?: 'active')),
                'task_count'                  => $project->tasks->count(),
                'member_count'                => $project->users->count(),
                'budget_hours'                => $project->budget_hours !== null ? round((float) $project->budget_hours, 2) : 0.0,
                'cost_budget'                 => $project->cost_budget !== null ? round((float) $project->cost_budget, 2) : 0.0,
                'revenue_budget'              => $project->revenue_budget !== null ? round((float) $project->revenue_budget, 2) : 0.0,
                'logged_hours'                => round($loggedSeconds / 3600, 2),
                'billable_hours'              => round($billableSeconds / 3600, 2),
                'non_billable_hours'          => round($nonBillableSeconds / 3600, 2),
                'billed_hours'                => round($billedSeconds / 3600, 2),
                'unbilled_hours'              => round($unbilledSeconds / 3600, 2),
                'logged_hours_formatted'      => $this->formatSeconds($loggedSeconds),
                'billable_hours_formatted'    => $this->formatSeconds($billableSeconds),
                'billed_hours_formatted'      => $this->formatSeconds($billedSeconds),
                'unbilled_hours_formatted'    => $this->formatSeconds($unbilledSeconds),
                'logged_amount'               => round($loggedAmount, 2),
                'billable_amount'             => round($billableAmount, 2),
                'billed_amount'               => round($billedAmount, 2),
                'unbilled_amount'             => round($unbilledAmount, 2),
                'expense_amount'              => $expenseAmount,
                'billable_expense_amount'     => $billableExpense,
                'non_billable_expense_amount' => $nonBillableExpense,
                'invoiced_expense_amount'     => $invoicedExpense,
            ];
        })->values();
    }

    private function formatSeconds(int $seconds): string
    {
        $totalMinutes = (int) floor($seconds / 60);
        $hrs = (int) floor($totalMinutes / 60);
        $mins = $totalMinutes % 60;

        return sprintf('%02d:%02d', $hrs, $mins);
    }

    private function resolveDateWindow(Request $request, string $defaultRange = 'this_month'): array
    {
        $range = $request->input('date_range', $defaultRange);
        $now = Carbon::now();

        return match ($range) {
            'today'          => [$now->toDateString(), $now->toDateString()],
            'this_week'      => [$now->copy()->startOfWeek()->toDateString(), $now->copy()->endOfWeek()->toDateString()],
            'this_month'     => [$now->copy()->startOfMonth()->toDateString(), $now->copy()->endOfMonth()->toDateString()],
            'previous_month' => [$now->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(), $now->copy()->subMonthNoOverflow()->endOfMonth()->toDateString()],
            'this_quarter'   => [$now->copy()->startOfQuarter()->toDateString(), $now->copy()->endOfQuarter()->toDateString()],
            'this_year'      => [$now->copy()->startOfYear()->toDateString(), $now->copy()->endOfYear()->toDateString()],
            'previous_year'  => [$now->copy()->subYear()->startOfYear()->toDateString(), $now->copy()->subYear()->endOfYear()->toDateString()],
            'custom'         => [$request->input('date_from'), $request->input('date_to')],
            default          => [null, null],
        };
    }

    private function buildComparison(
        Request $request,
        string $compareWith,
        int $comparePeriods,
        ?string $dateFrom,
        ?string $dateTo,
        int $currentCount,
        float $currentAmount,
        callable $metricsResolver
    ): ?array {
        if ($compareWith === 'none') {
            return null;
        }

        $baseFrom = $dateFrom ? Carbon::parse($dateFrom)->startOfDay() : Carbon::now()->startOfMonth();
        $baseTo = $dateTo ? Carbon::parse($dateTo)->startOfDay() : Carbon::now()->endOfMonth();
        $range = $request->input('date_range', 'this_month');

        $periods = [];
        for ($i = 1; $i <= $comparePeriods; $i++) {
            if ($compareWith === 'previous_year') {
                $pFrom = $baseFrom->copy()->subYearsNoOverflow($i);
                $pTo = $baseTo->copy()->subYearsNoOverflow($i);
            } else {
                if (in_array($range, ['this_month', 'previous_month', 'all'], true)) {
                    $pFrom = $baseFrom->copy()->subMonthsNoOverflow($i)->startOfMonth();
                    $pTo = $pFrom->copy()->endOfMonth();
                } elseif ($range === 'this_quarter') {
                    $pFrom = $baseFrom->copy()->subMonthsNoOverflow($i * 3)->startOfMonth();
                    $pTo = $pFrom->copy()->addMonthsNoOverflow(2)->endOfMonth();
                } elseif (in_array($range, ['this_year', 'previous_year'], true)) {
                    $pFrom = $baseFrom->copy()->subYearsNoOverflow($i)->startOfYear();
                    $pTo = $pFrom->copy()->endOfYear();
                } else {
                    $spanDays = max(1, (int) $baseFrom->diffInDays($baseTo) + 1);
                    $pTo = $baseFrom->copy()->subDays(($i - 1) * $spanDays + 1);
                    $pFrom = $pTo->copy()->subDays($spanDays - 1);
                }
            }

            $metrics = $metricsResolver($pFrom->toDateString(), $pTo->toDateString());
            $prevAmount = round((float) ($metrics['amount'] ?? 0), 2);
            $prevCount = (int) ($metrics['count'] ?? 0);
            $variance = round($currentAmount - $prevAmount, 2);
            $variancePct = $prevAmount != 0.0
                ? round(($variance / abs($prevAmount)) * 100, 1)
                : ($currentAmount != 0.0 ? 100.0 : 0.0);

            $periods[] = [
                'index'           => $i,
                'label'           => $pFrom->toDateString() . ' to ' . $pTo->toDateString(),
                'date_from'       => $pFrom->toDateString(),
                'date_to'         => $pTo->toDateString(),
                'count'           => $prevCount,
                'amount'          => $prevAmount,
                'variance_amount' => $variance,
                'variance_pct'    => $variancePct,
            ];
        }

        return [
            'compare_with'    => $compareWith,
            'compare_periods' => $comparePeriods,
            'current'         => [
                'label'     => $baseFrom->toDateString() . ' to ' . $baseTo->toDateString(),
                'date_from' => $baseFrom->toDateString(),
                'date_to'   => $baseTo->toDateString(),
                'count'     => $currentCount,
                'amount'    => round($currentAmount, 2),
            ],
            'periods'         => $periods,
        ];
    }

    private function streamCustomCsv(iterable $rows, array $columnDefs, ?string $columnsParam, string $fileName): StreamedResponse
    {
        $selectedKeys = array_keys($columnDefs);
        if ($columnsParam !== null && trim($columnsParam) !== '') {
            $requested = array_values(array_filter(
                array_map('trim', explode(',', $columnsParam)),
                fn (string $k) => array_key_exists($k, $columnDefs)
            ));
            if (!empty($requested)) {
                $selectedKeys = $requested;
            }
        }

        return response()->streamDownload(function () use ($rows, $columnDefs, $selectedKeys) {
            $out = fopen('php://output', 'w');
            fputcsv($out, array_map(fn (string $k) => $columnDefs[$k][0], $selectedKeys));

            foreach ($rows as $row) {
                fputcsv($out, array_map(fn (string $k) => $columnDefs[$k][1]($row), $selectedKeys));
            }

            fclose($out);
        }, $fileName, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
