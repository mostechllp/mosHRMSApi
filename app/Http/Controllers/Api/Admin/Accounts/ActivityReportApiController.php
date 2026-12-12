<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Http\Controllers\Api\ApiController;
use App\Models\AccountsBill;
use App\Models\AccountsBudget;
use App\Models\AccountsBulkUpdateLog;
use App\Models\AccountsCreditNote;
use App\Models\AccountsCurrencyAdjustment;
use App\Models\AccountsCustomer;
use App\Models\AccountsExpense;
use App\Models\AccountsInvoice;
use App\Models\AccountsManualJournal;
use App\Models\AccountsManualJournalActivityLog;
use App\Models\AccountsPaymentMade;
use App\Models\AccountsPurchaseOrder;
use App\Models\AccountsQuote;
use App\Models\AccountsSalesOrder;
use App\Models\AccountsTransactionLockLog;
use App\Models\AccountsVendorCredit;
use App\Models\PaymentReceipt;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ActivityReportApiController extends ApiController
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
     * Dropdown filter options shared across Activity reports.
     */
    public function formOptions(): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $users = User::query()
            ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId), fn ($q) => $q->whereNull('company_id'))
            ->orderBy('username')
            ->get(['id', 'username', 'email'])
            ->map(fn (User $u) => [
                'id'    => $u->id,
                'name'  => $u->username ?: $u->email,
                'email' => $u->email,
            ])
            ->values();

        return $this->success([
            'date_ranges' => self::DATE_RANGES,
            'users'       => $users,
            'modules'     => [
                'all',
                'Invoices',
                'Quotes',
                'Purchase Orders',
                'Bills',
                'Payments Received',
                'Payments Made',
                'Expenses',
                'Credit Notes',
                'Vendor Credits',
                'Manual Journals',
                'Budgets',
                'Bulk Update',
                'Transaction Locking',
                'Currency Adjustments',
            ],
        ]);
    }

    /* =====================================================================
     * 1. System Mails (r74)
     * ===================================================================== */

    public function systemMails(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'module'          => 'nullable|string|max:80',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:sent_date,module,document_number,recipient_name,status',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $rows = $this->collectSystemMails($request, $dateFrom, $dateTo);

        $sortBy = $request->input('sort_by', 'sent_date');
        $sortDir = $request->input('sort_dir', 'desc');
        $rows = $sortDir === 'asc'
            ? $rows->sortBy($sortBy)->values()
            : $rows->sortByDesc($sortBy)->values();

        $byModule = $rows->groupBy('module')->map(fn ($g, $mod) => [
            'module' => $mod,
            'count'  => $g->count(),
        ])->values();

        $comparison = $this->buildComparison(
            $request,
            $compareWith,
            $comparePeriods,
            $dateFrom,
            $dateTo,
            $rows->count(),
            (float) $rows->count(),
            function (string $from, string $to) use ($request) {
                $r = $this->collectSystemMails($request, $from, $to);
                return ['count' => $r->count(), 'amount' => (float) $r->count()];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r74',
                'name'            => 'System Mails',
                'category'        => 'Activity',
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_mails' => $rows->count(),
                'by_module'   => $byModule,
            ],
            'comparison' => $comparison,
            'rows'       => $rows,
        ]);
    }

    public function exportSystemMails(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectSystemMails($request, $dateFrom, $dateTo)->sortByDesc('sent_date')->values();

        $columnDefs = [
            'sent_date'       => ['Sent At', fn ($r) => $r['sent_date']],
            'module'          => ['Module', fn ($r) => $r['module']],
            'document_number' => ['Document #', fn ($r) => $r['document_number']],
            'recipient_name'  => ['Recipient', fn ($r) => $r['recipient_name']],
            'recipient_email' => ['Email', fn ($r) => $r['recipient_email']],
            'subject'         => ['Subject', fn ($r) => $r['subject']],
            'status'          => ['Status', fn ($r) => $r['status']],
        ];

        return $this->streamCustomCsv($rows, $columnDefs, $request->input('columns'), 'system_mails_report_' . now()->format('Ymd_His') . '.csv');
    }

    private function collectSystemMails(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $companyId = auth('api')->user()?->company_id;
        $moduleFilter = strtolower(trim((string) $request->input('module', 'all')));
        $search = strtolower(trim((string) $request->input('search', '')));
        $rows = collect();

        // 1. Sent Invoices (accounts_invoices.sent_at)
        if ($moduleFilter === 'all' || $moduleFilter === 'invoices') {
            $invQuery = AccountsInvoice::query()->whereNotNull('sent_at');
            if ($companyId) {
                $invQuery->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
            }
            if ($dateFrom) {
                $invQuery->whereDate('sent_at', '>=', $dateFrom);
            }
            if ($dateTo) {
                $invQuery->whereDate('sent_at', '<=', $dateTo);
            }
            foreach ($invQuery->get() as $inv) {
                $rows->push([
                    'id'              => 'inv_mail_' . $inv->id,
                    'sent_date'       => $inv->sent_at?->toDateTimeString(),
                    'module'          => 'Invoices',
                    'document_number' => $inv->invoice_number,
                    'recipient_name'  => $inv->customer_name ?? '—',
                    'recipient_email' => $inv->customer_email ?? '',
                    'subject'         => $inv->subject ?: ("Invoice {$inv->invoice_number}"),
                    'status'          => 'Sent',
                ]);
            }
        }

        // 2. Sent Purchase Orders (accounts_purchase_orders.sent_at)
        if ($moduleFilter === 'all' || $moduleFilter === 'purchase orders') {
            $poQuery = AccountsPurchaseOrder::query()->whereNotNull('sent_at');
            if ($companyId) {
                $poQuery->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
            }
            if ($dateFrom) {
                $poQuery->whereDate('sent_at', '>=', $dateFrom);
            }
            if ($dateTo) {
                $poQuery->whereDate('sent_at', '<=', $dateTo);
            }
            foreach ($poQuery->get() as $po) {
                $rows->push([
                    'id'              => 'po_mail_' . $po->id,
                    'sent_date'       => $po->sent_at?->toDateTimeString(),
                    'module'          => 'Purchase Orders',
                    'document_number' => $po->po_number,
                    'recipient_name'  => $po->vendor_name ?? '—',
                    'recipient_email' => $po->vendor_email ?? '',
                    'subject'         => "Purchase Order {$po->po_number}",
                    'status'          => 'Sent',
                ]);
            }
        }

        // 3. Sent Quotes (accounts_quotes where status = 'sent')
        if ($moduleFilter === 'all' || $moduleFilter === 'quotes') {
            $qQuery = AccountsQuote::query()->with('customer:id,email')->where('status', 'sent');
            if ($companyId) {
                $qQuery->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
            }
            if ($dateFrom) {
                $qQuery->whereDate('updated_at', '>=', $dateFrom);
            }
            if ($dateTo) {
                $qQuery->whereDate('updated_at', '<=', $dateTo);
            }
            foreach ($qQuery->get() as $q) {
                $rows->push([
                    'id'              => 'quote_mail_' . $q->id,
                    'sent_date'       => $q->updated_at?->toDateTimeString(),
                    'module'          => 'Quotes',
                    'document_number' => $q->quote_number,
                    'recipient_name'  => $q->customer_name ?? '—',
                    'recipient_email' => $q->customer?->email ?? '',
                    'subject'         => "Quote {$q->quote_number}",
                    'status'          => 'Sent',
                ]);
            }
        }

        return $rows->filter(function (array $row) use ($search) {
            if ($search === '') {
                return true;
            }
            $haystack = strtolower(implode(' ', [
                $row['module'] ?? '',
                $row['document_number'] ?? '',
                $row['recipient_name'] ?? '',
                $row['recipient_email'] ?? '',
                $row['subject'] ?? '',
            ]));
            return str_contains($haystack, $search);
        })->values();
    }

    /* =====================================================================
     * 2. Activity Logs & Audit Trail (r75)
     * ===================================================================== */

    public function activityLogs(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'module'          => 'nullable|string|max:80',
            'user_id'         => 'nullable|integer',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:occurred_at,module,action,actor_name',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $rows = $this->collectAuditTrail($request, $dateFrom, $dateTo);

        $sortBy = $request->input('sort_by', 'occurred_at');
        $sortDir = $request->input('sort_dir', 'desc');
        $rows = $sortDir === 'asc'
            ? $rows->sortBy($sortBy)->values()
            : $rows->sortByDesc($sortBy)->values();

        $byModule = $rows->groupBy('module')->map(fn ($g, $mod) => [
            'module' => $mod,
            'count'  => $g->count(),
        ])->values();

        $comparison = $this->buildComparison(
            $request,
            $compareWith,
            $comparePeriods,
            $dateFrom,
            $dateTo,
            $rows->count(),
            (float) $rows->count(),
            function (string $from, string $to) use ($request) {
                $r = $this->collectAuditTrail($request, $from, $to);
                return ['count' => $r->count(), 'amount' => (float) $r->count()];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r75',
                'name'            => 'Activity Logs & Audit Trail',
                'category'        => 'Activity',
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_activities' => $rows->count(),
                'by_module'        => $byModule,
            ],
            'comparison' => $comparison,
            'rows'       => $rows,
        ]);
    }

    public function exportActivityLogs(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectAuditTrail($request, $dateFrom, $dateTo)->sortByDesc('occurred_at')->values();

        $columnDefs = [
            'occurred_at'     => ['Date & Time', fn ($r) => $r['occurred_at']],
            'module'          => ['Module', fn ($r) => $r['module']],
            'action'          => ['Action', fn ($r) => $r['action']],
            'document_number' => ['Entity / Ref #', fn ($r) => $r['document_number']],
            'description'     => ['Description', fn ($r) => $r['description']],
            'actor_name'      => ['Performed By', fn ($r) => $r['actor_name']],
        ];

        return $this->streamCustomCsv($rows, $columnDefs, $request->input('columns'), 'activity_logs_audit_trail_' . now()->format('Ymd_His') . '.csv');
    }

    private function collectAuditTrail(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $companyId = auth('api')->user()?->company_id;
        $moduleFilter = strtolower(trim((string) $request->input('module', 'all')));
        $userIdFilter = $request->filled('user_id') ? (int) $request->user_id : null;
        $search = strtolower(trim((string) $request->input('search', '')));
        $rows = collect();

        // 1. Manual Journal Activity Logs
        if ($moduleFilter === 'all' || $moduleFilter === 'manual journals') {
            $mjLogs = AccountsManualJournalActivityLog::query()
                ->with(['journal:id,journal_number,company_id', 'actor:id,username,email'])
                ->when($userIdFilter, fn ($q) => $q->where('performed_by', $userIdFilter))
                ->when($dateFrom, fn ($q) => $q->whereDate('created_at', '>=', $dateFrom))
                ->when($dateTo, fn ($q) => $q->whereDate('created_at', '<=', $dateTo))
                ->get();

            foreach ($mjLogs as $log) {
                if ($companyId && $log->journal?->company_id && (int) $log->journal->company_id !== (int) $companyId) {
                    continue;
                }
                $rows->push([
                    'id'              => 'mj_log_' . $log->id,
                    'occurred_at'     => $log->created_at?->toDateTimeString(),
                    'module'          => 'Manual Journals',
                    'action'          => ucwords(str_replace('_', ' ', (string) $log->action)),
                    'document_number' => $log->journal?->journal_number ?? ('MJ-' . $log->journal_id),
                    'description'     => $log->description ?? '',
                    'actor_id'        => $log->performed_by,
                    'actor_name'      => $log->actor?->username ?: ($log->actor?->email ?: 'System'),
                ]);
            }
        }

        // 2. Transaction Locking Audit Logs
        if ($moduleFilter === 'all' || $moduleFilter === 'transaction locking') {
            $tlLogs = AccountsTransactionLockLog::query()
                ->with('actor:id,username,email')
                ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId), fn ($q) => $q->whereNull('company_id'))
                ->when($userIdFilter, fn ($q) => $q->where('performed_by', $userIdFilter))
                ->when($dateFrom, fn ($q) => $q->whereDate('created_at', '>=', $dateFrom))
                ->when($dateTo, fn ($q) => $q->whereDate('created_at', '<=', $dateTo))
                ->get();

            foreach ($tlLogs as $log) {
                $rows->push([
                    'id'              => 'tl_log_' . $log->id,
                    'occurred_at'     => $log->created_at?->toDateTimeString(),
                    'module'          => 'Transaction Locking',
                    'action'          => ucwords(str_replace('_', ' ', (string) $log->action)),
                    'document_number' => ucfirst((string) $log->module),
                    'description'     => trim(($log->reason ?: '') . ($log->lock_date ? " (Lock date: {$log->lock_date->toDateString()})" : '')),
                    'actor_id'        => $log->performed_by,
                    'actor_name'      => $log->actor?->username ?: ($log->actor?->email ?: 'System'),
                ]);
            }
        }

        // 3. Bulk Update Logs
        if ($moduleFilter === 'all' || $moduleFilter === 'bulk update') {
            $buLogs = AccountsBulkUpdateLog::query()
                ->with('actor:id,username,email')
                ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId), fn ($q) => $q->whereNull('company_id'))
                ->when($userIdFilter, fn ($q) => $q->where('performed_by', $userIdFilter))
                ->when($dateFrom, fn ($q) => $q->whereDate('created_at', '>=', $dateFrom))
                ->when($dateTo, fn ($q) => $q->whereDate('created_at', '<=', $dateTo))
                ->get();

            foreach ($buLogs as $log) {
                $rows->push([
                    'id'              => 'bu_log_' . $log->id,
                    'occurred_at'     => $log->created_at?->toDateTimeString(),
                    'module'          => 'Bulk Update',
                    'action'          => ucwords(str_replace('_', ' ', (string) ($log->status ?: 'executed'))),
                    'document_number' => 'BULK-' . $log->id,
                    'description'     => "Updated {$log->affected_count} transactions from {$log->source_account_name} to {$log->destination_account_name}",
                    'actor_id'        => $log->performed_by,
                    'actor_name'      => $log->actor?->username ?: ($log->actor?->email ?: 'System'),
                ]);
            }
        }

        // 4. Transactional Created/Updated Audit Trail across key Accounts documents
        $docSources = [
            ['Invoices', AccountsInvoice::class, 'invoice_number', 'customer_name'],
            ['Bills', AccountsBill::class, 'bill_number', 'vendor_name'],
            ['Payments Received', PaymentReceipt::class, 'payment_number', 'customer_name'],
            ['Payments Made', AccountsPaymentMade::class, 'payment_number', 'vendor_name'],
            ['Expenses', AccountsExpense::class, 'expense_account', 'vendor_name'],
            ['Credit Notes', AccountsCreditNote::class, 'credit_note_number', 'customer_name'],
            ['Vendor Credits', AccountsVendorCredit::class, 'credit_note_number', 'vendor_name'],
            ['Budgets', AccountsBudget::class, 'name', 'fiscal_year'],
            ['Currency Adjustments', AccountsCurrencyAdjustment::class, 'currency_code', 'notes'],
        ];

        foreach ($docSources as [$modName, $modelClass, $numCol, $partyCol]) {
            if ($moduleFilter !== 'all' && $moduleFilter !== strtolower($modName)) {
                continue;
            }

            $q = $modelClass::query()
                ->with('creator:id,username,email')
                ->when($companyId !== null, fn ($qr) => $qr->where('company_id', $companyId), fn ($qr) => $qr->whereNull('company_id'))
                ->when($userIdFilter, fn ($qr) => $qr->where('created_by', $userIdFilter))
                ->when($dateFrom, fn ($qr) => $qr->whereDate('created_at', '>=', $dateFrom))
                ->when($dateTo, fn ($qr) => $qr->whereDate('created_at', '<=', $dateTo));

            foreach ($q->get() as $rec) {
                $num = (string) ($rec->{$numCol} ?? ('#' . $rec->id));
                $party = (string) ($rec->{$partyCol} ?? '');
                $rows->push([
                    'id'              => strtolower(str_replace(' ', '_', $modName)) . '_create_' . $rec->id,
                    'occurred_at'     => $rec->created_at?->toDateTimeString(),
                    'module'          => $modName,
                    'action'          => 'Created',
                    'document_number' => $num,
                    'description'     => trim("{$modName} {$num}" . ($party !== '' ? " — {$party}" : '')),
                    'actor_id'        => $rec->created_by,
                    'actor_name'      => $rec->creator?->username ?: ($rec->creator?->email ?: 'System'),
                ]);
            }
        }

        return $rows->filter(function (array $row) use ($search) {
            if ($search === '') {
                return true;
            }
            $haystack = strtolower(implode(' ', [
                $row['module'] ?? '',
                $row['action'] ?? '',
                $row['document_number'] ?? '',
                $row['description'] ?? '',
                $row['actor_name'] ?? '',
            ]));
            return str_contains($haystack, $search);
        })->values();
    }

    /* =====================================================================
     * 3. Exception Report (r76)
     * ===================================================================== */

    public function exceptionReport(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'     => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'      => 'nullable|date',
            'date_to'        => 'nullable|date|after_or_equal:date_from',
            'exception_type' => 'nullable|string|max:80',
            'severity'       => 'nullable|in:all,high,medium,low',
            'search'         => 'nullable|string|max:150',
            'sort_by'        => 'nullable|in:date,exception_type,severity,module,document_number,amount',
            'sort_dir'       => 'nullable|in:asc,desc',
        ]);

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectExceptions($request, $dateFrom, $dateTo);

        $sortBy = $request->input('sort_by', 'date');
        $sortDir = $request->input('sort_dir', 'desc');
        $rows = $sortDir === 'asc'
            ? $rows->sortBy($sortBy)->values()
            : $rows->sortByDesc($sortBy)->values();

        $byType = $rows->groupBy('exception_type')->map(fn ($g, $type) => [
            'exception_type' => $type,
            'count'          => $g->count(),
            'amount'         => round((float) $g->sum('amount'), 2),
        ])->values();

        return $this->success([
            'report' => [
                'id'         => 'r76',
                'name'       => 'Exception Report',
                'category'   => 'Activity',
                'date_range' => $request->input('date_range', 'all'),
                'date_from'  => $dateFrom,
                'date_to'    => $dateTo,
            ],
            'summary' => [
                'total_exceptions' => $rows->count(),
                'high_severity'    => $rows->where('severity', 'High')->count(),
                'medium_severity'  => $rows->where('severity', 'Medium')->count(),
                'low_severity'     => $rows->where('severity', 'Low')->count(),
                'total_amount'     => round((float) $rows->sum('amount'), 2),
                'by_type'          => $byType,
            ],
            'rows' => $rows,
        ]);
    }

    public function exportExceptionReport(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectExceptions($request, $dateFrom, $dateTo)->sortByDesc('date')->values();

        $columnDefs = [
            'date'            => ['Date', fn ($r) => $r['date']],
            'severity'        => ['Severity', fn ($r) => $r['severity']],
            'exception_type'  => ['Exception Type', fn ($r) => $r['exception_type']],
            'module'          => ['Module', fn ($r) => $r['module']],
            'document_number' => ['Document #', fn ($r) => $r['document_number']],
            'party_name'      => ['Party', fn ($r) => $r['party_name']],
            'amount'          => ['Amount', fn ($r) => number_format((float) $r['amount'], 2, '.', '')],
            'reason'          => ['Details', fn ($r) => $r['reason']],
        ];

        return $this->streamCustomCsv($rows, $columnDefs, $request->input('columns'), 'exception_report_' . now()->format('Ymd_His') . '.csv');
    }

    private function collectExceptions(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $companyId = auth('api')->user()?->company_id;
        $today = Carbon::today()->toDateString();
        $typeFilter = strtolower(trim((string) $request->input('exception_type', 'all')));
        $severityFilter = strtolower(trim((string) $request->input('severity', 'all')));
        $search = strtolower(trim((string) $request->input('search', '')));
        $rows = collect();

        // 1. Overdue Unpaid Invoices
        $overdueInvoices = AccountsInvoice::query()
            ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId), fn ($q) => $q->whereNull('company_id'))
            ->where('balance_due', '>', 0)
            ->whereNotIn('status', ['void', 'draft'])
            ->whereDate('due_date', '<', $today)
            ->when($dateFrom, fn ($q) => $q->whereDate('invoice_date', '>=', $dateFrom))
            ->when($dateTo, fn ($q) => $q->whereDate('invoice_date', '<=', $dateTo))
            ->get();

        foreach ($overdueInvoices as $inv) {
            $days = $inv->due_date ? (int) Carbon::parse($inv->due_date)->diffInDays(Carbon::today()) : 0;
            $rows->push([
                'id'              => 'exc_inv_overdue_' . $inv->id,
                'date'            => $inv->due_date?->toDateString() ?? $inv->invoice_date?->toDateString(),
                'severity'        => $days > 30 ? 'High' : 'Medium',
                'exception_type'  => 'Overdue Invoice',
                'module'          => 'Invoices',
                'document_number' => $inv->invoice_number,
                'party_name'      => $inv->customer_name ?? '—',
                'amount'          => round((float) $inv->balance_due, 2),
                'reason'          => "Invoice overdue by {$days} days (Balance due: {$inv->balance_due})",
            ]);
        }

        // 2. Overdue Unpaid Bills
        $overdueBills = AccountsBill::query()
            ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId), fn ($q) => $q->whereNull('company_id'))
            ->where('balance_due', '>', 0)
            ->whereNotIn('status', ['void', 'draft', 'Void', 'Draft'])
            ->whereDate('due_date', '<', $today)
            ->when($dateFrom, fn ($q) => $q->whereDate('bill_date', '>=', $dateFrom))
            ->when($dateTo, fn ($q) => $q->whereDate('bill_date', '<=', $dateTo))
            ->get();

        foreach ($overdueBills as $bill) {
            $days = $bill->due_date ? (int) Carbon::parse($bill->due_date)->diffInDays(Carbon::today()) : 0;
            $rows->push([
                'id'              => 'exc_bill_overdue_' . $bill->id,
                'date'            => $bill->due_date?->toDateString() ?? $bill->bill_date?->toDateString(),
                'severity'        => $days > 30 ? 'High' : 'Medium',
                'exception_type'  => 'Overdue Bill',
                'module'          => 'Bills',
                'document_number' => $bill->bill_number,
                'party_name'      => $bill->vendor_name ?? '—',
                'amount'          => round((float) $bill->balance_due, 2),
                'reason'          => "Bill overdue by {$days} days (Balance due: {$bill->balance_due})",
            ]);
        }

        // 3. Unbalanced or Draft Manual Journals
        $journals = AccountsManualJournal::query()
            ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId), fn ($q) => $q->whereNull('company_id'))
            ->when($dateFrom, fn ($q) => $q->whereDate('journal_date', '>=', $dateFrom))
            ->when($dateTo, fn ($q) => $q->whereDate('journal_date', '<=', $dateTo))
            ->where(function ($q) {
                $q->whereRaw('LOWER(status) != ?', ['published'])
                    ->orWhereRaw('ABS(COALESCE(total_debit, 0) - COALESCE(total_credit, 0)) > 0.01');
            })
            ->get();

        foreach ($journals as $mj) {
            $diff = round(abs((float) $mj->total_debit - (float) $mj->total_credit), 2);
            $isUnbalanced = $diff > 0.01;
            $rows->push([
                'id'              => 'exc_mj_' . $mj->id,
                'date'            => $mj->journal_date?->toDateString(),
                'severity'        => $isUnbalanced ? 'High' : 'Low',
                'exception_type'  => $isUnbalanced ? 'Unbalanced Journal' : 'Draft Manual Journal',
                'module'          => 'Manual Journals',
                'document_number' => $mj->journal_number,
                'party_name'      => 'Internal',
                'amount'          => round(max((float) $mj->total_debit, (float) $mj->total_credit), 2),
                'reason'          => $isUnbalanced ? "Debit/Credit mismatch of {$diff}" : 'Manual journal still in Draft status',
            ]);
        }

        // 4. Excess Unapplied Customer Receipts
        $excessReceipts = PaymentReceipt::query()
            ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId), fn ($q) => $q->whereNull('company_id'))
            ->where('excess_amount', '>', 0)
            ->whereNotIn('status', ['void', 'draft'])
            ->when($dateFrom, fn ($q) => $q->whereDate('payment_date', '>=', $dateFrom))
            ->when($dateTo, fn ($q) => $q->whereDate('payment_date', '<=', $dateTo))
            ->get();

        foreach ($excessReceipts as $pr) {
            $rows->push([
                'id'              => 'exc_pr_excess_' . $pr->id,
                'date'            => $pr->payment_date?->toDateString(),
                'severity'        => 'Low',
                'exception_type'  => 'Unapplied Customer Payment',
                'module'          => 'Payments Received',
                'document_number' => $pr->payment_number,
                'party_name'      => $pr->customer_name ?? '—',
                'amount'          => round((float) $pr->excess_amount, 2),
                'reason'          => "Unused excess payment credit of {$pr->excess_amount}",
            ]);
        }

        // 5. Voided Invoices & Credit Notes
        $voidInvoices = AccountsInvoice::query()
            ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId), fn ($q) => $q->whereNull('company_id'))
            ->whereRaw('LOWER(status) = ?', ['void'])
            ->when($dateFrom, fn ($q) => $q->whereDate('invoice_date', '>=', $dateFrom))
            ->when($dateTo, fn ($q) => $q->whereDate('invoice_date', '<=', $dateTo))
            ->get();

        foreach ($voidInvoices as $inv) {
            $rows->push([
                'id'              => 'exc_inv_void_' . $inv->id,
                'date'            => $inv->invoice_date?->toDateString(),
                'severity'        => 'Medium',
                'exception_type'  => 'Voided Transaction',
                'module'          => 'Invoices',
                'document_number' => $inv->invoice_number,
                'party_name'      => $inv->customer_name ?? '—',
                'amount'          => round((float) $inv->total, 2),
                'reason'          => 'Invoice marked as Void',
            ]);
        }

        return $rows->filter(function (array $row) use ($typeFilter, $severityFilter, $search) {
            if ($typeFilter !== '' && $typeFilter !== 'all' && strtolower($row['exception_type']) !== $typeFilter) {
                return false;
            }
            if ($severityFilter !== '' && $severityFilter !== 'all' && strtolower($row['severity']) !== $severityFilter) {
                return false;
            }
            if ($search !== '') {
                $haystack = strtolower(implode(' ', [
                    $row['exception_type'] ?? '',
                    $row['module'] ?? '',
                    $row['document_number'] ?? '',
                    $row['party_name'] ?? '',
                    $row['reason'] ?? '',
                ]));
                if (!str_contains($haystack, $search)) {
                    return false;
                }
            }
            return true;
        })->values();
    }

    /* =====================================================================
     * 4. Portal Activities (r77)
     * ===================================================================== */

    public function portalActivities(Request $request): JsonResponse
    {
        $request->validate([
            'date_range' => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'  => 'nullable|date',
            'date_to'    => 'nullable|date|after_or_equal:date_from',
            'search'     => 'nullable|string|max:150',
            'sort_by'    => 'nullable|in:activity_date,activity_type,party_name,status',
            'sort_dir'   => 'nullable|in:asc,desc',
        ]);

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectPortalActivities($request, $dateFrom, $dateTo);

        $sortBy = $request->input('sort_by', 'activity_date');
        $sortDir = $request->input('sort_dir', 'desc');
        $rows = $sortDir === 'asc'
            ? $rows->sortBy($sortBy)->values()
            : $rows->sortByDesc($sortBy)->values();

        return $this->success([
            'report' => [
                'id'         => 'r77',
                'name'       => 'Portal Activities',
                'category'   => 'Activity',
                'date_range' => $request->input('date_range', 'all'),
                'date_from'  => $dateFrom,
                'date_to'    => $dateTo,
            ],
            'summary' => [
                'total_activities'       => $rows->count(),
                'portal_enabled_clients' => $rows->where('activity_type', 'Customer Portal Access')->count(),
                'shared_links'           => $rows->where('activity_type', 'Shared Purchase Order Link')->count(),
            ],
            'rows' => $rows,
        ]);
    }

    public function exportPortalActivities(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectPortalActivities($request, $dateFrom, $dateTo)->sortByDesc('activity_date')->values();

        $columnDefs = [
            'activity_date'   => ['Date', fn ($r) => $r['activity_date']],
            'activity_type'   => ['Activity Type', fn ($r) => $r['activity_type']],
            'party_name'      => ['Customer / Vendor', fn ($r) => $r['party_name']],
            'document_number' => ['Document #', fn ($r) => $r['document_number']],
            'description'     => ['Description', fn ($r) => $r['description']],
            'status'          => ['Status', fn ($r) => $r['status']],
        ];

        return $this->streamCustomCsv($rows, $columnDefs, $request->input('columns'), 'portal_activities_report_' . now()->format('Ymd_His') . '.csv');
    }

    private function collectPortalActivities(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $companyId = auth('api')->user()?->company_id;
        $search = strtolower(trim((string) $request->input('search', '')));
        $rows = collect();

        // 1. Customers with Portal Access enabled
        $portalCustomers = AccountsCustomer::query()
            ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId), fn ($q) => $q->whereNull('company_id'))
            ->where('portal_access', true)
            ->when($dateFrom, fn ($q) => $q->whereDate('updated_at', '>=', $dateFrom))
            ->when($dateTo, fn ($q) => $q->whereDate('updated_at', '<=', $dateTo))
            ->get();

        foreach ($portalCustomers as $c) {
            $name = $c->display_name ?: ($c->company_name ?: trim(($c->first_name ?? '') . ' ' . ($c->last_name ?? '')));
            $rows->push([
                'id'              => 'portal_cust_' . $c->id,
                'activity_date'   => $c->updated_at?->toDateTimeString(),
                'activity_type'   => 'Customer Portal Access',
                'party_name'      => $name ?: ('Customer #' . $c->id),
                'document_number' => $c->email ?? '',
                'description'     => 'Customer portal access enabled',
                'status'          => ucfirst((string) ($c->status ?: 'active')),
            ]);
        }

        // 2. Shared Purchase Order Portal Links (share_token)
        $sharedPOs = AccountsPurchaseOrder::query()
            ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId), fn ($q) => $q->whereNull('company_id'))
            ->whereNotNull('share_token')
            ->when($dateFrom, fn ($q) => $q->whereDate('updated_at', '>=', $dateFrom))
            ->when($dateTo, fn ($q) => $q->whereDate('updated_at', '<=', $dateTo))
            ->get();

        foreach ($sharedPOs as $po) {
            $isExpired = $po->share_expires_at && $po->share_expires_at->isPast();
            $rows->push([
                'id'              => 'portal_po_' . $po->id,
                'activity_date'   => $po->updated_at?->toDateTimeString(),
                'activity_type'   => 'Shared Purchase Order Link',
                'party_name'      => $po->vendor_name ?? '—',
                'document_number' => $po->po_number,
                'description'     => $po->share_expires_at ? ('Expires on ' . $po->share_expires_at->toDateString()) : 'Active share link',
                'status'          => $isExpired ? 'Expired' : 'Active',
            ]);
        }

        // 3. Portal-sourced Quotes / Sales Orders / Payments
        foreach ([
            ['Quote', AccountsQuote::class, 'quote_number', 'customer_name'],
            ['Sales Order', AccountsSalesOrder::class, 'sales_order_number', 'customer_name'],
            ['Payment Receipt', PaymentReceipt::class, 'payment_number', 'customer_name'],
        ] as [$label, $modelClass, $numCol, $partyCol]) {
            $portalDocs = $modelClass::query()
                ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId), fn ($q) => $q->whereNull('company_id'))
                ->whereRaw("LOWER(COALESCE(source, '')) = ?", ['portal'])
                ->when($dateFrom, fn ($q) => $q->whereDate('created_at', '>=', $dateFrom))
                ->when($dateTo, fn ($q) => $q->whereDate('created_at', '<=', $dateTo))
                ->get();

            foreach ($portalDocs as $doc) {
                $rows->push([
                    'id'              => 'portal_' . strtolower(str_replace(' ', '_', $label)) . '_' . $doc->id,
                    'activity_date'   => $doc->created_at?->toDateTimeString(),
                    'activity_type'   => "Portal {$label}",
                    'party_name'      => $doc->{$partyCol} ?? '—',
                    'document_number' => $doc->{$numCol} ?? '',
                    'description'     => "{$label} submitted from customer portal",
                    'status'          => ucwords(str_replace('_', ' ', (string) ($doc->status ?: 'active'))),
                ]);
            }
        }

        return $rows->filter(function (array $row) use ($search) {
            if ($search === '') {
                return true;
            }
            $haystack = strtolower(implode(' ', [
                $row['activity_type'] ?? '',
                $row['party_name'] ?? '',
                $row['document_number'] ?? '',
                $row['description'] ?? '',
            ]));
            return str_contains($haystack, $search);
        })->values();
    }

    /* =====================================================================
     * 5. Customer Reviews (r78)
     * ===================================================================== */

    public function customerReviews(Request $request): JsonResponse
    {
        $request->validate([
            'date_range' => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'  => 'nullable|date',
            'date_to'    => 'nullable|date|after_or_equal:date_from',
            'search'     => 'nullable|string|max:150',
        ]);

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectCustomerReviews($request, $dateFrom, $dateTo);

        return $this->success([
            'report' => [
                'id'         => 'r78',
                'name'       => 'Customer Reviews',
                'category'   => 'Activity',
                'date_range' => $request->input('date_range', 'all'),
                'date_from'  => $dateFrom,
                'date_to'    => $dateTo,
            ],
            'summary' => [
                'total_reviews'  => $rows->count(),
                'average_rating' => $rows->count() > 0 ? round((float) $rows->avg('rating'), 2) : 0.0,
            ],
            'rows' => $rows,
            'note' => Schema::hasTable('customer_reviews')
                ? null
                : 'No dedicated customer_reviews table exists yet; returning empty result set without fabricated rows.',
        ]);
    }

    public function exportCustomerReviews(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectCustomerReviews($request, $dateFrom, $dateTo);

        $columnDefs = [
            'review_date'   => ['Date', fn ($r) => $r['review_date']],
            'customer_name' => ['Customer Name', fn ($r) => $r['customer_name']],
            'rating'        => ['Rating', fn ($r) => $r['rating']],
            'comments'      => ['Review Comments', fn ($r) => $r['comments']],
            'status'        => ['Status', fn ($r) => $r['status']],
        ];

        return $this->streamCustomCsv($rows, $columnDefs, $request->input('columns'), 'customer_reviews_report_' . now()->format('Ymd_His') . '.csv');
    }

    private function collectCustomerReviews(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        if (!Schema::hasTable('customer_reviews')) {
            return collect();
        }

        $search = trim((string) $request->input('search', ''));
        $query = DB::table('customer_reviews')->orderByDesc('created_at');

        if ($dateFrom) {
            $query->whereDate('created_at', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('created_at', '<=', $dateTo);
        }
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('customer_name', 'like', "%{$search}%")
                    ->orWhere('comments', 'like', "%{$search}%");
            });
        }

        return $query->get()->map(fn ($r) => [
            'id'            => $r->id,
            'review_date'   => $r->created_at ?? null,
            'customer_name' => $r->customer_name ?? '—',
            'rating'        => (float) ($r->rating ?? 0),
            'comments'      => $r->comments ?? '',
            'status'        => $r->status ?? 'Published',
        ])->values();
    }

    /* =====================================================================
     * 6. API Usage (r79)
     * ===================================================================== */

    public function apiUsage(Request $request): JsonResponse
    {
        $request->validate([
            'date_range' => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'  => 'nullable|date',
            'date_to'    => 'nullable|date|after_or_equal:date_from',
            'search'     => 'nullable|string|max:150',
        ]);

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'this_month');
        $rows = $this->collectApiUsage($request, $dateFrom, $dateTo);

        return $this->success([
            'report' => [
                'id'         => 'r79',
                'name'       => 'API Usage',
                'category'   => 'Activity',
                'date_range' => $request->input('date_range', 'this_month'),
                'date_from'  => $dateFrom,
                'date_to'    => $dateTo,
            ],
            'summary' => [
                'total_endpoints' => $rows->count(),
                'total_requests'  => (int) $rows->sum('request_count'),
            ],
            'rows' => $rows,
            'note' => Schema::hasTable('api_usage_logs')
                ? null
                : 'No HTTP api_usage_logs telemetry table exists yet; showing Accounts records created via external/API integrations or empty when none.',
        ]);
    }

    public function exportApiUsage(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'this_month');
        $rows = $this->collectApiUsage($request, $dateFrom, $dateTo);

        $columnDefs = [
            'date'          => ['Date', fn ($r) => $r['date']],
            'module'        => ['Module / Endpoint', fn ($r) => $r['module']],
            'method'        => ['Method / Source', fn ($r) => $r['method']],
            'request_count' => ['Request Count', fn ($r) => $r['request_count']],
            'status'        => ['Status', fn ($r) => $r['status']],
        ];

        return $this->streamCustomCsv($rows, $columnDefs, $request->input('columns'), 'api_usage_report_' . now()->format('Ymd_His') . '.csv');
    }

    private function collectApiUsage(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        if (Schema::hasTable('api_usage_logs')) {
            $search = trim((string) $request->input('search', ''));
            $query = DB::table('api_usage_logs')->orderByDesc('created_at');
            if ($dateFrom) {
                $query->whereDate('created_at', '>=', $dateFrom);
            }
            if ($dateTo) {
                $query->whereDate('created_at', '<=', $dateTo);
            }
            if ($search !== '') {
                $query->where('endpoint', 'like', "%{$search}%");
            }
            return $query->get()->map(fn ($r) => [
                'id'            => $r->id,
                'date'          => $r->created_at ?? null,
                'module'        => $r->endpoint ?? '—',
                'method'        => $r->method ?? 'GET',
                'request_count' => (int) ($r->count ?? 1),
                'status'        => (string) ($r->status_code ?? '200'),
            ])->values();
        }

        // Fallback: count records explicitly tagged source = 'api' across Accounts tables
        $companyId = auth('api')->user()?->company_id;
        $search = strtolower(trim((string) $request->input('search', '')));
        $rows = collect();

        foreach ([
            ['Customers', AccountsCustomer::class],
            ['Quotes', AccountsQuote::class],
            ['Sales Orders', AccountsSalesOrder::class],
            ['Credit Notes', AccountsCreditNote::class],
            ['Payments Received', PaymentReceipt::class],
            ['Payments Made', AccountsPaymentMade::class],
            ['Purchase Orders', AccountsPurchaseOrder::class],
            ['Vendor Credits', AccountsVendorCredit::class],
        ] as [$mod, $modelClass]) {
            if ($search !== '' && !str_contains(strtolower($mod), $search)) {
                continue;
            }
            $count = $modelClass::query()
                ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId), fn ($q) => $q->whereNull('company_id'))
                ->whereRaw("LOWER(COALESCE(source, '')) = ?", ['api'])
                ->when($dateFrom, fn ($q) => $q->whereDate('created_at', '>=', $dateFrom))
                ->when($dateTo, fn ($q) => $q->whereDate('created_at', '<=', $dateTo))
                ->count();

            if ($count > 0) {
                $rows->push([
                    'id'            => 'api_src_' . strtolower(str_replace(' ', '_', $mod)),
                    'date'          => $dateTo ?: Carbon::today()->toDateString(),
                    'module'        => $mod,
                    'method'        => 'API Source',
                    'request_count' => $count,
                    'status'        => '200',
                ]);
            }
        }

        return $rows->values();
    }

    /* =====================================================================
     * Shared Date Window, Comparison & CSV Export Helpers
     * ===================================================================== */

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
