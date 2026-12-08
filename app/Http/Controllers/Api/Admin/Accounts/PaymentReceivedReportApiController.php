<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Http\Controllers\Api\ApiController;
use App\Models\AccountsChartOfAccount;
use App\Models\AccountsCreditNote;
use App\Models\AccountsCustomer;
use App\Models\AccountsInvoice;
use App\Models\AccountsInvoicePayment;
use App\Models\PaymentReceipt;
use App\Models\PaymentReceiptInvoice;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PaymentReceivedReportApiController extends ApiController
{
    private const PAYMENT_MODES = [
        'Cash',
        'Bank',
        'Bank Transfer',
        'Cheque',
        'Credit',
        'Credit Card',
        'UPI',
        'Net Banking',
        'Online',
    ];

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
     * Dropdown filter options for the Payments Received report.
     */
    public function formOptions(): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $customers = AccountsCustomer::query()
            ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
            ->orderBy('display_name')
            ->get(['id', 'display_name', 'company_name', 'first_name', 'last_name'])
            ->map(function (AccountsCustomer $c) {
                $name = $c->display_name
                    ?: ($c->company_name ?: trim(($c->first_name ?? '') . ' ' . ($c->last_name ?? '')));
                return [
                    'id'   => $c->id,
                    'name' => $name,
                ];
            })
            ->filter(fn ($c) => $c['name'] !== '')
            ->values();

        $depositAccounts = AccountsChartOfAccount::query()
            ->when($companyId, fn ($q) => $q->where(fn ($s) => $s->where('company_id', $companyId)->orWhereNull('company_id')))
            ->where('status', 'active')
            ->whereIn('account_type', ['Cash', 'Bank', 'Payment Clearing'])
            ->orderBy('account_name')
            ->get(['id', 'account_name', 'account_type']);

        return $this->success([
            'date_ranges'      => self::DATE_RANGES,
            'payment_modes'    => self::PAYMENT_MODES,
            'statuses'         => ['all', 'paid', 'draft', 'void'],
            'customers'        => $customers,
            'deposit_accounts' => $depositAccounts,
        ]);
    }

    /**
     * Generate the Payments Received report combining accounts_invoice_payments and payment_receipts.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'customer_id'     => 'nullable|integer',
            'payment_mode'    => 'nullable|string|max:100',
            'deposit_to'      => 'nullable|string|max:150',
            'status'          => 'nullable|string|max:50',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:payment_date,payment_number,customer_name,amount_received,unused_amount',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $rows = $this->collectCombinedPaymentsReceived($request, $dateFrom, $dateTo);

        $sortBy = $request->input('sort_by', 'payment_date');
        $sortDir = $request->input('sort_dir', 'desc');
        $rows = $sortDir === 'asc'
            ? $rows->sortBy($sortBy)->values()
            : $rows->sortByDesc($sortBy)->values();

        $byMode = $rows->groupBy(fn (array $r) => $r['payment_mode'] ?: 'Other')
            ->map(fn ($group, $mode) => [
                'payment_mode' => $mode,
                'count'        => $group->count(),
                'amount'       => round((float) $group->sum('base_amount'), 2),
            ])
            ->values();

        $currentAmount = round((float) $rows->sum('base_amount'), 2);
        $comparison = $this->buildComparison(
            $request,
            $compareWith,
            $comparePeriods,
            $dateFrom,
            $dateTo,
            $rows->count(),
            $currentAmount,
            function (string $from, string $to) use ($request) {
                $r = $this->collectCombinedPaymentsReceived($request, $from, $to);
                return [
                    'count'  => $r->count(),
                    'amount' => round((float) $r->sum('base_amount'), 2),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r27',
                'name'            => 'Payments Received',
                'category'        => 'Payments Received',
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_payments'        => $rows->count(),
                'total_amount_received' => $currentAmount,
                'total_unused_amount'   => round((float) $rows->sum('unused_amount'), 2),
                'total_bank_charges'    => round((float) $rows->sum('bank_charges'), 2),
            ],
            'comparison'      => $comparison,
            'by_payment_mode' => $byMode,
            'rows'            => $rows,
        ]);
    }

    /**
     * Export the filtered Payments Received report as CSV (respects optional ?columns=...).
     */
    public function export(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->collectCombinedPaymentsReceived($request, $dateFrom, $dateTo)
            ->sortByDesc('payment_date')
            ->values();

        $columnDefs = [
            'payment_date'     => ['Date', fn ($r) => $r['payment_date']],
            'payment_number'   => ['Payment #', fn ($r) => $r['payment_number']],
            'reference_number' => ['Reference #', fn ($r) => $r['reference_number']],
            'customer_name'    => ['Customer Name', fn ($r) => $r['customer_name']],
            'invoice_number'   => ['Invoice #', fn ($r) => $r['invoice_number']],
            'payment_mode'     => ['Mode', fn ($r) => $r['payment_mode']],
            'deposit_to'       => ['Deposit To', fn ($r) => $r['deposit_to']],
            'status'           => ['Status', fn ($r) => $r['status']],
            'unused_amount'    => ['Unused Amount', fn ($r) => number_format((float) $r['unused_amount'], 2, '.', '')],
            'base_amount'      => ['Amount', fn ($r) => number_format((float) $r['base_amount'], 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'payments_received_report_' . now()->format('Ymd_His') . '.csv'
        );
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

    /**
     * Combine real customer payments from both accounts_invoice_payments (linked to accounts_invoices)
     * and payment_receipts into a unified report collection.
     */
    private function collectCombinedPaymentsReceived(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $companyId = auth('api')->user()?->company_id;
        $statusFilter = $request->filled('status') ? strtolower(trim((string) $request->status)) : 'all';
        $modeFilter = $request->filled('payment_mode') ? trim((string) $request->payment_mode) : 'all';
        $depositFilter = $request->filled('deposit_to') ? trim((string) $request->deposit_to) : 'all';
        $search = $request->filled('search') ? trim((string) $request->search) : '';

        $combined = collect();

        // 1. Invoice Payments (accounts_invoice_payments joined with accounts_invoices)
        if ($statusFilter === 'all' || $statusFilter === 'paid' || $statusFilter === 'received') {
            $invPayQuery = AccountsInvoicePayment::query()
                ->join('accounts_invoices as inv', 'inv.id', '=', 'accounts_invoice_payments.invoice_id')
                ->whereNull('inv.deleted_at');

            if ($companyId) {
                $invPayQuery->where(function ($q) use ($companyId) {
                    $q->where('accounts_invoice_payments.company_id', $companyId)
                        ->orWhereNull('accounts_invoice_payments.company_id');
                });
            }
            if ($dateFrom) {
                $invPayQuery->whereDate('accounts_invoice_payments.payment_date', '>=', $dateFrom);
            }
            if ($dateTo) {
                $invPayQuery->whereDate('accounts_invoice_payments.payment_date', '<=', $dateTo);
            }
            if ($request->filled('customer_id')) {
                $invPayQuery->where('accounts_invoice_payments.customer_id', (int) $request->customer_id);
            }
            if (strtolower($modeFilter) !== 'all') {
                $invPayQuery->where('accounts_invoice_payments.payment_mode', $modeFilter);
            }
            if (strtolower($depositFilter) !== 'all') {
                $invPayQuery->where('accounts_invoice_payments.deposit_to', $depositFilter);
            }
            if ($search !== '') {
                $invPayQuery->where(function ($q) use ($search) {
                    $q->where('accounts_invoice_payments.payment_number', 'like', "%{$search}%")
                        ->orWhere('accounts_invoice_payments.reference_number', 'like', "%{$search}%")
                        ->orWhere('inv.customer_name', 'like', "%{$search}%")
                        ->orWhere('inv.invoice_number', 'like', "%{$search}%");
                });
            }

            $invPayments = $invPayQuery->select([
                'accounts_invoice_payments.id',
                'accounts_invoice_payments.payment_number',
                'accounts_invoice_payments.payment_date',
                'accounts_invoice_payments.reference_number',
                'accounts_invoice_payments.customer_id',
                'accounts_invoice_payments.amount',
                'accounts_invoice_payments.payment_mode',
                'accounts_invoice_payments.deposit_to',
                'accounts_invoice_payments.notes',
                'inv.customer_name',
                'inv.invoice_number',
                'inv.currency',
            ])->get();

            foreach ($invPayments as $p) {
                $amount = round((float) $p->amount, 2);
                $combined->push([
                    'id'               => 'inv_pay_' . $p->id,
                    'source'           => 'invoice_payment',
                    'payment_number'   => $p->payment_number,
                    'payment_date'     => is_string($p->payment_date) ? substr($p->payment_date, 0, 10) : $p->payment_date?->toDateString(),
                    'reference_number' => $p->reference_number ?? '',
                    'customer_id'      => $p->customer_id,
                    'customer_name'    => $p->customer_name ?? '—',
                    'invoice_number'   => $p->invoice_number ?? '',
                    'payment_mode'     => $p->payment_mode ?: 'Bank Transfer',
                    'deposit_to'       => $p->deposit_to ?? '',
                    'currency_code'    => $p->currency ?? 'INR',
                    'amount_received'  => $amount,
                    'base_amount'      => $amount,
                    'unused_amount'    => 0.0,
                    'bank_charges'     => 0.0,
                    'status'           => 'Paid',
                    'notes'            => $p->notes ?? '',
                ]);
            }
        }

        // 2. Payment Receipts (payment_receipts + payment_receipt_invoices)
        $receiptQuery = PaymentReceipt::query()->with('invoices');
        if ($companyId) {
            $receiptQuery->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
        }
        if ($dateFrom) {
            $receiptQuery->whereDate('payment_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $receiptQuery->whereDate('payment_date', '<=', $dateTo);
        }
        if ($request->filled('customer_id')) {
            $receiptQuery->where('customer_id', (int) $request->customer_id);
        }
        if (strtolower($modeFilter) !== 'all') {
            $receiptQuery->where('payment_mode', $modeFilter);
        }
        if (strtolower($depositFilter) !== 'all') {
            $receiptQuery->where('deposit_to', $depositFilter);
        }
        if ($statusFilter !== 'all') {
            if ($statusFilter === 'paid') {
                $receiptQuery->whereIn('status', ['paid', 'received', 'partially_applied']);
            } else {
                $receiptQuery->where('status', $statusFilter);
            }
        }
        if ($search !== '') {
            $receiptQuery->where(function ($q) use ($search) {
                $q->where('payment_number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('reference_number', 'like', "%{$search}%");
            });
        }

        $receipts = $receiptQuery->get();
        foreach ($receipts as $r) {
            $invoiceNumbers = $r->invoices->pluck('invoice_number')->filter()->implode(', ');
            $rawStatus = strtolower((string) ($r->status ?: 'received'));
            $displayStatus = $rawStatus === 'received'
                ? 'Paid'
                : ucwords(str_replace('_', ' ', $rawStatus));

            $amount = round((float) $r->amount_received, 2);
            $combined->push([
                'id'               => 'receipt_' . $r->id,
                'source'           => 'payment_receipt',
                'payment_number'   => $r->payment_number,
                'payment_date'     => $r->payment_date?->toDateString(),
                'reference_number' => $r->reference_number ?? '',
                'customer_id'      => $r->customer_id,
                'customer_name'    => $r->customer_name ?? '—',
                'invoice_number'   => $invoiceNumbers,
                'payment_mode'     => $r->payment_mode ?: 'Cash',
                'deposit_to'       => $r->deposit_to ?? '',
                'currency_code'    => $r->currency ?? 'INR',
                'amount_received'  => $amount,
                'base_amount'      => $amount,
                'unused_amount'    => round((float) $r->excess_amount, 2),
                'bank_charges'     => round((float) $r->bank_charges, 2),
                'status'           => $displayStatus,
                'notes'            => $r->internal_notes ?? '',
            ]);
        }

        return $combined;
    }

    /* =====================================================================
     * 2. Time to Get Paid Report (r28)
     * ===================================================================== */

    /**
     * Generate the Time to Get Paid report grouped by customer with 0-15, 16-30, 31-45, and >45 day buckets.
     */
    public function timeToGetPaid(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'customer_id'     => 'nullable|integer',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:customer_name,average_days,total_invoices,total_amount',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $reportData = $this->buildTimeToGetPaidData($request, $dateFrom, $dateTo);

        $comparison = $this->buildComparison(
            $request,
            $compareWith,
            $comparePeriods,
            $dateFrom,
            $dateTo,
            (int) ($reportData['summary']['total_paid_invoices'] ?? 0),
            (float) ($reportData['summary']['total_paid_amount'] ?? 0),
            function (string $from, string $to) use ($request) {
                $d = $this->buildTimeToGetPaidData($request, $from, $to);
                return [
                    'count'  => (int) ($d['summary']['total_paid_invoices'] ?? 0),
                    'amount' => (float) ($d['summary']['total_paid_amount'] ?? 0),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r28',
                'name'            => 'Time to Get Paid',
                'category'        => 'Payments Received',
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary'    => $reportData['summary'],
            'comparison' => $comparison,
            'by_bucket'  => $reportData['by_bucket'],
            'rows'       => $reportData['rows'],
        ]);
    }

    /**
     * Export Time to Get Paid report as CSV (respects optional ?columns=...).
     */
    public function exportTimeToGetPaid(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $reportData = $this->buildTimeToGetPaidData($request, $dateFrom, $dateTo);

        $columnDefs = [
            'customer_name'       => ['Customer Name', fn ($r) => $r['customer_name']],
            'total_invoices'      => ['Paid Invoices', fn ($r) => $r['total_invoices']],
            'bucket_0_15_pct'     => ['0 - 15 Days (%)', fn ($r) => $r['bucket_0_15_pct'] . '%'],
            'bucket_16_30_pct'    => ['16 - 30 Days (%)', fn ($r) => $r['bucket_16_30_pct'] . '%'],
            'bucket_31_45_pct'    => ['31 - 45 Days (%)', fn ($r) => $r['bucket_31_45_pct'] . '%'],
            'bucket_above_45_pct' => ['Above 45 Days (%)', fn ($r) => $r['bucket_above_45_pct'] . '%'],
            'average_days'        => ['Average Days', fn ($r) => $r['average_days']],
            'total_amount'        => ['Total Paid Amount', fn ($r) => number_format((float) $r['total_amount'], 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $reportData['rows'],
            $columnDefs,
            $request->input('columns'),
            'time_to_get_paid_report_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function buildTimeToGetPaidData(Request $request, ?string $dateFrom, ?string $dateTo): array
    {
        $companyId = auth('api')->user()?->company_id;

        $query = AccountsInvoice::query()
            ->with('payments')
            ->where(function ($q) {
                $q->where('status', 'paid')
                    ->orWhere(function ($q2) {
                        $q2->where('total', '>', 0)
                            ->whereColumn('amount_paid', '>=', 'total');
                    });
            });

        if ($companyId) {
            $query->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
        }
        if ($dateFrom) {
            $query->whereDate('invoice_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('invoice_date', '<=', $dateTo);
        }
        if ($request->filled('customer_id')) {
            $query->where('customer_id', (int) $request->customer_id);
        }
        if ($request->filled('search')) {
            $s = trim($request->search);
            $query->where(function ($q) use ($s) {
                $q->where('customer_name', 'like', "%{$s}%")
                    ->orWhere('invoice_number', 'like', "%{$s}%");
            });
        }

        $invoices = $query->get();

        // Fallback lookup for final payment dates stored in payment_receipts / payment_receipt_invoices.
        $invoiceNumbers = $invoices->pluck('invoice_number')->filter()->unique()->values();
        $receiptDatesByInvoice = [];
        if ($invoiceNumbers->isNotEmpty()) {
            $receiptRows = PaymentReceiptInvoice::query()
                ->join('payment_receipts as pr', 'pr.id', '=', 'payment_receipt_invoices.payment_receipt_id')
                ->whereNull('pr.deleted_at')
                ->whereIn('payment_receipt_invoices.invoice_number', $invoiceNumbers)
                ->selectRaw('payment_receipt_invoices.invoice_number, MAX(pr.payment_date) as last_paid_date')
                ->groupBy('payment_receipt_invoices.invoice_number')
                ->get();

            foreach ($receiptRows as $r) {
                $receiptDatesByInvoice[$r->invoice_number] = $r->last_paid_date;
            }
        }

        $customerBuckets = [];
        $overallCounts = ['b0_15' => 0, 'b16_30' => 0, 'b31_45' => 0, 'b45_plus' => 0];
        $overallTotalDays = 0;
        $overallTotalInvoices = 0;
        $overallTotalAmount = 0.0;

        foreach ($invoices as $invoice) {
            if (!$invoice->invoice_date) {
                continue;
            }

            $invoiceDate = Carbon::parse($invoice->invoice_date)->startOfDay();

            // Determine final payment date: accounts_invoice_payments -> payment_receipts -> updated_at
            $latestInvoicePaymentDate = $invoice->payments->max('payment_date');
            $receiptPaidDate = $receiptDatesByInvoice[$invoice->invoice_number] ?? null;

            $paidDateRaw = $latestInvoicePaymentDate
                ?: ($receiptPaidDate ?: $invoice->updated_at);
            $paidDate = Carbon::parse($paidDateRaw)->startOfDay();

            $days = $paidDate->gt($invoiceDate)
                ? (int) $invoiceDate->diffInDays($paidDate)
                : 0;

            $bucketKey = match (true) {
                $days <= 15 => 'b0_15',
                $days <= 30 => 'b16_30',
                $days <= 45 => 'b31_45',
                default     => 'b45_plus',
            };

            $custKey = $invoice->customer_id
                ? 'id:' . $invoice->customer_id
                : 'name:' . strtolower((string) ($invoice->customer_name ?? 'unknown'));

            if (!isset($customerBuckets[$custKey])) {
                $customerBuckets[$custKey] = [
                    'customer_id'    => $invoice->customer_id,
                    'customer_name'  => $invoice->customer_name ?: 'Unknown Customer',
                    'total_invoices' => 0,
                    'total_days'     => 0,
                    'total_amount'   => 0.0,
                    'b0_15'          => 0,
                    'b16_30'         => 0,
                    'b31_45'         => 0,
                    'b45_plus'       => 0,
                ];
            }

            $customerBuckets[$custKey]['total_invoices']++;
            $customerBuckets[$custKey]['total_days'] += $days;
            $customerBuckets[$custKey]['total_amount'] += (float) $invoice->total;
            $customerBuckets[$custKey][$bucketKey]++;

            $overallCounts[$bucketKey]++;
            $overallTotalDays += $days;
            $overallTotalInvoices++;
            $overallTotalAmount += (float) $invoice->total;
        }

        $rows = collect(array_values($customerBuckets))->map(function (array $c) {
            $count = max(1, $c['total_invoices']);
            return [
                'customer_id'         => $c['customer_id'],
                'customer_name'       => $c['customer_name'],
                'total_invoices'      => $c['total_invoices'],
                'bucket_0_15_count'   => $c['b0_15'],
                'bucket_0_15_pct'     => round(($c['b0_15'] / $count) * 100, 1),
                'bucket_16_30_count'  => $c['b16_30'],
                'bucket_16_30_pct'    => round(($c['b16_30'] / $count) * 100, 1),
                'bucket_31_45_count'  => $c['b31_45'],
                'bucket_31_45_pct'    => round(($c['b31_45'] / $count) * 100, 1),
                'bucket_above_45_count' => $c['b45_plus'],
                'bucket_above_45_pct' => round(($c['b45_plus'] / $count) * 100, 1),
                'average_days'        => round($c['total_days'] / $count, 1),
                'total_amount'        => round($c['total_amount'], 2),
            ];
        });

        $sortBy = $request->input('sort_by', 'customer_name');
        $sortDir = $request->input('sort_dir', 'asc');
        $rows = $sortDir === 'desc'
            ? $rows->sortByDesc($sortBy)->values()
            : $rows->sortBy($sortBy)->values();

        $denom = max(1, $overallTotalInvoices);

        return [
            'summary' => [
                'total_customers'       => $rows->count(),
                'total_paid_invoices'   => $overallTotalInvoices,
                'total_paid_amount'     => round($overallTotalAmount, 2),
                'overall_average_days'  => $overallTotalInvoices > 0 ? round($overallTotalDays / $overallTotalInvoices, 1) : 0,
                'bucket_0_15_pct'       => $overallTotalInvoices > 0 ? round(($overallCounts['b0_15'] / $denom) * 100, 1) : 0,
                'bucket_16_30_pct'      => $overallTotalInvoices > 0 ? round(($overallCounts['b16_30'] / $denom) * 100, 1) : 0,
                'bucket_31_45_pct'      => $overallTotalInvoices > 0 ? round(($overallCounts['b31_45'] / $denom) * 100, 1) : 0,
                'bucket_above_45_pct'   => $overallTotalInvoices > 0 ? round(($overallCounts['b45_plus'] / $denom) * 100, 1) : 0,
            ],
            'by_bucket' => [
                ['label' => '0 - 15 Days',  'count' => $overallCounts['b0_15'],    'percentage' => $overallTotalInvoices > 0 ? round(($overallCounts['b0_15'] / $denom) * 100, 1) : 0],
                ['label' => '16 - 30 Days', 'count' => $overallCounts['b16_30'],   'percentage' => $overallTotalInvoices > 0 ? round(($overallCounts['b16_30'] / $denom) * 100, 1) : 0],
                ['label' => '31 - 45 Days', 'count' => $overallCounts['b31_45'],   'percentage' => $overallTotalInvoices > 0 ? round(($overallCounts['b31_45'] / $denom) * 100, 1) : 0],
                ['label' => 'Above 45 Days','count' => $overallCounts['b45_plus'], 'percentage' => $overallTotalInvoices > 0 ? round(($overallCounts['b45_plus'] / $denom) * 100, 1) : 0],
            ],
            'rows' => $rows,
        ];
    }

    /* =====================================================================
     * 3. Credit Note Details Report (r29)
     * ===================================================================== */

    /**
     * Generate the Credit Note Details report from accounts_credit_notes.
     */
    public function creditNoteDetails(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'customer_id'     => 'nullable|integer',
            'salesperson_id'  => 'nullable|integer',
            'status'          => 'nullable|in:all,draft,open,closed,void',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:credit_note_date,credit_note_number,customer_name,total,credits_remaining,status',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $query = $this->buildCreditNoteQuery($request, $dateFrom, $dateTo);

        $sortBy = $request->input('sort_by', 'credit_note_date');
        $sortDir = $request->input('sort_dir', 'desc');
        $rows = $query->orderBy($sortBy, $sortDir)->orderByDesc('id')->get();

        $byStatus = $rows->groupBy(fn (AccountsCreditNote $cn) => ucfirst($cn->status ?: 'draft'))
            ->map(fn ($group, $status) => [
                'status'            => $status,
                'count'             => $group->count(),
                'total'             => round((float) $group->sum('total'), 2),
                'credits_remaining' => round((float) $group->sum('credits_remaining'), 2),
            ])
            ->values();

        $currentTotal = round((float) $rows->sum('total'), 2);
        $comparison = $this->buildComparison(
            $request,
            $compareWith,
            $comparePeriods,
            $dateFrom,
            $dateTo,
            $rows->count(),
            $currentTotal,
            function (string $from, string $to) use ($request) {
                $r = $this->buildCreditNoteQuery($request, $from, $to)->get();
                return [
                    'count'  => $r->count(),
                    'amount' => round((float) $r->sum('total'), 2),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r29',
                'name'            => 'Credit Note Details',
                'category'        => 'Payments Received',
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_credit_notes'      => $rows->count(),
                'total_amount'            => $currentTotal,
                'total_credits_used'      => round((float) $rows->sum('credits_used'), 2),
                'total_credits_remaining' => round((float) $rows->sum('credits_remaining'), 2),
            ],
            'comparison' => $comparison,
            'by_status'  => $byStatus,
            'rows'       => $rows->map(fn (AccountsCreditNote $cn) => [
                'id'                 => $cn->id,
                'credit_note_date'   => $cn->credit_note_date?->toDateString(),
                'credit_note_number' => $cn->credit_note_number,
                'reference_number'   => $cn->reference_number ?? '',
                'customer_id'        => $cn->customer_id,
                'customer_name'      => $cn->customer_name ?? '—',
                'salesperson_name'   => $cn->salesperson_name ?? '',
                'status'             => ucfirst($cn->status ?: 'draft'),
                'currency'           => $cn->currency ?? 'INR',
                'subtotal'           => (float) $cn->subtotal,
                'gst_total'          => (float) $cn->gst_total,
                'total'              => (float) $cn->total,
                'credits_used'       => (float) $cn->credits_used,
                'credits_remaining'  => (float) $cn->credits_remaining,
                'balance'            => (float) $cn->credits_remaining,
            ])->values(),
        ]);
    }

    /**
     * Export Credit Note Details report as CSV (respects optional ?columns=...).
     */
    public function exportCreditNoteDetails(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->buildCreditNoteQuery($request, $dateFrom, $dateTo)
            ->orderByDesc('credit_note_date')
            ->orderByDesc('id')
            ->get();

        $columnDefs = [
            'status'             => ['Status', fn ($cn) => ucfirst($cn->status ?: 'draft')],
            'credit_note_date'   => ['Credit Note Date', fn ($cn) => $cn->credit_note_date?->toDateString()],
            'credit_note_number' => ['Credit Note #', fn ($cn) => $cn->credit_note_number],
            'reference_number'   => ['Reference #', fn ($cn) => $cn->reference_number ?? ''],
            'customer_name'      => ['Customer Name', fn ($cn) => $cn->customer_name ?? ''],
            'total'              => ['Credit Note Amount', fn ($cn) => number_format((float) $cn->total, 2, '.', '')],
            'credits_used'       => ['Credits Used', fn ($cn) => number_format((float) $cn->credits_used, 2, '.', '')],
            'balance'            => ['Balance Amount', fn ($cn) => number_format((float) $cn->credits_remaining, 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'credit_note_details_report_' . now()->format('Ymd_His') . '.csv'
        );
    }

    private function buildCreditNoteQuery(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $companyId = auth('api')->user()?->company_id;

        $query = AccountsCreditNote::query()->forCompany($companyId);

        if ($dateFrom) {
            $query->whereDate('credit_note_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('credit_note_date', '<=', $dateTo);
        }
        if ($request->filled('customer_id')) {
            $query->where('customer_id', (int) $request->customer_id);
        }
        if ($request->filled('salesperson_id')) {
            $query->where('salesperson_id', (int) $request->salesperson_id);
        }
        if ($request->filled('status') && strtolower($request->status) !== 'all') {
            $query->where('status', strtolower($request->status));
        }
        if ($request->filled('search')) {
            $s = trim($request->search);
            $query->where(function ($q) use ($s) {
                $q->where('credit_note_number', 'like', "%{$s}%")
                    ->orWhere('customer_name', 'like', "%{$s}%")
                    ->orWhere('reference_number', 'like', "%{$s}%");
            });
        }

        return $query;
    }

    /* =====================================================================
     * 4. Refund History Report (r30)
     * ===================================================================== */

    /**
     * Generate the Refund History report from refunded customer payment receipts.
     */
    public function refundHistory(Request $request): JsonResponse
    {
        $request->validate([
            'date_range'      => 'nullable|in:today,this_week,this_month,previous_month,this_quarter,this_year,previous_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'customer_id'     => 'nullable|integer',
            'payment_mode'    => 'nullable|string|max:100',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|in:payment_date,payment_number,customer_name,refunded_amount',
            'sort_dir'        => 'nullable|in:asc,desc',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'compare_periods' => 'nullable|integer|min:1|max:3',
        ]);

        $compareWith = $request->input('compare_with', 'none');
        $comparePeriods = max(1, min(3, (int) $request->input('compare_periods', 1)));

        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, $compareWith !== 'none' ? 'this_month' : 'all');
        $query = $this->buildRefundHistoryQuery($request, $dateFrom, $dateTo);

        $sortBy = $request->input('sort_by', 'payment_date');
        $sortDir = $request->input('sort_dir', 'desc');
        $rows = $query->orderBy($sortBy, $sortDir)->orderByDesc('id')->get();

        $byMode = $rows->groupBy(fn (PaymentReceipt $p) => $p->payment_mode ?: 'Other')
            ->map(fn ($group, $mode) => [
                'payment_mode' => $mode,
                'count'        => $group->count(),
                'amount'       => round((float) $group->sum('refunded_amount'), 2),
            ])
            ->values();

        $currentRefunded = round((float) $rows->sum('refunded_amount'), 2);
        $comparison = $this->buildComparison(
            $request,
            $compareWith,
            $comparePeriods,
            $dateFrom,
            $dateTo,
            $rows->count(),
            $currentRefunded,
            function (string $from, string $to) use ($request) {
                $r = $this->buildRefundHistoryQuery($request, $from, $to)->get();
                return [
                    'count'  => $r->count(),
                    'amount' => round((float) $r->sum('refunded_amount'), 2),
                ];
            }
        );

        return $this->success([
            'report' => [
                'id'              => 'r30',
                'name'            => 'Refund History',
                'category'        => 'Payments Received',
                'date_range'      => $request->input('date_range', 'all'),
                'date_from'       => $dateFrom,
                'date_to'         => $dateTo,
                'compare_with'    => $compareWith,
                'compare_periods' => $comparePeriods,
            ],
            'summary' => [
                'total_refunds'         => $rows->count(),
                'total_refunded_amount' => $currentRefunded,
            ],
            'comparison'      => $comparison,
            'by_payment_mode' => $byMode,
            'rows'            => $rows->map(fn (PaymentReceipt $p) => [
                'id'                 => $p->id,
                'refund_date'        => $p->payment_date?->toDateString(),
                'transaction_type'   => 'Customer Payment Refund',
                'transaction_number' => $p->payment_number,
                'reference_number'   => $p->reference_number ?? '',
                'customer_id'        => $p->customer_id,
                'customer_name'      => $p->customer_name ?? '—',
                'payment_mode'       => $p->payment_mode ?? 'Cash',
                'from_account'       => $p->deposit_to ?? '',
                'currency'           => $p->currency ?? 'INR',
                'original_amount'    => (float) $p->amount_received,
                'refunded_amount'    => (float) $p->refunded_amount,
                'status'             => ucwords(str_replace('_', ' ', (string) ($p->status ?: 'refunded'))),
                'notes'              => $p->internal_notes ?? '',
            ])->values(),
        ]);
    }

    /**
     * Export Refund History report as CSV (respects optional ?columns=...).
     */
    public function exportRefundHistory(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->resolveDateWindow($request, 'all');
        $rows = $this->buildRefundHistoryQuery($request, $dateFrom, $dateTo)
            ->orderByDesc('payment_date')
            ->orderByDesc('id')
            ->get();

        $columnDefs = [
            'refund_date'        => ['Date', fn ($p) => $p->payment_date?->toDateString()],
            'transaction_number' => ['Transaction #', fn ($p) => $p->payment_number],
            'reference_number'   => ['Reference #', fn ($p) => $p->reference_number ?? ''],
            'customer_name'      => ['Customer Name', fn ($p) => $p->customer_name ?? ''],
            'payment_mode'       => ['Mode', fn ($p) => $p->payment_mode ?? ''],
            'from_account'       => ['From Account', fn ($p) => $p->deposit_to ?? ''],
            'status'             => ['Status', fn ($p) => ucwords(str_replace('_', ' ', (string) ($p->status ?: 'refunded')))],
            'refunded_amount'    => ['Amount Refunded', fn ($p) => number_format((float) $p->refunded_amount, 2, '.', '')],
        ];

        return $this->streamCustomCsv(
            $rows,
            $columnDefs,
            $request->input('columns'),
            'refund_history_report_' . now()->format('Ymd_His') . '.csv'
        );
    }

    /* =====================================================================
     * Shared Comparison & Custom CSV Export Helpers
     * ===================================================================== */

    /**
     * Build period-over-period or year-over-year comparison data for a report.
     */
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

        // If user left date_range = 'all', anchor comparison to the current month.
        $baseFrom = $dateFrom ? Carbon::parse($dateFrom)->startOfDay() : Carbon::now()->startOfMonth();
        $baseTo = $dateTo ? Carbon::parse($dateTo)->startOfDay() : Carbon::now()->endOfMonth();
        $range = $request->input('date_range', 'this_month');

        $periods = [];
        for ($i = 1; $i <= $comparePeriods; $i++) {
            if ($compareWith === 'previous_year') {
                $pFrom = $baseFrom->copy()->subYearsNoOverflow($i);
                $pTo = $baseTo->copy()->subYearsNoOverflow($i);
            } else {
                // previous_period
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
            $variancePct = $prevAmount > 0
                ? round(($variance / $prevAmount) * 100, 1)
                : ($currentAmount > 0 ? 100.0 : 0.0);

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

    /**
     * Stream a CSV respecting an optional comma-separated list of visible/ordered column keys.
     */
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

    private function buildRefundHistoryQuery(Request $request, ?string $dateFrom, ?string $dateTo)
    {
        $companyId = auth('api')->user()?->company_id;

        $query = PaymentReceipt::query()
            ->where(function ($q) {
                $q->where('refunded_amount', '>', 0)
                    ->orWhere('status', 'refunded');
            });

        if ($companyId) {
            $query->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
        }
        if ($dateFrom) {
            $query->whereDate('payment_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('payment_date', '<=', $dateTo);
        }
        if ($request->filled('customer_id')) {
            $query->where('customer_id', (int) $request->customer_id);
        }
        if ($request->filled('payment_mode') && strtolower($request->payment_mode) !== 'all') {
            $query->where('payment_mode', $request->payment_mode);
        }
        if ($request->filled('search')) {
            $s = trim($request->search);
            $query->where(function ($q) use ($s) {
                $q->where('payment_number', 'like', "%{$s}%")
                    ->orWhere('customer_name', 'like', "%{$s}%")
                    ->orWhere('reference_number', 'like', "%{$s}%");
            });
        }

        return $query;
    }
}
