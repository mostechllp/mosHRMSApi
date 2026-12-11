<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Http\Controllers\Api\ApiController;
use App\Models\AccountsBill;
use App\Models\AccountsBulkUpdateLog;
use App\Models\AccountsExpense;
use App\Models\AccountsInvoice;
use App\Models\AccountsManualJournal;
use App\Models\AccountsRecurringBill;
use App\Models\AccountsRecurringExpense;
use App\Models\AccountsRecurringInvoice;
use App\Models\AccountsTransactionLock;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AutomationReportApiController extends ApiController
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
     * Dropdown filter options shared across Automation reports.
     */
    public function formOptions(): JsonResponse
    {
        return $this->success([
            'date_ranges' => self::DATE_RANGES,
            'modules'     => [
                'all',
                'Recurring Invoices',
                'Recurring Bills',
                'Recurring Expenses',
                'Manual Journals',
                'Bulk Update',
                'Transaction Locking',
            ],
            'statuses'    => ['all', 'active', 'stopped', 'expired', 'pending', 'overdue', 'completed', 'executed'],
        ]);
    }

    /* =====================================================================
     * 1. Scheduled Date Based Workflow Rules (r80)
     * ===================================================================== */

    public function scheduledDateWorkflowRules(Request $request): JsonResponse
    {
        $request->validate([
            'date_range' => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'  => 'nullable|date',
            'date_to'    => 'nullable|date|after_or_equal:date_from',
            'module'     => 'nullable|string|max:80',
            'status'     => 'nullable|string|max:50',
            'search'     => 'nullable|string|max:150',
            'sort_by'    => 'nullable|in:rule_name,module,next_run_date,last_run_at,amount,status',
            'sort_dir'   => 'nullable|in:asc,desc',
        ]);

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectDateBasedRules($request, $dateFrom, $dateTo);

        $sortBy = $request->input('sort_by', 'next_run_date');
        $sortDir = $request->input('sort_dir', 'asc');
        $rows = $sortDir === 'asc'
            ? $rows->sortBy($sortBy)->values()
            : $rows->sortByDesc($sortBy)->values();

        $byModule = $rows->groupBy('module')->map(fn ($g, $mod) => [
            'module' => $mod,
            'count'  => $g->count(),
            'amount' => round((float) $g->sum('amount'), 2),
        ])->values();

        return $this->success([
            'report' => [
                'id'         => 'r80',
                'name'       => 'Scheduled Date Based Workflow Rules',
                'category'   => 'Automation',
                'date_range' => $request->input('date_range', 'all'),
                'date_from'  => $dateFrom,
                'date_to'    => $dateTo,
            ],
            'summary' => [
                'total_rules'  => $rows->count(),
                'active_rules' => $rows->filter(fn ($r) => strtolower($r['status']) === 'active')->count(),
                'total_amount' => round((float) $rows->sum('amount'), 2),
                'by_module'    => $byModule,
            ],
            'rows' => $rows,
        ]);
    }

    public function exportScheduledDateWorkflowRules(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectDateBasedRules($request, $dateFrom, $dateTo)->sortBy('next_run_date')->values();

        $columnDefs = [
            'rule_name'          => ['Rule / Profile Name', fn ($r) => $r['rule_name']],
            'module'             => ['Module', fn ($r) => $r['module']],
            'trigger_type'       => ['Trigger Type', fn ($r) => $r['trigger_type']],
            'schedule_frequency' => ['Schedule Frequency', fn ($r) => $r['schedule_frequency']],
            'party_name'         => ['Customer / Vendor', fn ($r) => $r['party_name']],
            'start_date'         => ['Start Date', fn ($r) => $r['start_date']],
            'next_run_date'      => ['Next Trigger Date', fn ($r) => $r['next_run_date']],
            'last_run_at'        => ['Last Executed', fn ($r) => $r['last_run_at']],
            'amount'             => ['Amount', fn ($r) => number_format((float) $r['amount'], 2, '.', '')],
            'status'             => ['Status', fn ($r) => $r['status']],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'scheduled_date_workflow_rules_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function collectDateBasedRules(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $companyId = auth('api')->user()?->company_id;
        $moduleFilter = strtolower(trim((string) $request->input('module', 'all')));
        $statusFilter = strtolower(trim((string) $request->input('status', 'all')));
        $search = strtolower(trim((string) $request->input('search', '')));
        $rows = collect();

        // 0. Custom workflow_rules table if present
        if (Schema::hasTable('accounts_workflow_rules')) {
            $wrQuery = DB::table('accounts_workflow_rules')
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->where('rule_type', 'date_based');
            foreach ($wrQuery->get() as $wr) {
                $rows->push([
                    'id'                 => 'wf_rule_' . $wr->id,
                    'rule_name'          => $wr->name ?? ('Rule #' . $wr->id),
                    'module'             => $wr->module ?? 'Workflow',
                    'trigger_type'       => 'Date Based',
                    'schedule_frequency' => $wr->frequency ?? 'Scheduled',
                    'party_name'         => '—',
                    'start_date'         => $wr->start_date ?? '',
                    'next_run_date'      => $wr->next_run_date ?? '',
                    'last_run_at'        => $wr->last_run_at ?? '',
                    'amount'             => 0.0,
                    'status'             => ucfirst((string) ($wr->status ?? 'active')),
                ]);
            }
        }

        // 1. Recurring Invoices (accounts_recurring_invoices)
        if ($moduleFilter === 'all' || $moduleFilter === 'recurring invoices') {
            $riQuery = AccountsRecurringInvoice::query()
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->when($dateFrom, fn ($q) => $q->whereDate('next_invoice_date', '>=', $dateFrom))
                ->when($dateTo, fn ($q) => $q->whereDate('next_invoice_date', '<=', $dateTo));

            foreach ($riQuery->get() as $ri) {
                $rows->push([
                    'id'                 => 'ri_rule_' . $ri->id,
                    'rule_name'          => $ri->profile_name ?: ("Recurring Invoice #{$ri->id}"),
                    'module'             => 'Recurring Invoices',
                    'trigger_type'       => 'Date Based',
                    'schedule_frequency' => ucwords(str_replace('_', ' ', (string) ($ri->repeat_every ?: 'monthly'))),
                    'party_name'         => $ri->customer_name ?? '—',
                    'start_date'         => $ri->start_date?->toDateString() ?? '',
                    'next_run_date'      => $ri->next_invoice_date?->toDateString() ?? '',
                    'last_run_at'        => $ri->last_generated_at?->toDateTimeString() ?? '',
                    'amount'             => round((float) $ri->total, 2),
                    'status'             => ucfirst((string) ($ri->status ?: 'active')),
                ]);
            }
        }

        // 2. Recurring Bills (accounts_recurring_bills)
        if ($moduleFilter === 'all' || $moduleFilter === 'recurring bills') {
            $rbQuery = AccountsRecurringBill::query()
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->when($dateFrom, fn ($q) => $q->whereDate('next_bill_date', '>=', $dateFrom))
                ->when($dateTo, fn ($q) => $q->whereDate('next_bill_date', '<=', $dateTo));

            foreach ($rbQuery->get() as $rb) {
                $rows->push([
                    'id'                 => 'rb_rule_' . $rb->id,
                    'rule_name'          => $rb->profile_name ?: ("Recurring Bill #{$rb->id}"),
                    'module'             => 'Recurring Bills',
                    'trigger_type'       => 'Date Based',
                    'schedule_frequency' => ucwords(str_replace('_', ' ', (string) ($rb->repeat_every ?: 'monthly'))),
                    'party_name'         => $rb->vendor_name ?? '—',
                    'start_date'         => $rb->start_date?->toDateString() ?? '',
                    'next_run_date'      => $rb->next_bill_date?->toDateString() ?? '',
                    'last_run_at'        => $rb->last_generated_at?->toDateTimeString() ?? '',
                    'amount'             => round((float) $rb->total, 2),
                    'status'             => ucfirst((string) ($rb->status ?: 'active')),
                ]);
            }
        }

        // 3. Recurring Expenses (accounts_recurring_expenses)
        if ($moduleFilter === 'all' || $moduleFilter === 'recurring expenses') {
            $reQuery = AccountsRecurringExpense::query()
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->when($dateFrom, fn ($q) => $q->whereDate('next_expense_date', '>=', $dateFrom))
                ->when($dateTo, fn ($q) => $q->whereDate('next_expense_date', '<=', $dateTo));

            foreach ($reQuery->get() as $re) {
                $rows->push([
                    'id'                 => 're_rule_' . $re->id,
                    'rule_name'          => $re->profile_name ?: ("Recurring Expense #{$re->id}"),
                    'module'             => 'Recurring Expenses',
                    'trigger_type'       => 'Date Based',
                    'schedule_frequency' => ucwords(str_replace('_', ' ', (string) ($re->repeat_every ?: 'monthly'))),
                    'party_name'         => $re->vendor_name ?: ($re->customer_name ?? '—'),
                    'start_date'         => $re->start_date?->toDateString() ?? '',
                    'next_run_date'      => $re->next_expense_date?->toDateString() ?? '',
                    'last_run_at'        => $re->last_generated_at?->toDateTimeString() ?? '',
                    'amount'             => round((float) $re->amount, 2),
                    'status'             => ucfirst((string) ($re->status ?: 'active')),
                ]);
            }
        }

        // 4. Auto-Reversing Manual Journals (reverse_date set)
        if ($moduleFilter === 'all' || $moduleFilter === 'manual journals') {
            $mjQuery = AccountsManualJournal::query()
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->whereNotNull('reverse_date')
                ->when($dateFrom, fn ($q) => $q->whereDate('reverse_date', '>=', $dateFrom))
                ->when($dateTo, fn ($q) => $q->whereDate('reverse_date', '<=', $dateTo));

            foreach ($mjQuery->get() as $mj) {
                $rows->push([
                    'id'                 => 'mj_rev_rule_' . $mj->id,
                    'rule_name'          => "Auto-Reverse {$mj->journal_number}",
                    'module'             => 'Manual Journals',
                    'trigger_type'       => 'Date Based',
                    'schedule_frequency' => 'One-Time Reversal',
                    'party_name'         => 'Internal Ledger',
                    'start_date'         => $mj->journal_date?->toDateString() ?? '',
                    'next_run_date'      => $mj->reverse_date?->toDateString() ?? '',
                    'last_run_at'        => $mj->reverse_journal_id ? ($mj->updated_at?->toDateTimeString() ?? '') : '',
                    'amount'             => round((float) ($mj->base_total ?: $mj->total), 2),
                    'status'             => $mj->reverse_journal_id ? 'Completed' : 'Active',
                ]);
            }
        }

        return $this->filterAutomationRows($rows, $statusFilter, $search);
    }

    /* =====================================================================
     * 2. Scheduled Time Based Workflow Actions (r81)
     * ===================================================================== */

    public function scheduledTimeWorkflowActions(Request $request): JsonResponse
    {
        $request->validate([
            'date_range' => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'  => 'nullable|date',
            'date_to'    => 'nullable|date|after_or_equal:date_from',
            'module'     => 'nullable|string|max:80',
            'status'     => 'nullable|string|max:50',
            'search'     => 'nullable|string|max:150',
            'sort_by'    => 'nullable|in:scheduled_date,action_name,module,party_name,amount,status',
            'sort_dir'   => 'nullable|in:asc,desc',
        ]);

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectTimeBasedActions($request, $dateFrom, $dateTo);

        $sortBy = $request->input('sort_by', 'scheduled_date');
        $sortDir = $request->input('sort_dir', 'asc');
        $rows = $sortDir === 'asc'
            ? $rows->sortBy($sortBy)->values()
            : $rows->sortByDesc($sortBy)->values();

        return $this->success([
            'report' => [
                'id'         => 'r81',
                'name'       => 'Scheduled Time Based Workflow Actions',
                'category'   => 'Automation',
                'date_range' => $request->input('date_range', 'all'),
                'date_from'  => $dateFrom,
                'date_to'    => $dateTo,
            ],
            'summary' => [
                'total_actions'   => $rows->count(),
                'pending_actions' => $rows->filter(fn ($r) => in_array(strtolower($r['status']), ['pending', 'scheduled', 'active'], true))->count(),
                'overdue_actions' => $rows->filter(fn ($r) => strtolower($r['status']) === 'overdue')->count(),
                'total_amount'    => round((float) $rows->sum('amount'), 2),
            ],
            'rows' => $rows,
        ]);
    }

    public function exportScheduledTimeWorkflowActions(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectTimeBasedActions($request, $dateFrom, $dateTo)->sortBy('scheduled_date')->values();

        $columnDefs = [
            'scheduled_date' => ['Scheduled Date', fn ($r) => $r['scheduled_date']],
            'action_name'    => ['Action Name', fn ($r) => $r['action_name']],
            'action_type'    => ['Action Type', fn ($r) => $r['action_type']],
            'module'         => ['Module', fn ($r) => $r['module']],
            'entity_ref'     => ['Entity / Profile', fn ($r) => $r['entity_ref']],
            'party_name'     => ['Customer / Vendor', fn ($r) => $r['party_name']],
            'amount'         => ['Amount', fn ($r) => number_format((float) $r['amount'], 2, '.', '')],
            'status'         => ['Status', fn ($r) => $r['status']],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'scheduled_time_workflow_actions_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function collectTimeBasedActions(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $companyId = auth('api')->user()?->company_id;
        $today = Carbon::today()->toDateString();
        $moduleFilter = strtolower(trim((string) $request->input('module', 'all')));
        $statusFilter = strtolower(trim((string) $request->input('status', 'all')));
        $search = strtolower(trim((string) $request->input('search', '')));
        $rows = collect();

        if (Schema::hasTable('accounts_workflow_actions')) {
            $waQuery = DB::table('accounts_workflow_actions')
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->when($dateFrom, fn ($q) => $q->whereDate('scheduled_at', '>=', $dateFrom))
                ->when($dateTo, fn ($q) => $q->whereDate('scheduled_at', '<=', $dateTo));
            foreach ($waQuery->get() as $wa) {
                $rows->push([
                    'id'             => 'wf_act_' . $wa->id,
                    'scheduled_date' => $wa->scheduled_at ?? '',
                    'action_name'    => $wa->action_name ?? 'Workflow Action',
                    'action_type'    => $wa->action_type ?? 'Scheduled Action',
                    'module'         => $wa->module ?? 'Workflow',
                    'entity_ref'     => $wa->entity_ref ?? '',
                    'party_name'     => '—',
                    'amount'         => 0.0,
                    'status'         => ucfirst((string) ($wa->status ?? 'pending')),
                ]);
            }
        }

        // 1. Scheduled Next Recurring Invoice Actions
        if ($moduleFilter === 'all' || $moduleFilter === 'recurring invoices') {
            $riQuery = AccountsRecurringInvoice::query()
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->whereNotNull('next_invoice_date')
                ->whereRaw('LOWER(COALESCE(status, "active")) = ?', ['active'])
                ->when($dateFrom, fn ($q) => $q->whereDate('next_invoice_date', '>=', $dateFrom))
                ->when($dateTo, fn ($q) => $q->whereDate('next_invoice_date', '<=', $dateTo));

            foreach ($riQuery->get() as $ri) {
                $nextDate = $ri->next_invoice_date?->toDateString() ?? '';
                $rows->push([
                    'id'             => 'act_ri_' . $ri->id,
                    'scheduled_date' => $nextDate,
                    'action_name'    => 'Generate Recurring Invoice',
                    'action_type'    => 'Create Invoice',
                    'module'         => 'Recurring Invoices',
                    'entity_ref'     => $ri->profile_name ?: ("RI-#{$ri->id}"),
                    'party_name'     => $ri->customer_name ?? '—',
                    'amount'         => round((float) $ri->total, 2),
                    'status'         => ($nextDate !== '' && $nextDate < $today) ? 'Overdue' : 'Pending',
                ]);
            }
        }

        // 2. Scheduled Next Recurring Bill Actions
        if ($moduleFilter === 'all' || $moduleFilter === 'recurring bills') {
            $rbQuery = AccountsRecurringBill::query()
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->whereNotNull('next_bill_date')
                ->whereRaw('LOWER(COALESCE(status, "active")) = ?', ['active'])
                ->when($dateFrom, fn ($q) => $q->whereDate('next_bill_date', '>=', $dateFrom))
                ->when($dateTo, fn ($q) => $q->whereDate('next_bill_date', '<=', $dateTo));

            foreach ($rbQuery->get() as $rb) {
                $nextDate = $rb->next_bill_date?->toDateString() ?? '';
                $rows->push([
                    'id'             => 'act_rb_' . $rb->id,
                    'scheduled_date' => $nextDate,
                    'action_name'    => 'Generate Recurring Bill',
                    'action_type'    => 'Create Bill',
                    'module'         => 'Recurring Bills',
                    'entity_ref'     => $rb->profile_name ?: ("RB-#{$rb->id}"),
                    'party_name'     => $rb->vendor_name ?? '—',
                    'amount'         => round((float) $rb->total, 2),
                    'status'         => ($nextDate !== '' && $nextDate < $today) ? 'Overdue' : 'Pending',
                ]);
            }
        }

        // 3. Scheduled Next Recurring Expense Actions
        if ($moduleFilter === 'all' || $moduleFilter === 'recurring expenses') {
            $reQuery = AccountsRecurringExpense::query()
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->whereNotNull('next_expense_date')
                ->whereRaw('LOWER(COALESCE(status, "active")) = ?', ['active'])
                ->when($dateFrom, fn ($q) => $q->whereDate('next_expense_date', '>=', $dateFrom))
                ->when($dateTo, fn ($q) => $q->whereDate('next_expense_date', '<=', $dateTo));

            foreach ($reQuery->get() as $re) {
                $nextDate = $re->next_expense_date?->toDateString() ?? '';
                $rows->push([
                    'id'             => 'act_re_' . $re->id,
                    'scheduled_date' => $nextDate,
                    'action_name'    => 'Generate Recurring Expense',
                    'action_type'    => 'Create Expense',
                    'module'         => 'Recurring Expenses',
                    'entity_ref'     => $re->profile_name ?: ("RE-#{$re->id}"),
                    'party_name'     => $re->vendor_name ?: ($re->customer_name ?? '—'),
                    'amount'         => round((float) $re->amount, 2),
                    'status'         => ($nextDate !== '' && $nextDate < $today) ? 'Overdue' : 'Pending',
                ]);
            }
        }

        // 4. Pending Auto-Reversing Journal Actions
        if ($moduleFilter === 'all' || $moduleFilter === 'manual journals') {
            $mjQuery = AccountsManualJournal::query()
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->whereNotNull('reverse_date')
                ->whereNull('reverse_journal_id')
                ->when($dateFrom, fn ($q) => $q->whereDate('reverse_date', '>=', $dateFrom))
                ->when($dateTo, fn ($q) => $q->whereDate('reverse_date', '<=', $dateTo));

            foreach ($mjQuery->get() as $mj) {
                $revDate = $mj->reverse_date?->toDateString() ?? '';
                $rows->push([
                    'id'             => 'act_mj_' . $mj->id,
                    'scheduled_date' => $revDate,
                    'action_name'    => 'Post Reversing Manual Journal',
                    'action_type'    => 'Reverse Journal',
                    'module'         => 'Manual Journals',
                    'entity_ref'     => $mj->journal_number,
                    'party_name'     => 'Internal Ledger',
                    'amount'         => round((float) ($mj->base_total ?: $mj->total), 2),
                    'status'         => ($revDate !== '' && $revDate < $today) ? 'Overdue' : 'Pending',
                ]);
            }
        }

        // 5. Scheduled Partial Lock Re-Lock Actions
        if ($moduleFilter === 'all' || $moduleFilter === 'transaction locking') {
            $tlQuery = AccountsTransactionLock::query()
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->where('is_locked', true)
                ->whereNotNull('partial_unlock_to')
                ->when($dateFrom, fn ($q) => $q->whereDate('partial_unlock_to', '>=', $dateFrom))
                ->when($dateTo, fn ($q) => $q->whereDate('partial_unlock_to', '<=', $dateTo));

            foreach ($tlQuery->get() as $tl) {
                $endDate = $tl->partial_unlock_to?->toDateString() ?? '';
                $rows->push([
                    'id'             => 'act_tl_' . $tl->id,
                    'scheduled_date' => $endDate,
                    'action_name'    => 'Expire Partial Unlock Window',
                    'action_type'    => 'Re-Lock Module',
                    'module'         => 'Transaction Locking',
                    'entity_ref'     => ucfirst((string) $tl->module),
                    'party_name'     => 'Security Control',
                    'amount'         => 0.0,
                    'status'         => ($endDate !== '' && $endDate < $today) ? 'Expired' : 'Scheduled',
                ]);
            }
        }

        return $this->filterAutomationRows($rows, $statusFilter, $search);
    }

    /* =====================================================================
     * 3. Workflow Execution Logs (r82)
     * ===================================================================== */

    public function workflowExecutionLogs(Request $request): JsonResponse
    {
        $request->validate([
            'date_range' => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'  => 'nullable|date',
            'date_to'    => 'nullable|date|after_or_equal:date_from',
            'module'     => 'nullable|string|max:80',
            'status'     => 'nullable|string|max:50',
            'search'     => 'nullable|string|max:150',
            'sort_by'    => 'nullable|in:executed_at,workflow_name,module,generated_document,amount,status',
            'sort_dir'   => 'nullable|in:asc,desc',
        ]);

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectExecutionLogs($request, $dateFrom, $dateTo);

        $sortBy = $request->input('sort_by', 'executed_at');
        $sortDir = $request->input('sort_dir', 'desc');
        $rows = $sortDir === 'asc'
            ? $rows->sortBy($sortBy)->values()
            : $rows->sortByDesc($sortBy)->values();

        $byModule = $rows->groupBy('module')->map(fn ($g, $mod) => [
            'module' => $mod,
            'count'  => $g->count(),
            'amount' => round((float) $g->sum('amount'), 2),
        ])->values();

        return $this->success([
            'report' => [
                'id'         => 'r82',
                'name'       => 'Workflow Execution Logs',
                'category'   => 'Automation',
                'date_range' => $request->input('date_range', 'all'),
                'date_from'  => $dateFrom,
                'date_to'    => $dateTo,
            ],
            'summary' => [
                'total_executions' => $rows->count(),
                'successful_runs'  => $rows->filter(fn ($r) => in_array(strtolower($r['status']), ['executed', 'completed', 'success'], true))->count(),
                'total_amount'     => round((float) $rows->sum('amount'), 2),
                'by_module'        => $byModule,
            ],
            'rows' => $rows,
        ]);
    }

    public function exportWorkflowExecutionLogs(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectExecutionLogs($request, $dateFrom, $dateTo)->sortByDesc('executed_at')->values();

        $columnDefs = [
            'executed_at'        => ['Executed At', fn ($r) => $r['executed_at']],
            'workflow_name'      => ['Workflow / Rule Name', fn ($r) => $r['workflow_name']],
            'module'             => ['Module', fn ($r) => $r['module']],
            'generated_document' => ['Generated / Affected Document', fn ($r) => $r['generated_document']],
            'party_name'         => ['Customer / Vendor', fn ($r) => $r['party_name']],
            'amount'             => ['Amount', fn ($r) => number_format((float) $r['amount'], 2, '.', '')],
            'executed_by'        => ['Triggered By', fn ($r) => $r['executed_by']],
            'status'             => ['Status', fn ($r) => $r['status']],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'workflow_execution_logs_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function collectExecutionLogs(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $companyId = auth('api')->user()?->company_id;
        $moduleFilter = strtolower(trim((string) $request->input('module', 'all')));
        $statusFilter = strtolower(trim((string) $request->input('status', 'all')));
        $search = strtolower(trim((string) $request->input('search', '')));
        $rows = collect();

        if (Schema::hasTable('accounts_workflow_execution_logs')) {
            $weQuery = DB::table('accounts_workflow_execution_logs')
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->when($dateFrom, fn ($q) => $q->whereDate('executed_at', '>=', $dateFrom))
                ->when($dateTo, fn ($q) => $q->whereDate('executed_at', '<=', $dateTo));
            foreach ($weQuery->get() as $we) {
                $rows->push([
                    'id'                 => 'wf_exec_' . $we->id,
                    'executed_at'        => $we->executed_at ?? '',
                    'workflow_name'      => $we->workflow_name ?? 'Workflow Execution',
                    'module'             => $we->module ?? 'Workflow',
                    'generated_document' => $we->entity_ref ?? '',
                    'party_name'         => '—',
                    'amount'             => 0.0,
                    'executed_by'        => 'Scheduler',
                    'status'             => ucfirst((string) ($we->status ?? 'executed')),
                ]);
            }
        }

        // 1. Invoices auto/manually generated from Recurring Invoices
        if ($moduleFilter === 'all' || $moduleFilter === 'recurring invoices') {
            $invQuery = AccountsInvoice::query()
                ->with(['recurringInvoice:id,profile_name', 'creator:id,username'])
                ->whereNotNull('recurring_invoice_id')
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->when($dateFrom, fn ($q) => $q->whereDate('created_at', '>=', $dateFrom))
                ->when($dateTo, fn ($q) => $q->whereDate('created_at', '<=', $dateTo));

            foreach ($invQuery->get() as $inv) {
                $rows->push([
                    'id'                 => 'exec_ri_' . $inv->id,
                    'executed_at'        => $inv->created_at?->toDateTimeString() ?? '',
                    'workflow_name'      => $inv->recurringInvoice?->profile_name ?: ("Recurring Invoice #{$inv->recurring_invoice_id}"),
                    'module'             => 'Recurring Invoices',
                    'generated_document' => $inv->invoice_number,
                    'party_name'         => $inv->customer_name ?? '—',
                    'amount'             => round((float) $inv->total, 2),
                    'executed_by'        => $inv->creator?->username ?: 'Automation',
                    'status'             => 'Executed',
                ]);
            }
        }

        // 2. Bills generated from Recurring Bills
        if ($moduleFilter === 'all' || $moduleFilter === 'recurring bills') {
            $billQuery = AccountsBill::query()
                ->with(['recurringBill:id,profile_name', 'creator:id,username'])
                ->whereNotNull('recurring_bill_id')
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->when($dateFrom, fn ($q) => $q->whereDate('created_at', '>=', $dateFrom))
                ->when($dateTo, fn ($q) => $q->whereDate('created_at', '<=', $dateTo));

            foreach ($billQuery->get() as $bill) {
                $rows->push([
                    'id'                 => 'exec_rb_' . $bill->id,
                    'executed_at'        => $bill->created_at?->toDateTimeString() ?? '',
                    'workflow_name'      => $bill->recurringBill?->profile_name ?: ("Recurring Bill #{$bill->recurring_bill_id}"),
                    'module'             => 'Recurring Bills',
                    'generated_document' => $bill->bill_number,
                    'party_name'         => $bill->vendor_name ?? '—',
                    'amount'             => round((float) $bill->total, 2),
                    'executed_by'        => $bill->creator?->username ?: 'Automation',
                    'status'             => 'Executed',
                ]);
            }
        }

        // 3. Expenses generated from Recurring Expenses
        if ($moduleFilter === 'all' || $moduleFilter === 'recurring expenses') {
            $expQuery = AccountsExpense::query()
                ->with(['recurringExpense:id,profile_name', 'creator:id,username'])
                ->whereNotNull('recurring_expense_id')
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->when($dateFrom, fn ($q) => $q->whereDate('created_at', '>=', $dateFrom))
                ->when($dateTo, fn ($q) => $q->whereDate('created_at', '<=', $dateTo));

            foreach ($expQuery->get() as $exp) {
                $rows->push([
                    'id'                 => 'exec_re_' . $exp->id,
                    'executed_at'        => $exp->created_at?->toDateTimeString() ?? '',
                    'workflow_name'      => $exp->recurringExpense?->profile_name ?: ("Recurring Expense #{$exp->recurring_expense_id}"),
                    'module'             => 'Recurring Expenses',
                    'generated_document' => $exp->expense_account ?? ('EXP-' . $exp->id),
                    'party_name'         => $exp->vendor_name ?: ($exp->customer_name ?? '—'),
                    'amount'             => round((float) $exp->amount, 2),
                    'executed_by'        => $exp->creator?->username ?: 'Automation',
                    'status'             => 'Executed',
                ]);
            }
        }

        // 4. Reversed Manual Journals executed from Auto-Reverse schedules
        if ($moduleFilter === 'all' || $moduleFilter === 'manual journals') {
            $mjQuery = AccountsManualJournal::query()
                ->with(['reversedFrom:id,journal_number', 'creator:id,username'])
                ->whereNotNull('reversed_from_id')
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->when($dateFrom, fn ($q) => $q->whereDate('created_at', '>=', $dateFrom))
                ->when($dateTo, fn ($q) => $q->whereDate('created_at', '<=', $dateTo));

            foreach ($mjQuery->get() as $mj) {
                $rows->push([
                    'id'                 => 'exec_mj_' . $mj->id,
                    'executed_at'        => $mj->created_at?->toDateTimeString() ?? '',
                    'workflow_name'      => 'Auto-Reverse ' . ($mj->reversedFrom?->journal_number ?: ("#{$mj->reversed_from_id}")),
                    'module'             => 'Manual Journals',
                    'generated_document' => $mj->journal_number,
                    'party_name'         => 'Internal Ledger',
                    'amount'             => round((float) ($mj->base_total ?: $mj->total), 2),
                    'executed_by'        => $mj->creator?->username ?: 'Automation',
                    'status'             => 'Executed',
                ]);
            }
        }

        // 5. Batch Bulk Update executions
        if ($moduleFilter === 'all' || $moduleFilter === 'bulk update') {
            $buQuery = AccountsBulkUpdateLog::query()
                ->with('actor:id,username')
                ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
                ->when($dateFrom, fn ($q) => $q->whereDate('created_at', '>=', $dateFrom))
                ->when($dateTo, fn ($q) => $q->whereDate('created_at', '<=', $dateTo));

            foreach ($buQuery->get() as $bu) {
                $rows->push([
                    'id'                 => 'exec_bu_' . $bu->id,
                    'executed_at'        => $bu->created_at?->toDateTimeString() ?? '',
                    'workflow_name'      => "Bulk Reclassify ({$bu->source_account_name} -> {$bu->destination_account_name})",
                    'module'             => 'Bulk Update',
                    'generated_document' => "{$bu->affected_count} transactions updated",
                    'party_name'         => $bu->destination_account_name ?? '—',
                    'amount'             => round((float) $bu->total_amount, 2),
                    'executed_by'        => $bu->actor?->username ?: 'System',
                    'status'             => ucfirst((string) ($bu->status ?: 'Executed')),
                ]);
            }
        }

        return $this->filterAutomationRows($rows, $statusFilter, $search);
    }

    /* =====================================================================
     * Shared Filters, Date Window & CSV Export Helpers
     * ===================================================================== */

    private function filterAutomationRows($rows, string $statusFilter, string $search)
    {
        return $rows->filter(function (array $row) use ($statusFilter, $search) {
            if ($statusFilter !== '' && $statusFilter !== 'all' && strtolower($row['status']) !== $statusFilter) {
                return false;
            }
            if ($search !== '') {
                $haystack = strtolower(implode(' ', array_map(
                    fn ($v) => is_scalar($v) ? (string) $v : '',
                    $row
                )));
                if (!str_contains($haystack, $search)) {
                    return false;
                }
            }
            return true;
        })->values();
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
