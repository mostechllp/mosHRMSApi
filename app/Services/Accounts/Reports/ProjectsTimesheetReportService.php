<?php

namespace App\Services\Accounts\Reports;

use App\Models\AccountsCustomer;
use App\Models\AccountsExpense;
use App\Models\AccountsProject;
use App\Models\AccountsProjectTask;
use App\Models\AccountsProjectTimeLog;
use App\Models\Company;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Zoho Books-aligned Projects and Timesheet Reports Engine:
 * - Timesheet Details
 * - Timesheet Profitability Summary
 * - Project Summary
 */
class ProjectsTimesheetReportService
{
    public const DATE_RANGES = SalesReportService::DATE_RANGES;

    public const GROUP_BY_OPTIONS = [
        ['value' => 'project',  'label' => 'Projects'],
        ['value' => 'staff',    'label' => 'Staff'],
        ['value' => 'customer', 'label' => 'Customers'],
        ['value' => 'task',     'label' => 'Tasks'],
        ['value' => 'date',     'label' => 'Date'],
        ['value' => 'none',     'label' => 'None'],
    ];

    public const TIMESHEET_STATUS_OPTIONS = [
        ['value' => 'billed',       'label' => 'Billed'],
        ['value' => 'unbilled',     'label' => 'Unbilled'],
        ['value' => 'non_billable', 'label' => 'Non-Billable'],
        ['value' => 'billable',     'label' => 'Billable'],
    ];

    public const PROJECT_STATUS_OPTIONS = [
        ['value' => 'active',    'label' => 'Active'],
        ['value' => 'inactive',  'label' => 'Inactive'],
        ['value' => 'completed', 'label' => 'Completed'],
    ];

    public const BILLING_METHOD_OPTIONS = [
        ['value' => 'Hourly Rate Per Project', 'label' => 'Hourly Rate Per Project'],
        ['value' => 'Hourly Rate Per Task',    'label' => 'Hourly Rate Per Task'],
        ['value' => 'Fixed Cost',              'label' => 'Fixed Cost'],
    ];

    private const EXCLUDED_EXPENSE_STATUSES = ['draft', 'void', 'cancelled'];

    public function __construct(private readonly BusinessOverviewDataHelper $helper)
    {
    }

    /**
     * Shared filter dropdown options for Projects and Timesheet reports.
     */
    public function formOptions(?int $companyId): array
    {
        $projects = collect();
        if (Schema::hasTable('accounts_projects')) {
            $projects = $this->helper->scopeCompany(AccountsProject::query(), $companyId)
                ->orderBy('project_name')
                ->get(['id', 'project_name', 'project_code', 'customer_id', 'billing_method', 'status'])
                ->map(fn (AccountsProject $p) => [
                    'id'             => $p->id,
                    'name'           => $p->project_name,
                    'project_code'   => $p->project_code,
                    'customer_id'    => $p->customer_id,
                    'billing_method' => $p->billing_method,
                    'status'         => $p->status,
                ])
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

        $tasks = collect();
        if (Schema::hasTable('accounts_project_tasks')) {
            $tasks = AccountsProjectTask::query()
                ->when($companyId, fn (Builder $q) => $q->whereHas('project', fn (Builder $pq) => $this->helper->scopeCompany($pq, $companyId)))
                ->orderBy('name')
                ->get(['id', 'project_id', 'name'])
                ->map(fn (AccountsProjectTask $t) => [
                    'id'         => $t->id,
                    'project_id' => $t->project_id,
                    'name'       => $t->name,
                ])
                ->values();
        }

        $staff = collect();
        if (Schema::hasTable('accounts_project_time_logs')) {
            $userIds = $this->helper->scopeCompany(AccountsProjectTimeLog::query(), $companyId)
                ->whereNotNull('user_id')
                ->distinct()
                ->pluck('user_id')
                ->all();

            if (!empty($userIds) && Schema::hasTable('users')) {
                $staff = User::query()
                    ->whereIn('id', $userIds)
                    ->orderBy('name')
                    ->get(['id', 'name', 'email'])
                    ->map(fn (User $u) => [
                        'id'    => $u->id,
                        'name'  => $u->name ?: $u->email,
                        'email' => $u->email,
                    ])
                    ->values();
            }
        }

        return [
            'date_ranges'              => self::DATE_RANGES,
            'group_by_options'         => self::GROUP_BY_OPTIONS,
            'timesheet_status_options' => self::TIMESHEET_STATUS_OPTIONS,
            'project_status_options'   => self::PROJECT_STATUS_OPTIONS,
            'billing_methods'          => self::BILLING_METHOD_OPTIONS,
            'projects'                 => $projects,
            'customers'                => $customers,
            'tasks'                    => $tasks,
            'staff'                    => $staff,
            'base_currency'            => \App\Models\RegionalSetting::getDefaultCurrency($companyId),
        ];
    }

    /* =====================================================================
     * 1. Timesheet Details
     * ===================================================================== */

    public function timesheetDetails(?int $companyId, array $filters): array
    {
        [$dateRangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'this_month',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        $groupBy = $filters['group_by'] ?? 'project';
        $projectFilter = !empty($filters['project_id']) ? (int) $filters['project_id'] : null;
        $customerFilter = !empty($filters['customer_id']) ? (int) $filters['customer_id'] : null;
        $taskFilter = !empty($filters['task_id']) ? (int) $filters['task_id'] : null;
        $userFilter = !empty($filters['user_id']) ? (int) $filters['user_id'] : null;
        $statusFilter = strtolower(trim((string) ($filters['status'] ?? '')));
        $search = strtolower(trim((string) ($filters['search'] ?? '')));

        $rows = collect();
        $loggedSeconds = 0;
        $nonBillableSeconds = 0;
        $billedSeconds = 0;
        $unbilledSeconds = 0;

        if (Schema::hasTable('accounts_project_time_logs')) {
            $logQ = $this->helper->scopeCompany(
                AccountsProjectTimeLog::with(['project.customer', 'task', 'user']),
                $companyId
            );
            $this->applyDateWindow($logQ, 'date', $startDate, $endDate);

            if ($projectFilter) {
                $logQ->where('project_id', $projectFilter);
            }
            if ($taskFilter) {
                $logQ->where('task_id', $taskFilter);
            }
            if ($userFilter) {
                $logQ->where('user_id', $userFilter);
            }
            if ($customerFilter) {
                $logQ->whereHas('project', fn (Builder $pq) => $pq->where('customer_id', $customerFilter));
            }

            foreach ($logQ->orderByDesc('date')->orderByDesc('id')->get() as $log) {
                $bucketStatus = $this->resolveLogBillingBucket($log);
                if ($statusFilter !== '' && $statusFilter !== 'all') {
                    if ($statusFilter === 'billable' && $bucketStatus === 'non_billable') {
                        continue;
                    }
                    if ($statusFilter !== 'billable' && $bucketStatus !== $statusFilter) {
                        continue;
                    }
                }

                $projectName = $log->project?->project_name ?: 'Unassigned Project';
                $customerName = $this->resolveProjectCustomerName($log->project);
                $taskName = $log->task?->name ?: ($log->task_name ?: '—');
                $staffName = $log->user?->name ?: ($log->user_name ?: '—');
                $notes = (string) ($log->notes ?: '—');
                $secs = max(0, (int) ($log->duration_seconds ?? 0));
                $statusLabel = match ($bucketStatus) {
                    'billed'       => 'Billed',
                    'non_billable' => 'Non-Billable',
                    default        => 'Unbilled',
                };

                $row = [
                    'time_log_id'          => $log->id,
                    'project_id'           => $log->project_id,
                    'customer_id'          => $log->project?->customer_id,
                    'task_id'              => $log->task_id,
                    'user_id'              => $log->user_id,
                    'date'                 => $log->date ? Carbon::parse($log->date)->format('Y-m-d') : null,
                    'project_name'         => $projectName,
                    'customer_name'        => $customerName,
                    'task_name'            => $taskName,
                    'staff_name'           => $staffName,
                    'notes'                => $notes,
                    'logged_hours'         => $this->formatSecondsToHhMm($secs),
                    'logged_hours_decimal' => round($secs / 3600, 2),
                    'logged_seconds'       => $secs,
                    'status'               => $statusLabel,
                ];

                if ($search !== '' && !str_contains(strtolower($projectName), $search)
                    && !str_contains(strtolower($customerName), $search)
                    && !str_contains(strtolower($taskName), $search)
                    && !str_contains(strtolower($staffName), $search)
                    && !str_contains(strtolower($notes), $search)) {
                    continue;
                }

                $loggedSeconds += $secs;
                if ($bucketStatus === 'non_billable') {
                    $nonBillableSeconds += $secs;
                } elseif ($bucketStatus === 'billed') {
                    $billedSeconds += $secs;
                } else {
                    $unbilledSeconds += $secs;
                }

                $rows->push($row);
            }
        }

        $columns = [
            ['key' => 'date',          'label' => 'DATE',         'align' => 'left',  'format' => 'text'],
            ['key' => 'project_name',  'label' => 'PROJECT',      'align' => 'left',  'format' => 'text'],
            ['key' => 'customer_name', 'label' => 'CUSTOMER',     'align' => 'left',  'format' => 'text'],
            ['key' => 'task_name',     'label' => 'TASK',         'align' => 'left',  'format' => 'text'],
            ['key' => 'staff_name',    'label' => 'STAFF',        'align' => 'left',  'format' => 'text'],
            ['key' => 'notes',         'label' => 'NOTES',        'align' => 'left',  'format' => 'text'],
            ['key' => 'logged_hours',  'label' => 'LOGGED HOURS', 'align' => 'right', 'format' => 'text'],
            ['key' => 'status',        'label' => 'STATUS',       'align' => 'left',  'format' => 'text'],
        ];

        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'date', $filters['sort_dir'] ?? 'desc', [
            'date', 'project_name', 'customer_name', 'task_name', 'staff_name', 'logged_seconds', 'status',
        ]);

        $groups = $this->buildTimesheetGroups($rows, $groupBy);

        $summary = [
            'entry_count'                => $rows->count(),
            'logged_hours'               => $this->formatSecondsToHhMm($loggedSeconds),
            'logged_hours_decimal'       => round($loggedSeconds / 3600, 2),
            'non_billable_hours'         => $this->formatSecondsToHhMm($nonBillableSeconds),
            'non_billable_hours_decimal' => round($nonBillableSeconds / 3600, 2),
            'billed_hours'               => $this->formatSecondsToHhMm($billedSeconds),
            'billed_hours_decimal'       => round($billedSeconds / 3600, 2),
            'unbilled_hours'             => $this->formatSecondsToHhMm($unbilledSeconds),
            'unbilled_hours_decimal'     => round($unbilledSeconds / 3600, 2),
        ];

        $totalsRow = [
            'date'         => 'Total',
            'logged_hours' => $summary['logged_hours'],
        ];

        return $this->formatReportPayload(
            companyId: $companyId,
            reportKey: 'timesheet-details',
            reportName: 'Timesheet Details',
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate,
            displayPeriod: $displayPeriod,
            columns: $columns,
            rows: $rows->map(fn (array $r) => collect($r)->except('logged_seconds')->all())->values()->all(),
            summary: $summary,
            totalsRow: $totalsRow,
            chartData: ['labels' => [], 'datasets' => []],
            meta: [
                'group_by' => $groupBy,
                'groups'   => $groups,
            ]
        );
    }

    /* =====================================================================
     * 2. Timesheet Profitability Summary
     * ===================================================================== */

    public function timesheetProfitabilitySummary(?int $companyId, array $filters): array
    {
        [$dateRangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'this_month',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        $projectFilter = !empty($filters['project_id']) ? (int) $filters['project_id'] : null;
        $customerFilter = !empty($filters['customer_id']) ? (int) $filters['customer_id'] : null;
        $userFilter = !empty($filters['user_id']) ? (int) $filters['user_id'] : null;
        $search = strtolower(trim((string) ($filters['search'] ?? '')));

        $projects = $this->loadProjects($companyId, $projectFilter, $customerFilter, null, null);
        $logsByProject = $this->loadTimeLogsByProject($companyId, $startDate, $endDate, $projects->pluck('id')->all(), $userFilter);
        $expensesByProjectName = $this->loadProjectExpenses($companyId, $startDate, $endDate);

        $rows = $projects->map(function (AccountsProject $project) use ($logsByProject, $expensesByProjectName, $userFilter) {
            $logs = $logsByProject->get($project->id, collect());
            if ($userFilter && $logs->isEmpty()) {
                return null;
            }

            $loggedSeconds = 0;
            $billingAmount = 0.0;

            foreach ($logs as $log) {
                $secs = max(0, (int) ($log->duration_seconds ?? 0));
                $loggedSeconds += $secs;
                if ($this->resolveLogBillingBucket($log) !== 'non_billable') {
                    $billingAmount += $this->calculateHourlyLogAmount($project, $log);
                }
            }

            if ($project->billing_method === 'Fixed Cost' && $logs->isNotEmpty()) {
                $billingAmount = (float) ($project->revenue_budget ?: $project->rate_per_hour);
            }

            $totalCost = (float) ($expensesByProjectName[strtolower(trim($project->project_name))] ?? 0.0);
            $profit = $billingAmount - $totalCost;

            return [
                'project_id'           => $project->id,
                'project_name'         => $project->project_name,
                'customer_name'        => $this->resolveProjectCustomerName($project),
                'logged_hours'         => $this->formatSecondsToHhMm($loggedSeconds),
                'logged_hours_decimal' => round($loggedSeconds / 3600, 2),
                'logged_seconds'       => $loggedSeconds,
                'billing_amount'       => round($billingAmount, 2),
                'total_cost'           => round($totalCost, 2),
                'profit'               => round($profit, 2),
            ];
        })->filter()->values();

        if ($search !== '') {
            $rows = $rows->filter(function (array $r) use ($search) {
                return str_contains(strtolower($r['project_name']), $search)
                    || str_contains(strtolower($r['customer_name']), $search);
            })->values();
        }

        $columns = [
            ['key' => 'project_name',   'label' => 'PROJECT',              'align' => 'left',  'format' => 'text'],
            ['key' => 'customer_name',  'label' => 'CUSTOMER',             'align' => 'left',  'format' => 'text'],
            ['key' => 'logged_hours',   'label' => 'LOGGED HOURS',         'align' => 'right', 'format' => 'text'],
            ['key' => 'billing_amount', 'label' => 'BILLING AMOUNT (FCY)', 'align' => 'right', 'format' => 'currency'],
            ['key' => 'total_cost',     'label' => 'TOTAL COST',           'align' => 'right', 'format' => 'currency'],
            ['key' => 'profit',         'label' => 'PROFIT',               'align' => 'right', 'format' => 'currency'],
        ];

        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'profit', $filters['sort_dir'] ?? 'desc', [
            'project_name', 'customer_name', 'logged_seconds', 'billing_amount', 'total_cost', 'profit',
        ]);

        $totalSeconds = (int) $rows->sum('logged_seconds');
        $totalBilling = round((float) $rows->sum('billing_amount'), 2);
        $totalCost = round((float) $rows->sum('total_cost'), 2);
        $totalProfit = round((float) $rows->sum('profit'), 2);

        $summary = [
            'project_count'        => $rows->count(),
            'total_logged_hours'   => $this->formatSecondsToHhMm($totalSeconds),
            'total_logged_decimal' => round($totalSeconds / 3600, 2),
            'total_billing_amount' => $totalBilling,
            'total_cost'           => $totalCost,
            'total_profit'         => $totalProfit,
        ];

        $totalsRow = [
            'project_name'   => 'Total',
            'logged_hours'   => $summary['total_logged_hours'],
            'billing_amount' => $totalBilling,
            'total_cost'     => $totalCost,
            'profit'         => $totalProfit,
        ];

        $topChart = $rows->sortByDesc('billing_amount')->take(10)->values();
        $chartData = [
            'labels'   => $topChart->pluck('project_name')->all(),
            'datasets' => [
                ['label' => 'Billing Amount', 'data' => $topChart->pluck('billing_amount')->all()],
                ['label' => 'Total Cost',     'data' => $topChart->pluck('total_cost')->all()],
                ['label' => 'Profit',         'data' => $topChart->pluck('profit')->all()],
            ],
        ];

        return $this->formatReportPayload(
            companyId: $companyId,
            reportKey: 'timesheet-profitability-summary',
            reportName: 'Timesheet Profitability Summary',
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate,
            displayPeriod: $displayPeriod,
            columns: $columns,
            rows: $rows->map(fn (array $r) => collect($r)->except('logged_seconds')->all())->values()->all(),
            summary: $summary,
            totalsRow: $totalsRow,
            chartData: $chartData
        );
    }

    /* =====================================================================
     * 3. Project Summary
     * ===================================================================== */

    public function projectSummary(?int $companyId, array $filters): array
    {
        [$dateRangeKey, $startDate, $endDate, $displayPeriod] = $this->resolveWindow(
            $filters['date_range'] ?? 'this_month',
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        $projectFilter = !empty($filters['project_id']) ? (int) $filters['project_id'] : null;
        $customerFilter = !empty($filters['customer_id']) ? (int) $filters['customer_id'] : null;
        $statusFilter = strtolower(trim((string) ($filters['status'] ?? '')));
        $billingFilter = trim((string) ($filters['billing_method'] ?? ''));
        $search = strtolower(trim((string) ($filters['search'] ?? '')));

        $projects = $this->loadProjects($companyId, $projectFilter, $customerFilter, $statusFilter, $billingFilter);
        $logsByProject = $this->loadTimeLogsByProject($companyId, $startDate, $endDate, $projects->pluck('id')->all());

        $rows = $projects->map(function (AccountsProject $project) use ($logsByProject) {
            $logs = $logsByProject->get($project->id, collect());
            $loggedSec = 0;
            $billedSec = 0;
            $unbilledSec = 0;
            $nonBillableSec = 0;
            $billedAmt = 0.0;
            $unbilledAmt = 0.0;

            foreach ($logs as $log) {
                $secs = max(0, (int) ($log->duration_seconds ?? 0));
                $loggedSec += $secs;
                $bucket = $this->resolveLogBillingBucket($log);
                $amt = $bucket !== 'non_billable' ? $this->calculateHourlyLogAmount($project, $log) : 0.0;

                if ($bucket === 'billed') {
                    $billedSec += $secs;
                    $billedAmt += $amt;
                } elseif ($bucket === 'unbilled') {
                    $unbilledSec += $secs;
                    $unbilledAmt += $amt;
                } else {
                    $nonBillableSec += $secs;
                }
            }

            if ($project->billing_method === 'Fixed Cost' && $logs->isNotEmpty()) {
                $fixedTotal = (float) ($project->revenue_budget ?: $project->rate_per_hour);
                if ($billedSec > 0 && $unbilledSec === 0) {
                    $billedAmt = $fixedTotal;
                } elseif ($unbilledSec > 0 && $billedSec === 0) {
                    $unbilledAmt = $fixedTotal;
                } elseif ($billedSec + $unbilledSec > 0) {
                    $ratio = $billedSec / ($billedSec + $unbilledSec);
                    $billedAmt = $fixedTotal * $ratio;
                    $unbilledAmt = $fixedTotal * (1 - $ratio);
                }
            }

            $loggedAmt = $billedAmt + $unbilledAmt;

            return [
                'project_id'         => $project->id,
                'project_name'       => $project->project_name,
                'project_code'       => $project->project_code ?: '—',
                'customer_name'      => $this->resolveProjectCustomerName($project),
                'billing_method'     => $project->billing_method ?: '—',
                'status'             => ucfirst(strtolower((string) ($project->status ?: 'active'))),
                'budget_hours'       => round((float) ($project->budget_hours ?? 0), 2),
                'logged_hours'       => $this->formatSecondsToHhMm($loggedSec),
                'billed_hours'       => $this->formatSecondsToHhMm($billedSec),
                'unbilled_hours'     => $this->formatSecondsToHhMm($unbilledSec),
                'non_billable_hours' => $this->formatSecondsToHhMm($nonBillableSec),
                'logged_seconds'     => $loggedSec,
                'billed_seconds'     => $billedSec,
                'unbilled_seconds'   => $unbilledSec,
                'non_billable_seconds' => $nonBillableSec,
                'logged_amount'      => round($loggedAmt, 2),
                'billed_amount'      => round($billedAmt, 2),
                'unbilled_amount'    => round($unbilledAmt, 2),
                'revenue_budget'     => round((float) ($project->revenue_budget ?? 0), 2),
                'cost_budget'        => round((float) ($project->cost_budget ?? 0), 2),
            ];
        });

        if ($search !== '') {
            $rows = $rows->filter(function (array $r) use ($search) {
                return str_contains(strtolower($r['project_name']), $search)
                    || str_contains(strtolower($r['project_code']), $search)
                    || str_contains(strtolower($r['customer_name']), $search)
                    || str_contains(strtolower($r['billing_method']), $search);
            })->values();
        }

        $columns = [
            ['key' => 'project_name',       'label' => 'PROJECT NAME',   'align' => 'left',  'format' => 'text'],
            ['key' => 'project_code',       'label' => 'PROJECT CODE',   'align' => 'left',  'format' => 'text'],
            ['key' => 'customer_name',      'label' => 'CUSTOMER NAME',  'align' => 'left',  'format' => 'text'],
            ['key' => 'billing_method',     'label' => 'BILLING METHOD', 'align' => 'left',  'format' => 'text'],
            ['key' => 'status',             'label' => 'STATUS',         'align' => 'left',  'format' => 'text'],
            ['key' => 'budget_hours',       'label' => 'BUDGET HOURS',   'align' => 'right', 'format' => 'number'],
            ['key' => 'logged_hours',       'label' => 'LOGGED HOURS',   'align' => 'right', 'format' => 'text'],
            ['key' => 'billed_hours',       'label' => 'BILLED HOURS',   'align' => 'right', 'format' => 'text'],
            ['key' => 'unbilled_hours',     'label' => 'UNBILLED HOURS', 'align' => 'right', 'format' => 'text'],
            ['key' => 'logged_amount',      'label' => 'LOGGED AMOUNT',  'align' => 'right', 'format' => 'currency'],
            ['key' => 'billed_amount',      'label' => 'BILLED AMOUNT',  'align' => 'right', 'format' => 'currency'],
            ['key' => 'unbilled_amount',    'label' => 'UNBILLED AMOUNT','align' => 'right', 'format' => 'currency'],
        ];

        $rows = $this->sortRows($rows, $filters['sort_by'] ?? 'project_name', $filters['sort_dir'] ?? 'asc', [
            'project_name', 'customer_name', 'budget_hours', 'logged_seconds', 'logged_amount', 'billed_amount', 'unbilled_amount',
        ]);

        $totalLoggedSec = (int) $rows->sum('logged_seconds');
        $totalBilledSec = (int) $rows->sum('billed_seconds');
        $totalUnbilledSec = (int) $rows->sum('unbilled_seconds');

        $summary = [
            'project_count'        => $rows->count(),
            'total_logged_hours'   => $this->formatSecondsToHhMm($totalLoggedSec),
            'total_billed_hours'   => $this->formatSecondsToHhMm($totalBilledSec),
            'total_unbilled_hours' => $this->formatSecondsToHhMm($totalUnbilledSec),
            'total_logged_amount'  => round((float) $rows->sum('logged_amount'), 2),
            'total_billed_amount'  => round((float) $rows->sum('billed_amount'), 2),
            'total_unbilled_amount'=> round((float) $rows->sum('unbilled_amount'), 2),
        ];

        $totalsRow = [
            'project_name'    => 'Total',
            'budget_hours'    => round((float) $rows->sum('budget_hours'), 2),
            'logged_hours'    => $summary['total_logged_hours'],
            'billed_hours'    => $summary['total_billed_hours'],
            'unbilled_hours'  => $summary['total_unbilled_hours'],
            'logged_amount'   => $summary['total_logged_amount'],
            'billed_amount'   => $summary['total_billed_amount'],
            'unbilled_amount' => $summary['total_unbilled_amount'],
        ];

        $topChart = $rows->sortByDesc('logged_amount')->take(10)->values();
        $chartData = [
            'labels'   => $topChart->pluck('project_name')->all(),
            'datasets' => [
                ['label' => 'Billed Amount',   'data' => $topChart->pluck('billed_amount')->all()],
                ['label' => 'Unbilled Amount', 'data' => $topChart->pluck('unbilled_amount')->all()],
            ],
        ];

        return $this->formatReportPayload(
            companyId: $companyId,
            reportKey: 'project-summary',
            reportName: 'Project Summary',
            dateRangeKey: $dateRangeKey,
            startDate: $startDate,
            endDate: $endDate,
            displayPeriod: $displayPeriod,
            columns: $columns,
            rows: $rows->map(fn (array $r) => collect($r)->except([
                'logged_seconds', 'billed_seconds', 'unbilled_seconds', 'non_billable_seconds',
            ])->all())->values()->all(),
            summary: $summary,
            totalsRow: $totalsRow,
            chartData: $chartData
        );
    }

    /* =====================================================================
     * Shared Helpers
     * ===================================================================== */

    private function loadProjects(
        ?int $companyId,
        ?int $projectId,
        ?int $customerId,
        ?string $status,
        ?string $billingMethod
    ): Collection {
        if (!Schema::hasTable('accounts_projects')) {
            return collect();
        }

        return $this->helper->scopeCompany(AccountsProject::with('customer'), $companyId)
            ->when($projectId, fn (Builder $q) => $q->where('id', $projectId))
            ->when($customerId, fn (Builder $q) => $q->where('customer_id', $customerId))
            ->when($status && $status !== 'all', fn (Builder $q) => $q->whereRaw('LOWER(status) = ?', [strtolower($status)]))
            ->when($billingMethod && strtolower($billingMethod) !== 'all', fn (Builder $q) => $q->where('billing_method', $billingMethod))
            ->orderBy('project_name')
            ->get();
    }

    private function loadTimeLogsByProject(
        ?int $companyId,
        ?Carbon $startDate,
        ?Carbon $endDate,
        array $projectIds,
        ?int $userId = null
    ): Collection {
        if (empty($projectIds) || !Schema::hasTable('accounts_project_time_logs')) {
            return collect();
        }

        $q = $this->helper->scopeCompany(AccountsProjectTimeLog::with('task'), $companyId)
            ->whereIn('project_id', $projectIds)
            ->when($userId, fn (Builder $bq) => $bq->where('user_id', $userId));

        $this->applyDateWindow($q, 'date', $startDate, $endDate);

        return $q->get()->groupBy('project_id');
    }

    /**
     * @return array<string, float>
     */
    private function loadProjectExpenses(?int $companyId, ?Carbon $startDate, ?Carbon $endDate): array
    {
        if (!Schema::hasTable('accounts_expenses')) {
            return [];
        }

        $q = $this->helper->scopeCompany(AccountsExpense::query(), $companyId)
            ->whereNotNull('project')
            ->where('project', '!=', '')
            ->where(function (Builder $sq) {
                $sq->whereNull('status')
                    ->orWhereNotIn(DB::raw('LOWER(status)'), self::EXCLUDED_EXPENSE_STATUSES);
            });

        $this->applyDateWindow($q, 'expense_date', $startDate, $endDate);

        $map = [];
        foreach ($q->get(['project', 'amount']) as $exp) {
            $key = strtolower(trim((string) $exp->project));
            $map[$key] = ($map[$key] ?? 0.0) + (float) $exp->amount;
        }

        return $map;
    }

    private function resolveLogBillingBucket(AccountsProjectTimeLog $log): string
    {
        $status = strtolower(trim((string) ($log->status ?? '')));
        if (!$log->billable || $status === 'non_billable') {
            return 'non_billable';
        }
        if ($log->billed || $status === 'billed') {
            return 'billed';
        }

        return 'unbilled';
    }

    private function calculateHourlyLogAmount(AccountsProject $project, AccountsProjectTimeLog $log): float
    {
        $hours = max(0, (int) ($log->duration_seconds ?? 0)) / 3600;
        $method = strtolower(trim((string) ($project->billing_method ?? '')));

        if ($method === 'hourly rate per task') {
            $rate = (float) ($log->task?->rate_per_hour ?? $project->rate_per_hour ?? 0);
            return $hours * $rate;
        }

        if ($method === 'fixed cost') {
            return 0.0;
        }

        return $hours * (float) ($project->rate_per_hour ?? 0);
    }

    private function buildTimesheetGroups(Collection $rows, string $groupBy): array
    {
        if ($groupBy === 'none' || $rows->isEmpty()) {
            return [];
        }

        $field = match ($groupBy) {
            'staff'    => 'staff_name',
            'customer' => 'customer_name',
            'task'     => 'task_name',
            'date'     => 'date',
            default    => 'project_name',
        };

        return $rows->groupBy($field)->map(function (Collection $items, string $label) {
            $secs = (int) $items->sum('logged_seconds');
            return [
                'group_label'          => $label ?: '—',
                'entry_count'          => $items->count(),
                'logged_hours'         => $this->formatSecondsToHhMm($secs),
                'logged_hours_decimal' => round($secs / 3600, 2),
                'items'                => $items->map(fn (array $r) => collect($r)->except('logged_seconds')->all())->values()->all(),
            ];
        })->values()->all();
    }

    private function resolveProjectCustomerName(?AccountsProject $project): string
    {
        if (!$project) {
            return '—';
        }

        if ($project->customer) {
            $name = trim((string) ($project->customer->display_name ?: $project->customer->company_name ?: ''));
            if ($name !== '') {
                return $name;
            }
        }

        return trim((string) ($project->customer_name ?: '')) ?: '—';
    }

    private function formatSecondsToHhMm(int $seconds): string
    {
        $totalMinutes = (int) floor(max(0, $seconds) / 60);
        $hours = (int) floor($totalMinutes / 60);
        $minutes = $totalMinutes % 60;

        return sprintf('%02d:%02d', $hours, $minutes);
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
                'category'       => 'Projects and Timesheet',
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
