<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Http\Controllers\Api\ApiController;
use App\Models\AccountsBill;
use App\Models\AccountsBillItem;
use App\Models\AccountsChartOfAccount;
use App\Models\AccountsCustomer;
use App\Models\AccountsExpense;
use App\Models\AccountsProject;
use App\Models\AccountsVendor;
use App\Models\AccountsVendorCredit;
use App\Models\AccountsVendorCreditItem;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PurchaseExpenseReportApiController extends ApiController
{
    private const DATE_RANGES = [
        ['key' => 'today',          'label' => 'Today'],
        ['key' => 'this_week',      'label' => 'This Week'],
        ['key' => 'this_month',     'label' => 'This Month'],
        ['key' => 'previous_month', 'label' => 'Previous Month'],
        ['key' => 'this_quarter',   'label' => 'This Quarter'],
        ['key' => 'this_year',      'label' => 'This Year'],
        ['key' => 'previous_year',  'label' => 'Previous Year'],
        ['key' => 'all',            'label' => 'All Time'],
        ['key' => 'custom',         'label' => 'Custom'],
    ];

    /**
     * Dropdown filter options shared across Purchases & Expenses reports.
     */
    public function formOptions(): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $vendors = AccountsVendor::query()
            ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
            ->orderBy('display_name')
            ->get(['id', 'display_name', 'name', 'company_name', 'first_name', 'last_name'])
            ->map(function (AccountsVendor $v) {
                $name = $v->display_name
                    ?: ($v->company_name ?: ($v->name ?: trim(($v->first_name ?? '') . ' ' . ($v->last_name ?? ''))));
                return ['id' => $v->id, 'name' => $name];
            })
            ->filter(fn ($v) => $v['name'] !== '')
            ->values();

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

        $expenseAccounts = AccountsChartOfAccount::query()
            ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
            ->where('status', 'active')
            ->whereIn('account_type', ['Expense', 'Cost Of Goods Sold', 'Other Expense'])
            ->orderBy('account_name')
            ->get(['id', 'account_name', 'account_type']);

        $projects = AccountsProject::query()
            ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
            ->orderBy('project_name')
            ->get(['id', 'project_name']);

        return $this->success([
            'date_ranges'      => self::DATE_RANGES,
            'vendors'          => $vendors,
            'customers'        => $customers,
            'expense_accounts' => $expenseAccounts,
            'projects'         => $projects,
            'expense_statuses' => ['all', 'unbilled', 'invoiced', 'reimbursed', 'non-billable', 'billable'],
        ]);
    }

    /* =====================================================================
     * 5. Expenses by Customer (r48)
     * ===================================================================== */

    public function expensesByCustomer(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'customer_id'     => 'nullable|integer',
            'status'          => 'nullable|string|max:50',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:customer_name,expense_count,billable_amount,non_billable_amount,total_amount',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $rows = $this->collectExpensesByCustomer($request, $dateFrom, $dateTo);

        $sortBy = $request->input('sort_by', 'total_amount');
        $sortDir = $request->input('sort_dir', 'desc');
        $rows = $sortDir === 'asc'
            ? $rows->sortBy($sortBy)->values()
            : $rows->sortByDesc($sortBy)->values();

        $totalAmount = round((float) $rows->sum('total_amount'), 2);
        $comparison = $this->buildComparison(
            $request,
            $compareWith,
            $comparePeriods,
            $dateFrom,
            $dateTo,
            (int) $rows->sum('expense_count'),
            $totalAmount,
            function (string $from, string $to) use ($request) {
                $r = $this->collectExpensesByCustomer($request, $from, $to);
                return [
                    'count'  => (int) $r->sum('expense_count'),
                    'amount' => round((float) $r->sum('total_amount'), 2),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r48',
                'name'            => 'Expenses by Customer',
                'category'        => 'Purchases and Expenses',
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_customers' => $rows->count(),
                'total_expenses'  => (int) $rows->sum('expense_count'),
                'total_amount'    => $totalAmount,
            ],
            'comparison' => $comparison,
            'rows'       => $rows,
        ]);
    }

    public function exportExpensesByCustomer(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectExpensesByCustomer($request, $dateFrom, $dateTo)
            ->sortByDesc('total_amount')
            ->values();

        $columnDefs = [
            'customer_name'       => ['Customer Name', fn ($r) => $r['customer_name']],
            'expense_count'       => ['Expense Count', fn ($r) => $r['expense_count']],
            'billable_amount'     => ['Billable Amount', fn ($r) => number_format((float) $r['billable_amount'], 2, '.', '')],
            'non_billable_amount' => ['Non-Billable Amount', fn ($r) => number_format((float) $r['non_billable_amount'], 2, '.', '')],
            'total_amount'        => ['Total Amount', fn ($r) => number_format((float) $r['total_amount'], 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'expenses_by_customer_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function collectExpensesByCustomer(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $query = $this->buildExpenseQuery($request, $dateFrom, $dateTo)
            ->where(function ($q) {
                $q->whereNotNull('customer_id')
                    ->orWhere(fn ($s) => $s->whereNotNull('customer_name')->where('customer_name', '!=', ''));
            });

        return $query->get()
            ->groupBy(fn (AccountsExpense $e) => ($e->customer_id ?? 'name') . '|' . ($e->customer_name ?? '—'))
            ->map(function ($group) {
                $first = $group->first();
                return [
                    'customer_id'         => $first->customer_id,
                    'customer_name'       => $first->customer_name ?: ('Customer #' . $first->customer_id),
                    'expense_count'       => $group->count(),
                    'billable_amount'     => round((float) $group->where('is_billable', true)->sum('amount'), 2),
                    'non_billable_amount' => round((float) $group->where('is_billable', false)->sum('amount'), 2),
                    'total_amount'        => round((float) $group->sum('amount'), 2),
                ];
            })
            ->values();
    }

    /* =====================================================================
     * 6. Expenses by Project (r49)
     * ===================================================================== */

    public function expensesByProject(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'customer_id'     => 'nullable|integer',
            'project'         => 'nullable|string|max:150',
            'status'          => 'nullable|string|max:50',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:project_name,expense_count,billable_amount,non_billable_amount,total_amount',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $rows = $this->collectExpensesByProject($request, $dateFrom, $dateTo);

        $sortBy = $request->input('sort_by', 'total_amount');
        $sortDir = $request->input('sort_dir', 'desc');
        $rows = $sortDir === 'asc'
            ? $rows->sortBy($sortBy)->values()
            : $rows->sortByDesc($sortBy)->values();

        $totalAmount = round((float) $rows->sum('total_amount'), 2);
        $comparison = $this->buildComparison(
            $request,
            $compareWith,
            $comparePeriods,
            $dateFrom,
            $dateTo,
            (int) $rows->sum('expense_count'),
            $totalAmount,
            function (string $from, string $to) use ($request) {
                $r = $this->collectExpensesByProject($request, $from, $to);
                return [
                    'count'  => (int) $r->sum('expense_count'),
                    'amount' => round((float) $r->sum('total_amount'), 2),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r49',
                'name'            => 'Expenses by Project',
                'category'        => 'Purchases and Expenses',
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_projects' => $rows->count(),
                'total_expenses' => (int) $rows->sum('expense_count'),
                'total_amount'   => $totalAmount,
            ],
            'comparison' => $comparison,
            'rows'       => $rows,
        ]);
    }

    public function exportExpensesByProject(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectExpensesByProject($request, $dateFrom, $dateTo)
            ->sortByDesc('total_amount')
            ->values();

        $columnDefs = [
            'project_name'        => ['Project Name', fn ($r) => $r['project_name']],
            'customer_name'       => ['Customer Name', fn ($r) => $r['customer_name']],
            'expense_count'       => ['Expense Count', fn ($r) => $r['expense_count']],
            'billable_amount'     => ['Billable Amount', fn ($r) => number_format((float) $r['billable_amount'], 2, '.', '')],
            'non_billable_amount' => ['Non-Billable Amount', fn ($r) => number_format((float) $r['non_billable_amount'], 2, '.', '')],
            'total_amount'        => ['Total Amount', fn ($r) => number_format((float) $r['total_amount'], 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'expenses_by_project_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function collectExpensesByProject(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $query = $this->buildExpenseQuery($request, $dateFrom, $dateTo)
            ->whereNotNull('project')
            ->where('project', '!=', '');

        if ($request->filled('project') && strtolower($request->project) !== 'all') {
            $query->where('project', $request->project);
        }

        return $query->get()
            ->groupBy(fn (AccountsExpense $e) => trim((string) $e->project))
            ->map(function ($group, $projectName) {
                $customerNames = $group->pluck('customer_name')->filter()->unique()->implode(', ');
                return [
                    'project_name'        => $projectName,
                    'customer_name'       => $customerNames ?: '—',
                    'expense_count'       => $group->count(),
                    'billable_amount'     => round((float) $group->where('is_billable', true)->sum('amount'), 2),
                    'non_billable_amount' => round((float) $group->where('is_billable', false)->sum('amount'), 2),
                    'total_amount'        => round((float) $group->sum('amount'), 2),
                ];
            })
            ->values();
    }

    /* =====================================================================
     * 7. Expenses by Employee (r50)
     * ===================================================================== */

    public function expensesByEmployee(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'employee_id'     => 'nullable|integer',
            'status'          => 'nullable|string|max:50',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:employee_name,expense_count,billable_amount,non_billable_amount,total_amount',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $rows = $this->collectExpensesByEmployee($request, $dateFrom, $dateTo);

        $sortBy = $request->input('sort_by', 'total_amount');
        $sortDir = $request->input('sort_dir', 'desc');
        $rows = $sortDir === 'asc'
            ? $rows->sortBy($sortBy)->values()
            : $rows->sortByDesc($sortBy)->values();

        $totalAmount = round((float) $rows->sum('total_amount'), 2);
        $comparison = $this->buildComparison(
            $request,
            $compareWith,
            $comparePeriods,
            $dateFrom,
            $dateTo,
            (int) $rows->sum('expense_count'),
            $totalAmount,
            function (string $from, string $to) use ($request) {
                $r = $this->collectExpensesByEmployee($request, $from, $to);
                return [
                    'count'  => (int) $r->sum('expense_count'),
                    'amount' => round((float) $r->sum('total_amount'), 2),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r50',
                'name'            => 'Expenses by Employee',
                'category'        => 'Purchases and Expenses',
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_employees' => $rows->count(),
                'total_expenses'  => (int) $rows->sum('expense_count'),
                'total_amount'    => $totalAmount,
            ],
            'comparison' => $comparison,
            'rows'       => $rows,
        ]);
    }

    public function exportExpensesByEmployee(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectExpensesByEmployee($request, $dateFrom, $dateTo)
            ->sortByDesc('total_amount')
            ->values();

        $columnDefs = [
            'employee_name'       => ['Employee Name', fn ($r) => $r['employee_name']],
            'expense_count'       => ['Expense Count', fn ($r) => $r['expense_count']],
            'billable_amount'     => ['Billable Amount', fn ($r) => number_format((float) $r['billable_amount'], 2, '.', '')],
            'non_billable_amount' => ['Non-Billable Amount', fn ($r) => number_format((float) $r['non_billable_amount'], 2, '.', '')],
            'total_amount'        => ['Total Amount', fn ($r) => number_format((float) $r['total_amount'], 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'expenses_by_employee_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function collectExpensesByEmployee(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $query = $this->buildExpenseQuery($request, $dateFrom, $dateTo)
            ->where(function ($q) {
                $q->whereNotNull('employee_id')
                    ->orWhere(fn ($s) => $s->whereNotNull('employee_name')->where('employee_name', '!=', ''));
            });

        return $query->get()
            ->groupBy(fn (AccountsExpense $e) => ($e->employee_id ?? 'name') . '|' . ($e->employee_name ?? '—'))
            ->map(function ($group) {
                $first = $group->first();
                return [
                    'employee_id'         => $first->employee_id,
                    'employee_name'       => $first->employee_name ?: ('Employee #' . $first->employee_id),
                    'expense_count'       => $group->count(),
                    'billable_amount'     => round((float) $group->where('is_billable', true)->sum('amount'), 2),
                    'non_billable_amount' => round((float) $group->where('is_billable', false)->sum('amount'), 2),
                    'total_amount'        => round((float) $group->sum('amount'), 2),
                ];
            })
            ->values();
    }

    /* =====================================================================
     * 8. Billable Expense Details (r51)
     * ===================================================================== */

    public function billableExpenseDetails(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'customer_id'     => 'nullable|integer',
            'vendor_id'       => 'nullable|integer',
            'status'          => 'nullable|string|max:50',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:expense_date,customer_name,vendor_name,expense_account,amount',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $rows = $this->collectBillableExpenses($request, $dateFrom, $dateTo);

        $sortBy = $request->input('sort_by', 'expense_date');
        $sortDir = $request->input('sort_dir', 'desc');
        $rows = $sortDir === 'asc'
            ? $rows->sortBy($sortBy)->values()
            : $rows->sortByDesc($sortBy)->values();

        $totalAmount = round((float) $rows->sum('amount'), 2);
        $comparison = $this->buildComparison(
            $request,
            $compareWith,
            $comparePeriods,
            $dateFrom,
            $dateTo,
            $rows->count(),
            $totalAmount,
            function (string $from, string $to) use ($request) {
                $r = $this->collectBillableExpenses($request, $from, $to);
                return [
                    'count'  => $r->count(),
                    'amount' => round((float) $r->sum('amount'), 2),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r51',
                'name'            => 'Billable Expense Details',
                'category'        => 'Purchases and Expenses',
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_billable_expenses' => $rows->count(),
                'total_amount'            => $totalAmount,
            ],
            'comparison' => $comparison,
            'rows'       => $rows,
        ]);
    }

    public function exportBillableExpenseDetails(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectBillableExpenses($request, $dateFrom, $dateTo)
            ->sortByDesc('expense_date')
            ->values();

        $columnDefs = [
            'status'          => ['Status', fn ($r) => $r['status']],
            'expense_date'    => ['Date', fn ($r) => $r['expense_date']],
            'source_type'     => ['Transaction Type', fn ($r) => $r['source_type']],
            'transaction_ref' => ['Transaction #', fn ($r) => $r['invoice_number']],
            'customer_name'   => ['Customer Name', fn ($r) => $r['customer_name']],
            'vendor_name'     => ['Vendor Name', fn ($r) => $r['vendor_name']],
            'expense_account' => ['Expense Account', fn ($r) => $r['expense_account']],
            'project'         => ['Project', fn ($r) => $r['project']],
            'amount'          => ['Amount', fn ($r) => number_format((float) $r['amount'], 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'billable_expense_details_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function collectBillableExpenses(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $companyId = auth('api')->user()?->company_id;
        $statusFilter = $request->filled('status') ? strtolower(trim((string) $request->status)) : 'all';
        $search = $request->filled('search') ? trim((string) $request->search) : '';
        $rows = collect();

        // 1. Billable Expenses (accounts_expenses where is_billable = true)
        $expRows = $this->buildExpenseQuery($request, $dateFrom, $dateTo)
            ->where('is_billable', true)
            ->get();

        foreach ($expRows as $e) {
            $rows->push([
                'id'              => 'exp_' . $e->id,
                'source_type'     => 'Expense',
                'status'          => ucwords(str_replace(['_', '-'], ' ', (string) ($e->status ?: 'unbilled'))),
                'expense_date'    => $e->expense_date?->toDateString(),
                'invoice_number'  => $e->invoice_number ?? '',
                'customer_id'     => $e->customer_id,
                'customer_name'   => $e->customer_name ?? '—',
                'vendor_id'       => $e->vendor_id,
                'vendor_name'     => $e->vendor_name ?? '—',
                'expense_account' => $e->expense_account ?? '—',
                'project'         => $e->project ?? '',
                'currency'        => $e->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId),
                'amount'          => round((float) $e->amount, 2),
                'notes'           => $e->notes ?? '',
            ]);
        }

        // 2. Customer-tagged Bill Items (accounts_bill_items with customer_id or customer)
        if (in_array($statusFilter, ['all', 'unbilled', 'billable'], true)) {
            $biQuery = AccountsBillItem::query()
                ->join('accounts_bills as b', 'b.id', '=', 'accounts_bill_items.bill_id')
                ->whereNull('b.deleted_at')
                ->whereNotIn('b.status', ['draft', 'void', 'Draft', 'Void'])
                ->where(function ($q) {
                    $q->whereNotNull('accounts_bill_items.customer_id')
                        ->orWhere(fn ($s) => $s->whereNotNull('accounts_bill_items.customer')->where('accounts_bill_items.customer', '!=', ''));
                });

            if ($companyId) {
                $biQuery->where(fn ($q) => $q->where('b.company_id', $companyId)->orWhereNull('b.company_id'));
            }
            if ($dateFrom) {
                $biQuery->whereDate('b.bill_date', '>=', $dateFrom);
            }
            if ($dateTo) {
                $biQuery->whereDate('b.bill_date', '<=', $dateTo);
            }
            if ($request->filled('customer_id')) {
                $biQuery->where('accounts_bill_items.customer_id', (int) $request->customer_id);
            }
            if ($request->filled('vendor_id')) {
                $biQuery->where('b.vendor_id', (int) $request->vendor_id);
            }
            if ($search !== '') {
                $biQuery->where(function ($q) use ($search) {
                    $q->where('b.bill_number', 'like', "%{$search}%")
                        ->orWhere('b.vendor_name', 'like', "%{$search}%")
                        ->orWhere('accounts_bill_items.customer', 'like', "%{$search}%")
                        ->orWhere('accounts_bill_items.name', 'like', "%{$search}%");
                });
            }

            foreach ($biQuery->select([
                'accounts_bill_items.id',
                'accounts_bill_items.customer_id',
                'accounts_bill_items.customer as customer_name',
                'accounts_bill_items.account',
                'accounts_bill_items.name as item_name',
                'accounts_bill_items.amount',
                'accounts_bill_items.tax_amount',
                'accounts_bill_items.currency',
                'b.bill_date',
                'b.bill_number',
                'b.vendor_id',
                'b.vendor_name',
            ])->get() as $it) {
                $rows->push([
                    'id'              => 'bill_item_' . $it->id,
                    'source_type'     => 'Bill',
                    'status'          => 'Unbilled',
                    'expense_date'    => is_string($it->bill_date) ? substr($it->bill_date, 0, 10) : $it->bill_date?->toDateString(),
                    'invoice_number'  => $it->bill_number ?? '',
                    'customer_id'     => $it->customer_id,
                    'customer_name'   => $it->customer_name ?? '—',
                    'vendor_id'       => $it->vendor_id,
                    'vendor_name'     => $it->vendor_name ?? '—',
                    'expense_account' => $it->account ?: ($it->item_name ?? '—'),
                    'project'         => '',
                    'currency'        => $it->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId),
                    'amount'          => round((float) $it->amount + (float) $it->tax_amount, 2),
                    'notes'           => $it->item_name ?? '',
                ]);
            }
        }

        return $rows->values();
    }

    /* =====================================================================
     * Shared Expense Query, Date Window, Comparison & CSV Export Helpers
     * ===================================================================== */

    private function buildExpenseQuery(Request $request, ?string $dateFrom, ?string $dateTo, bool $applySearch = true)
    {
        $companyId = auth('api')->user()?->company_id;
        $query = AccountsExpense::query();

        if ($companyId) {
            $query->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
        }
        if ($dateFrom) {
            $query->whereDate('expense_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('expense_date', '<=', $dateTo);
        }
        if ($request->filled('vendor_id')) {
            $query->where('vendor_id', (int) $request->vendor_id);
        }
        if ($request->filled('customer_id')) {
            $query->where('customer_id', (int) $request->customer_id);
        }
        if ($request->filled('employee_id')) {
            $query->where('employee_id', (int) $request->employee_id);
        }
        if ($request->filled('expense_account') && strtolower($request->expense_account) !== 'all') {
            $query->where('expense_account', $request->expense_account);
        }
        if ($request->filled('is_billable')) {
            $query->where('is_billable', filter_var($request->input('is_billable'), FILTER_VALIDATE_BOOLEAN));
        }
        if ($request->filled('status') && strtolower($request->status) !== 'all') {
            $st = strtolower(trim((string) $request->status));
            if ($st === 'billable') {
                $query->where('is_billable', true);
            } elseif ($st === 'non-billable') {
                $query->where('is_billable', false);
            } else {
                $query->whereRaw('LOWER(status) = ?', [$st]);
            }
        } else {
            $query->whereNotIn('status', ['void', 'Void']);
        }
        if ($applySearch && $request->filled('search')) {
            $s = trim((string) $request->search);
            $query->where(function ($q) use ($s) {
                $q->where('expense_account', 'like', "%{$s}%")
                    ->orWhere('vendor_name', 'like', "%{$s}%")
                    ->orWhere('customer_name', 'like', "%{$s}%")
                    ->orWhere('employee_name', 'like', "%{$s}%")
                    ->orWhere('project', 'like', "%{$s}%")
                    ->orWhere('invoice_number', 'like', "%{$s}%")
                    ->orWhere('notes', 'like', "%{$s}%");
            });
        }

        return $query;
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
