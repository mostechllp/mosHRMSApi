<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Exports\AccountantReportExport;
use App\Http\Controllers\Api\ApiController;
use App\Services\Accounts\Reports\PaymentReceivedReportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PaymentReceivedReportApiController extends ApiController
{
    private const DATE_RANGE_RULE = 'nullable|in:today,yesterday,this_week,previous_week,last_week,this_month,previous_month,last_month,this_quarter,previous_quarter,last_quarter,this_year,previous_year,last_year,all,custom';

    public function __construct(private readonly PaymentReceivedReportService $service)
    {
    }

    /**
     * Dropdown filter options, group-by options, and customizable column definitions.
     */
    public function formOptions(): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        return $this->success($this->service->formOptions($companyId));
    }

    /* =====================================================================
     * 1. Payments Received Report (r27)
     * ===================================================================== */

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
        $filters = $this->validatePaymentsReceivedRequest($request);

        return $this->success($this->service->paymentsReceived(auth('api')->user()?->company_id, $filters));
    }

    public function export(Request $request): StreamedResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->paymentsReceived(auth('api')->user()?->company_id, $this->validatePaymentsReceivedRequest($request));

        return $this->downloadCsv($payload, 'payments_received_report');
    }

    public function exportExcel(Request $request): BinaryFileResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->paymentsReceived(auth('api')->user()?->company_id, $this->validatePaymentsReceivedRequest($request));

        return $this->downloadExcel($payload, 'payments_received_report');
    }

    public function exportPdf(Request $request): Response
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->paymentsReceived(auth('api')->user()?->company_id, $this->validatePaymentsReceivedRequest($request));

        return $this->downloadPdf($request, $payload, 'payments_received_report');
    }

    /* =====================================================================
     * 2. Time to Get Paid Report (r28)
     * ===================================================================== */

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
        $filters = $this->validateTimeToGetPaidRequest($request);

        return $this->success($this->service->timeToGetPaid(auth('api')->user()?->company_id, $filters));
    }

    public function exportTimeToGetPaid(Request $request): StreamedResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->timeToGetPaid(auth('api')->user()?->company_id, $this->validateTimeToGetPaidRequest($request));

        return $this->downloadCsv($payload, 'time_to_get_paid_report');
    }

    public function exportTimeToGetPaidExcel(Request $request): BinaryFileResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->timeToGetPaid(auth('api')->user()?->company_id, $this->validateTimeToGetPaidRequest($request));

        return $this->downloadExcel($payload, 'time_to_get_paid_report');
    }

    public function exportTimeToGetPaidPdf(Request $request): Response
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->timeToGetPaid(auth('api')->user()?->company_id, $this->validateTimeToGetPaidRequest($request));

        return $this->downloadPdf($request, $payload, 'time_to_get_paid_report');
    }

    /* =====================================================================
     * 3. Credit Note Details Report (r29)
     * ===================================================================== */

    public function creditNoteDetails(Request $request): JsonResponse
    {
        $filters = $this->validateCreditNoteDetailsRequest($request);

        return $this->success($this->service->creditNoteDetails(auth('api')->user()?->company_id, $filters));
    }

    public function exportCreditNoteDetails(Request $request): StreamedResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->creditNoteDetails(auth('api')->user()?->company_id, $this->validateCreditNoteDetailsRequest($request));

        return $this->downloadCsv($payload, 'credit_note_details_report');
    }

    public function exportCreditNoteDetailsExcel(Request $request): BinaryFileResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->creditNoteDetails(auth('api')->user()?->company_id, $this->validateCreditNoteDetailsRequest($request));

        return $this->downloadExcel($payload, 'credit_note_details_report');
    }

    public function exportCreditNoteDetailsPdf(Request $request): Response
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->creditNoteDetails(auth('api')->user()?->company_id, $this->validateCreditNoteDetailsRequest($request));

        return $this->downloadPdf($request, $payload, 'credit_note_details_report');
    }

    /* =====================================================================
     * 4. Refund History Report (r30)
     * ===================================================================== */

    public function refundHistory(Request $request): JsonResponse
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
        $filters = $this->validateRefundHistoryRequest($request);

        return $this->success($this->service->refundHistory(auth('api')->user()?->company_id, $filters));
    }

    public function exportRefundHistory(Request $request): StreamedResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->refundHistory(auth('api')->user()?->company_id, $this->validateRefundHistoryRequest($request));

        return $this->downloadCsv($payload, 'refund_history_report');
    }

    public function exportRefundHistoryExcel(Request $request): BinaryFileResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->refundHistory(auth('api')->user()?->company_id, $this->validateRefundHistoryRequest($request));

        return $this->downloadExcel($payload, 'refund_history_report');
    }

    public function exportRefundHistoryPdf(Request $request): Response
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->refundHistory(auth('api')->user()?->company_id, $this->validateRefundHistoryRequest($request));

        return $this->downloadPdf($request, $payload, 'refund_history_report');
    }

    /* =====================================================================
     * Validators
     * ===================================================================== */

    private function validatePaymentsReceivedRequest(Request $request): array
    {
        return $request->validate([
            'date_range'       => self::DATE_RANGE_RULE,
            'date_from'        => 'nullable|date',
            'date_to'          => 'nullable|date|after_or_equal:date_from',
            'group_by'         => 'nullable|in:none,customer,payment_mode,deposit_to,status,month',
            'customer_id'      => 'nullable|integer',
            'payment_mode'     => 'nullable|string|max:100',
            'deposit_to'       => 'nullable|string|max:150',
            'status'           => 'nullable|string|max:50',
            'currency'         => 'nullable|string|max:20',
            'transaction_type' => 'nullable|in:all,invoice_payment,customer_advance',
            'columns'          => 'nullable',
            'search'           => 'nullable|string|max:150',
            'sort_by'          => 'nullable|in:payment_date,payment_number,customer_name,amount_received,base_amount,unused_amount,status',
            'sort_dir'         => 'nullable|in:asc,desc',
        ]);
    }

    private function validateTimeToGetPaidRequest(Request $request): array
    {
        return $request->validate([
            'date_range'       => self::DATE_RANGE_RULE,
            'date_from'        => 'nullable|date',
            'date_to'          => 'nullable|date|after_or_equal:date_from',
            'customer_id'      => 'nullable|integer',
            'salesperson_id'   => 'nullable|integer',
            'currency'         => 'nullable|string|max:20',
            'include_invoices' => 'nullable|boolean',
            'columns'          => 'nullable',
            'search'           => 'nullable|string|max:150',
            'sort_by'          => 'nullable|in:customer_name,average_days,total_invoices,total_amount',
            'sort_dir'         => 'nullable|in:asc,desc',
        ]);
    }

    private function validateCreditNoteDetailsRequest(Request $request): array
    {
        return $request->validate([
            'date_range'        => self::DATE_RANGE_RULE,
            'date_from'         => 'nullable|date',
            'date_to'           => 'nullable|date|after_or_equal:date_from',
            'group_by'          => 'nullable|in:none,customer,status,salesperson,month',
            'customer_id'       => 'nullable|integer',
            'salesperson_id'    => 'nullable|integer',
            'status'            => 'nullable|in:all,draft,open,closed,void',
            'currency'          => 'nullable|string|max:20',
            'only_open_balance' => 'nullable|boolean',
            'columns'           => 'nullable',
            'search'            => 'nullable|string|max:150',
            'sort_by'           => 'nullable|in:credit_note_date,credit_note_number,customer_name,total,base_total,credits_remaining,status',
            'sort_dir'          => 'nullable|in:asc,desc',
        ]);
    }

    private function validateRefundHistoryRequest(Request $request): array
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
        return $request->validate([
            'date_range'   => self::DATE_RANGE_RULE,
            'date_from'    => 'nullable|date',
            'date_to'      => 'nullable|date|after_or_equal:date_from',
            'group_by'     => 'nullable|in:none,customer,payment_mode,from_account,month',
            'customer_id'  => 'nullable|integer',
            'payment_mode' => 'nullable|string|max:100',
            'from_account' => 'nullable|string|max:150',
            'deposit_to'   => 'nullable|string|max:150',
            'currency'     => 'nullable|string|max:20',
            'columns'      => 'nullable',
            'search'       => 'nullable|string|max:150',
            'sort_by'      => 'nullable|in:refund_date,payment_date,payment_number,transaction_number,customer_name,refunded_amount,base_refunded_amount',
            'sort_dir'     => 'nullable|in:asc,desc',
        ]);
    }

    /* =====================================================================
     * Export Helpers (CSV, Excel, PDF)
     * ===================================================================== */

    private function downloadCsv(array $payload, string $slug): StreamedResponse
    {
        $headings = array_map(fn (array $col) => $col['label'], $payload['columns']);
        $keys = array_map(fn (array $col) => $col['key'], $payload['columns']);
        $formats = array_column($payload['columns'], 'format', 'key');
        $fileName = "{$slug}_" . now()->format('Ymd_His') . '.csv';

        return response()->streamDownload(function () use ($payload, $headings, $keys, $formats) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $headings);

            foreach ($payload['rows'] as $row) {
                $line = [];
                foreach ($keys as $k) {
                    $val = $row[$k] ?? '';
                    $fmt = $formats[$k] ?? 'text';
                    if ($fmt === 'currency' && $val !== '') {
                        $line[] = number_format((float) $val, 2, '.', '');
                    } elseif ($fmt === 'percent' && $val !== '') {
                        $line[] = $val . '%';
                    } else {
                        $line[] = $val;
                    }
                }
                fputcsv($out, $line);
            }

            fclose($out);
        }, $fileName, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function downloadExcel(array $payload, string $slug): BinaryFileResponse
    {
        $headings = array_map(fn (array $col) => $col['label'], $payload['columns']);
        $keys = array_map(fn (array $col) => $col['key'], $payload['columns']);

        $exportRows = array_map(function (array $row) use ($keys) {
            return array_map(fn (string $k) => $row[$k] ?? '', $keys);
        }, $payload['rows']);

        $fileName = "{$slug}_" . now()->format('Ymd_His') . '.xlsx';

        return Excel::download(
            new AccountantReportExport($exportRows, $headings, $payload['report']['name']),
            $fileName,
            ExcelWriter::XLSX
        );
    }

    private function downloadPdf(Request $request, array $payload, string $slug, string $orientation = 'landscape'): Response
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $fileName = "{$slug}_" . now()->format('Ymd_His') . '.pdf';

        $pdf = Pdf::loadView('pdf.payments_received_report', [
            'payload' => $payload,
        ])->setPaper('a4', $orientation);

        if ($request->boolean('preview')) {
            return $pdf->stream($fileName);
        }

        return $pdf->download($fileName);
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
                // Ignore invalid token fallback
            }
        }

        if (!auth('api')->check()) {
            abort(403, 'Forbidden - Access denied. Please provide a valid token.');
        }
    }
}
