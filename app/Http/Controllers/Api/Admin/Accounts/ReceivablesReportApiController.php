<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Exports\AccountantReportExport;
use App\Http\Controllers\Api\ApiController;
use App\Services\Accounts\Reports\ReceivablesReportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReceivablesReportApiController extends ApiController
{
    public function __construct(private readonly ReceivablesReportService $service)
    {
    }

    /**
     * Shared filter dropdown options for Receivables & Order Detail reports.
     */
    public function formOptions(): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        return $this->success($this->service->formOptions($companyId));
    }

    /* ------------------------------------------------------------------
     * 1. AR Aging Summary
     * ------------------------------------------------------------------ */

    public function arAgingSummary(Request $request): JsonResponse
    {
        $filters = $this->validateAgingRequest($request);

        return $this->success($this->service->arAgingSummary(auth('api')->user()?->company_id, $filters));
    }

    public function exportArAgingSummary(Request $request): StreamedResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->arAgingSummary(auth('api')->user()?->company_id, $this->validateAgingRequest($request));

        return $this->downloadCsv($payload, 'ar_aging_summary');
    }

    public function exportArAgingSummaryExcel(Request $request): BinaryFileResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->arAgingSummary(auth('api')->user()?->company_id, $this->validateAgingRequest($request));

        return $this->downloadExcel($payload, 'ar_aging_summary');
    }

    public function exportArAgingSummaryPdf(Request $request): Response
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->arAgingSummary(auth('api')->user()?->company_id, $this->validateAgingRequest($request));

        return $this->downloadPdf($request, $payload, 'ar_aging_summary', 'landscape');
    }

    /* ------------------------------------------------------------------
     * 2. AR Aging Details
     * ------------------------------------------------------------------ */

    public function arAgingDetails(Request $request): JsonResponse
    {
        $filters = $this->validateAgingRequest($request);

        return $this->success($this->service->arAgingDetails(auth('api')->user()?->company_id, $filters));
    }

    public function exportArAgingDetails(Request $request): StreamedResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->arAgingDetails(auth('api')->user()?->company_id, $this->validateAgingRequest($request));

        return $this->downloadCsv($payload, 'ar_aging_details');
    }

    public function exportArAgingDetailsExcel(Request $request): BinaryFileResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->arAgingDetails(auth('api')->user()?->company_id, $this->validateAgingRequest($request));

        return $this->downloadExcel($payload, 'ar_aging_details');
    }

    public function exportArAgingDetailsPdf(Request $request): Response
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->arAgingDetails(auth('api')->user()?->company_id, $this->validateAgingRequest($request));

        return $this->downloadPdf($request, $payload, 'ar_aging_details', 'landscape');
    }

    /* ------------------------------------------------------------------
     * 3. Invoice Details
     * ------------------------------------------------------------------ */

    public function invoiceDetails(Request $request): JsonResponse
    {
        $filters = $this->validateDetailRequest($request);

        return $this->success($this->service->invoiceDetails(auth('api')->user()?->company_id, $filters));
    }

    public function exportInvoiceDetails(Request $request): StreamedResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->invoiceDetails(auth('api')->user()?->company_id, $this->validateDetailRequest($request));

        return $this->downloadCsv($payload, 'invoice_details');
    }

    public function exportInvoiceDetailsExcel(Request $request): BinaryFileResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->invoiceDetails(auth('api')->user()?->company_id, $this->validateDetailRequest($request));

        return $this->downloadExcel($payload, 'invoice_details');
    }

    public function exportInvoiceDetailsPdf(Request $request): Response
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->invoiceDetails(auth('api')->user()?->company_id, $this->validateDetailRequest($request));

        return $this->downloadPdf($request, $payload, 'invoice_details', 'landscape');
    }

    /* ------------------------------------------------------------------
     * 4. Sales Order Details
     * ------------------------------------------------------------------ */

    public function salesOrderDetails(Request $request): JsonResponse
    {
        $filters = $this->validateDetailRequest($request);

        return $this->success($this->service->salesOrderDetails(auth('api')->user()?->company_id, $filters));
    }

    public function exportSalesOrderDetails(Request $request): StreamedResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->salesOrderDetails(auth('api')->user()?->company_id, $this->validateDetailRequest($request));

        return $this->downloadCsv($payload, 'sales_order_details');
    }

    public function exportSalesOrderDetailsExcel(Request $request): BinaryFileResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->salesOrderDetails(auth('api')->user()?->company_id, $this->validateDetailRequest($request));

        return $this->downloadExcel($payload, 'sales_order_details');
    }

    public function exportSalesOrderDetailsPdf(Request $request): Response
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->salesOrderDetails(auth('api')->user()?->company_id, $this->validateDetailRequest($request));

        return $this->downloadPdf($request, $payload, 'sales_order_details', 'landscape');
    }

    /* ------------------------------------------------------------------
     * 5. Delivery Challan Details
     * ------------------------------------------------------------------ */

    public function deliveryChallanDetails(Request $request): JsonResponse
    {
        $filters = $this->validateDetailRequest($request);

        return $this->success($this->service->deliveryChallanDetails(auth('api')->user()?->company_id, $filters));
    }

    public function exportDeliveryChallanDetails(Request $request): StreamedResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->deliveryChallanDetails(auth('api')->user()?->company_id, $this->validateDetailRequest($request));

        return $this->downloadCsv($payload, 'delivery_challan_details');
    }

    public function exportDeliveryChallanDetailsExcel(Request $request): BinaryFileResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->deliveryChallanDetails(auth('api')->user()?->company_id, $this->validateDetailRequest($request));

        return $this->downloadExcel($payload, 'delivery_challan_details');
    }

    public function exportDeliveryChallanDetailsPdf(Request $request): Response
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->deliveryChallanDetails(auth('api')->user()?->company_id, $this->validateDetailRequest($request));

        return $this->downloadPdf($request, $payload, 'delivery_challan_details', 'landscape');
    }

    /* ------------------------------------------------------------------
     * Validation & Export Helpers
     * ------------------------------------------------------------------ */

    private function validateAgingRequest(Request $request): array
    {
        return $request->validate([
            'as_of'                => 'nullable|date',
            'aging_by'             => 'nullable|in:due_date,invoice_date',
            'entities'             => 'nullable|in:invoice,credit_note,all',
            'report_by'            => 'nullable|in:customer',
            'show_by'              => 'nullable|in:outstanding_amount,invoice_count',
            'group_by'             => 'nullable|in:none,customer,aging_interval,salesperson,currency',
            'interval_count'       => 'nullable|integer|min:1|max:6',
            'interval_days'        => 'nullable|integer|min:1|max:90',
            'aging_bucket'         => 'nullable|string|max:40',
            'customer_id'          => 'nullable|integer',
            'salesperson_id'       => 'nullable|integer',
            'status'               => 'nullable|string|max:50',
            'currency'             => 'nullable|string|max:20',
            'include_zero_balance' => 'nullable|boolean',
            'columns'              => 'nullable',
            'search'               => 'nullable|string|max:150',
            'sort_by'              => 'nullable|string|max:60',
            'sort_dir'             => 'nullable|in:asc,desc',
        ]);
    }

    private function validateDetailRequest(Request $request): array
    {
        return $request->validate([
            'date_range'     => 'nullable|in:today,yesterday,this_week,previous_week,last_week,this_month,previous_month,last_month,this_quarter,previous_quarter,last_quarter,this_year,previous_year,last_year,all,custom',
            'date_from'      => 'nullable|date',
            'date_to'        => 'nullable|date|after_or_equal:date_from',
            'date_by'        => 'nullable|in:invoice_date,due_date,order_date,shipment_date,challan_date',
            'group_by'       => 'nullable|in:none,customer,status,salesperson,challan_type,month',
            'customer_id'    => 'nullable|integer',
            'salesperson_id' => 'nullable|integer',
            'status'         => 'nullable|string|max:50',
            'challan_type'   => 'nullable|string|max:100',
            'delivery_method' => 'nullable|string|max:100',
            'currency'       => 'nullable|string|max:20',
            'include_items'  => 'nullable|boolean',
            'columns'        => 'nullable',
            'search'         => 'nullable|string|max:150',
            'sort_by'        => 'nullable|string|max:60',
            'sort_dir'       => 'nullable|in:asc,desc',
        ]);
    }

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

        $pdf = Pdf::loadView('pdf.receivables_report', [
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
