<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Exports\AccountantReportExport;
use App\Http\Controllers\Api\ApiController;
use App\Services\Accounts\Reports\PayablesReportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PayablesReportApiController extends ApiController
{
    private const DATE_RANGE_RULE = 'nullable|in:today,yesterday,this_week,previous_week,last_week,this_month,previous_month,last_month,this_quarter,previous_quarter,last_quarter,this_year,previous_year,last_year,all,custom';

    public function __construct(private readonly PayablesReportService $service)
    {
    }

    /**
     * Shared filter dropdown options for Payables reports.
     */
    public function formOptions(): JsonResponse
    {
        return $this->success($this->service->formOptions(auth('api')->user()?->company_id));
    }

    /* ------------------------------------------------------------------
     * 1. Vendor Balance Summary
     * ------------------------------------------------------------------ */

    public function vendorBalanceSummary(Request $request): JsonResponse
    {
        return $this->success($this->service->vendorBalanceSummary(
            auth('api')->user()?->company_id,
            $this->validateVendorBalanceRequest($request)
        ));
    }

    public function exportVendorBalanceSummary(Request $request): StreamedResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->vendorBalanceSummary(auth('api')->user()?->company_id, $this->validateVendorBalanceRequest($request));

        return $this->downloadCsv($payload, 'vendor_balance_summary');
    }

    public function exportVendorBalanceSummaryExcel(Request $request): BinaryFileResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->vendorBalanceSummary(auth('api')->user()?->company_id, $this->validateVendorBalanceRequest($request));

        return $this->downloadExcel($payload, 'vendor_balance_summary');
    }

    public function exportVendorBalanceSummaryPdf(Request $request): Response
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->vendorBalanceSummary(auth('api')->user()?->company_id, $this->validateVendorBalanceRequest($request));

        return $this->downloadPdf($request, $payload, 'vendor_balance_summary');
    }

    /* ------------------------------------------------------------------
     * 2. AP Aging Summary
     * ------------------------------------------------------------------ */

    public function apAgingSummary(Request $request): JsonResponse
    {
        return $this->success($this->service->apAgingSummary(
            auth('api')->user()?->company_id,
            $this->validateAgingRequest($request)
        ));
    }

    public function exportApAgingSummary(Request $request): StreamedResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->apAgingSummary(auth('api')->user()?->company_id, $this->validateAgingRequest($request));

        return $this->downloadCsv($payload, 'ap_aging_summary');
    }

    public function exportApAgingSummaryExcel(Request $request): BinaryFileResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->apAgingSummary(auth('api')->user()?->company_id, $this->validateAgingRequest($request));

        return $this->downloadExcel($payload, 'ap_aging_summary');
    }

    public function exportApAgingSummaryPdf(Request $request): Response
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->apAgingSummary(auth('api')->user()?->company_id, $this->validateAgingRequest($request));

        return $this->downloadPdf($request, $payload, 'ap_aging_summary');
    }

    /* ------------------------------------------------------------------
     * 3. AP Aging Details
     * ------------------------------------------------------------------ */

    public function apAgingDetails(Request $request): JsonResponse
    {
        return $this->success($this->service->apAgingDetails(
            auth('api')->user()?->company_id,
            $this->validateAgingRequest($request)
        ));
    }

    public function exportApAgingDetails(Request $request): StreamedResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->apAgingDetails(auth('api')->user()?->company_id, $this->validateAgingRequest($request));

        return $this->downloadCsv($payload, 'ap_aging_details');
    }

    public function exportApAgingDetailsExcel(Request $request): BinaryFileResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->apAgingDetails(auth('api')->user()?->company_id, $this->validateAgingRequest($request));

        return $this->downloadExcel($payload, 'ap_aging_details');
    }

    public function exportApAgingDetailsPdf(Request $request): Response
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->apAgingDetails(auth('api')->user()?->company_id, $this->validateAgingRequest($request));

        return $this->downloadPdf($request, $payload, 'ap_aging_details');
    }

    /* ------------------------------------------------------------------
     * 4. Bill Details
     * ------------------------------------------------------------------ */

    public function billDetails(Request $request): JsonResponse
    {
        return $this->success($this->service->billDetails(
            auth('api')->user()?->company_id,
            $this->validateBillDetailsRequest($request)
        ));
    }

    public function exportBillDetails(Request $request): StreamedResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->billDetails(auth('api')->user()?->company_id, $this->validateBillDetailsRequest($request));

        return $this->downloadCsv($payload, 'bill_details');
    }

    public function exportBillDetailsExcel(Request $request): BinaryFileResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->billDetails(auth('api')->user()?->company_id, $this->validateBillDetailsRequest($request));

        return $this->downloadExcel($payload, 'bill_details');
    }

    public function exportBillDetailsPdf(Request $request): Response
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->billDetails(auth('api')->user()?->company_id, $this->validateBillDetailsRequest($request));

        return $this->downloadPdf($request, $payload, 'bill_details');
    }

    /* ------------------------------------------------------------------
     * 5. Vendor Credit Details
     * ------------------------------------------------------------------ */

    public function vendorCreditDetails(Request $request): JsonResponse
    {
        return $this->success($this->service->vendorCreditDetails(
            auth('api')->user()?->company_id,
            $this->validateVendorCreditRequest($request)
        ));
    }

    public function exportVendorCreditDetails(Request $request): StreamedResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->vendorCreditDetails(auth('api')->user()?->company_id, $this->validateVendorCreditRequest($request));

        return $this->downloadCsv($payload, 'vendor_credit_details');
    }

    public function exportVendorCreditDetailsExcel(Request $request): BinaryFileResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->vendorCreditDetails(auth('api')->user()?->company_id, $this->validateVendorCreditRequest($request));

        return $this->downloadExcel($payload, 'vendor_credit_details');
    }

    public function exportVendorCreditDetailsPdf(Request $request): Response
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->vendorCreditDetails(auth('api')->user()?->company_id, $this->validateVendorCreditRequest($request));

        return $this->downloadPdf($request, $payload, 'vendor_credit_details');
    }

    /* ------------------------------------------------------------------
     * 6. Payments Made
     * ------------------------------------------------------------------ */

    public function paymentsMade(Request $request): JsonResponse
    {
        return $this->success($this->service->paymentsMade(
            auth('api')->user()?->company_id,
            $this->validatePaymentsMadeRequest($request)
        ));
    }

    public function exportPaymentsMade(Request $request): StreamedResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->paymentsMade(auth('api')->user()?->company_id, $this->validatePaymentsMadeRequest($request));

        return $this->downloadCsv($payload, 'payments_made');
    }

    public function exportPaymentsMadeExcel(Request $request): BinaryFileResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->paymentsMade(auth('api')->user()?->company_id, $this->validatePaymentsMadeRequest($request));

        return $this->downloadExcel($payload, 'payments_made');
    }

    public function exportPaymentsMadePdf(Request $request): Response
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->paymentsMade(auth('api')->user()?->company_id, $this->validatePaymentsMadeRequest($request));

        return $this->downloadPdf($request, $payload, 'payments_made');
    }

    /* ------------------------------------------------------------------
     * Validation Helpers
     * ------------------------------------------------------------------ */

    private function validateVendorBalanceRequest(Request $request): array
    {
        return $request->validate([
            'date_range'        => self::DATE_RANGE_RULE,
            'date_from'         => 'nullable|date',
            'date_to'           => 'nullable|date',
            'vendor_id'         => 'nullable|integer',
            'currency'          => 'nullable|string|max:20',
            'hide_zero_balance' => 'nullable',
            'group_by'          => 'nullable|in:none,currency,status',
            'columns'           => 'nullable',
            'search'            => 'nullable|string|max:150',
            'sort_by'           => 'nullable|string|max:60',
            'sort_dir'          => 'nullable|in:asc,desc',
        ]);
    }

    private function validateAgingRequest(Request $request): array
    {
        return $request->validate([
            'as_of_date'             => 'nullable|date',
            'aging_by'               => 'nullable|in:due_date,bill_date',
            'interval_days'          => 'nullable|integer|min:1|max:180',
            'interval_count'         => 'nullable|integer|min:1|max:6',
            'include_vendor_credits' => 'nullable',
            'group_by'               => 'nullable|in:none,vendor,aging_bucket,status',
            'vendor_id'              => 'nullable|integer',
            'currency'               => 'nullable|string|max:20',
            'columns'                => 'nullable',
            'search'                 => 'nullable|string|max:150',
            'sort_by'                => 'nullable|string|max:60',
            'sort_dir'               => 'nullable|in:asc,desc',
        ]);
    }

    private function validateBillDetailsRequest(Request $request): array
    {
        return $request->validate([
            'date_range' => self::DATE_RANGE_RULE,
            'date_from'  => 'nullable|date',
            'date_to'    => 'nullable|date',
            'date_by'    => 'nullable|in:bill_date,due_date,created_at',
            'group_by'   => 'nullable|in:none,status,vendor,month',
            'vendor_id'  => 'nullable|integer',
            'status'     => 'nullable|string|max:50',
            'currency'   => 'nullable|string|max:20',
            'columns'    => 'nullable',
            'search'     => 'nullable|string|max:150',
            'sort_by'    => 'nullable|string|max:60',
            'sort_dir'   => 'nullable|in:asc,desc',
        ]);
    }

    private function validateVendorCreditRequest(Request $request): array
    {
        return $request->validate([
            'date_range' => self::DATE_RANGE_RULE,
            'date_from'  => 'nullable|date',
            'date_to'    => 'nullable|date',
            'group_by'   => 'nullable|in:none,status,vendor,month',
            'vendor_id'  => 'nullable|integer',
            'status'     => 'nullable|string|max:50',
            'currency'   => 'nullable|string|max:20',
            'columns'    => 'nullable',
            'search'     => 'nullable|string|max:150',
            'sort_by'    => 'nullable|string|max:60',
            'sort_dir'   => 'nullable|in:asc,desc',
        ]);
    }

    private function validatePaymentsMadeRequest(Request $request): array
    {
        return $request->validate([
            'date_range'   => self::DATE_RANGE_RULE,
            'date_from'    => 'nullable|date',
            'date_to'      => 'nullable|date',
            'group_by'     => 'nullable|in:none,vendor,payment_mode,paid_through,status,month',
            'vendor_id'    => 'nullable|integer',
            'status'       => 'nullable|string|max:50',
            'payment_mode' => 'nullable|string|max:80',
            'paid_through' => 'nullable|string|max:120',
            'payment_type' => 'nullable|string|max:80',
            'currency'     => 'nullable|string|max:20',
            'columns'      => 'nullable',
            'search'       => 'nullable|string|max:150',
            'sort_by'      => 'nullable|string|max:60',
            'sort_dir'     => 'nullable|in:asc,desc',
        ]);
    }

    /* ------------------------------------------------------------------
     * Export & Auth Helpers
     * ------------------------------------------------------------------ */

    private function downloadCsv(array $payload, string $slug): StreamedResponse
    {
        $headings = array_map(fn (array $col) => $col['label'], $payload['columns']);
        $keys = array_map(fn (array $col) => $col['key'], $payload['columns']);
        $fileName = "{$slug}_" . now()->format('Ymd_His') . '.csv';

        return response()->streamDownload(function () use ($payload, $headings, $keys) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $headings);

            foreach ($payload['rows'] as $row) {
                $line = [];
                foreach ($keys as $k) {
                    $line[] = $row[$k] ?? '';
                }
                fputcsv($out, $line);
            }

            fclose($out);
        }, $fileName, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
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

        $pdf = Pdf::loadView('pdf.sales_report', [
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
