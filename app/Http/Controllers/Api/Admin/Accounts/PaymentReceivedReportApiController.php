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
