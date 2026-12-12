<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Exports\AccountantReportExport;
use App\Http\Controllers\Api\ApiController;
use App\Services\Accounts\Reports\SalesReportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SalesReportApiController extends ApiController
{
    public function __construct(private readonly SalesReportService $service)
    {
    }

    /**
     * Shared filter dropdown options for all Accounts -> Sales reports.
     */
    public function formOptions(): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        return $this->success($this->service->formOptions($companyId));
    }

    /* ------------------------------------------------------------------
     * 1. Sales by Customer
     * ------------------------------------------------------------------ */

    public function salesByCustomer(Request $request): JsonResponse
    {
        $filters = $this->validateReportRequest($request);
        $companyId = auth('api')->user()?->company_id;

        return $this->success($this->service->salesByCustomer($companyId, $filters));
    }

    public function exportSalesByCustomer(Request $request): StreamedResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->salesByCustomer(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadCsv($payload, 'sales_by_customer');
    }

    public function exportSalesByCustomerExcel(Request $request): BinaryFileResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->salesByCustomer(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadExcel($payload, 'sales_by_customer');
    }

    public function exportSalesByCustomerPdf(Request $request): Response
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->salesByCustomer(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadPdf($request, $payload, 'sales_by_customer', 'portrait');
    }

    /* ------------------------------------------------------------------
     * 2. Sales by Item
     * ------------------------------------------------------------------ */

    public function salesByItem(Request $request): JsonResponse
    {
        $filters = $this->validateReportRequest($request);
        $companyId = auth('api')->user()?->company_id;

        return $this->success($this->service->salesByItem($companyId, $filters));
    }

    public function exportSalesByItem(Request $request): StreamedResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->salesByItem(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadCsv($payload, 'sales_by_item');
    }

    public function exportSalesByItemExcel(Request $request): BinaryFileResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->salesByItem(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadExcel($payload, 'sales_by_item');
    }

    public function exportSalesByItemPdf(Request $request): Response
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->salesByItem(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadPdf($request, $payload, 'sales_by_item', 'portrait');
    }

    /* ------------------------------------------------------------------
     * 3. Sales by Salesperson
     * ------------------------------------------------------------------ */

    public function salesBySalesperson(Request $request): JsonResponse
    {
        $filters = $this->validateReportRequest($request);
        $companyId = auth('api')->user()?->company_id;

        return $this->success($this->service->salesBySalesperson($companyId, $filters));
    }

    public function exportSalesBySalesperson(Request $request): StreamedResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->salesBySalesperson(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadCsv($payload, 'sales_by_salesperson');
    }

    public function exportSalesBySalespersonExcel(Request $request): BinaryFileResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->salesBySalesperson(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadExcel($payload, 'sales_by_salesperson');
    }

    public function exportSalesBySalespersonPdf(Request $request): Response
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->salesBySalesperson(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadPdf($request, $payload, 'sales_by_salesperson', 'landscape');
    }

    /* ------------------------------------------------------------------
     * 4. Sales Summary
     * ------------------------------------------------------------------ */

    public function salesSummary(Request $request): JsonResponse
    {
        $filters = $this->validateReportRequest($request);
        $companyId = auth('api')->user()?->company_id;

        return $this->success($this->service->salesSummary($companyId, $filters));
    }

    public function exportSalesSummary(Request $request): StreamedResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->salesSummary(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadCsv($payload, 'sales_summary');
    }

    public function exportSalesSummaryExcel(Request $request): BinaryFileResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->salesSummary(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadExcel($payload, 'sales_summary');
    }

    public function exportSalesSummaryPdf(Request $request): Response
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->salesSummary(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadPdf($request, $payload, 'sales_summary', 'landscape');
    }

    /* ------------------------------------------------------------------
     * 5. Sales Channel Integrations Sync Summary
     * ------------------------------------------------------------------ */

    public function salesChannelSyncSummary(Request $request): JsonResponse
    {
        $filters = $this->validateReportRequest($request);
        $companyId = auth('api')->user()?->company_id;

        return $this->success($this->service->salesChannelSyncSummary($companyId, $filters));
    }

    public function exportSalesChannelSyncSummary(Request $request): StreamedResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->salesChannelSyncSummary(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadCsv($payload, 'sales_channel_integrations_sync_summary');
    }

    public function exportSalesChannelSyncSummaryExcel(Request $request): BinaryFileResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->salesChannelSyncSummary(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadExcel($payload, 'sales_channel_integrations_sync_summary');
    }

    public function exportSalesChannelSyncSummaryPdf(Request $request): Response
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->salesChannelSyncSummary(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadPdf($request, $payload, 'sales_channel_integrations_sync_summary', 'landscape');
    }

    /* ------------------------------------------------------------------
     * Validation & Export Helpers
     * ------------------------------------------------------------------ */

    private function validateReportRequest(Request $request): array
    {
        return $request->validate([
            'date_range'           => 'nullable|in:today,yesterday,this_week,previous_week,last_week,this_month,previous_month,last_month,this_quarter,previous_quarter,last_quarter,this_year,previous_year,last_year,all,custom',
            'date_from'            => 'nullable|date',
            'date_to'              => 'nullable|date|after_or_equal:date_from',
            'compare_with'         => 'nullable|in:none,previous_period,previous_year',
            'group_by'             => 'nullable|in:day,week,month,quarter,year',
            'customer_id'          => 'nullable|integer',
            'item_id'              => 'nullable|integer',
            'salesperson_id'       => 'nullable|integer',
            'channel_type'         => 'nullable|string|max:50',
            'status'               => 'nullable|string|max:50',
            'currency'             => 'nullable|string|max:20',
            'include_credit_notes' => 'nullable|boolean',
            'search'               => 'nullable|string|max:150',
            'sort_by'              => 'nullable|string|max:60',
            'sort_dir'             => 'nullable|in:asc,desc',
        ]);
    }

    private function downloadCsv(array $payload, string $slug): StreamedResponse
    {
        $headings = array_map(fn (array $col) => $col['label'], $payload['columns']);
        $keys = array_map(fn (array $col) => $col['key'], $payload['columns']);
        $fileName = "{$slug}_" . now()->format('Ymd_His') . '.csv';

        return response()->streamDownload(function () use ($payload, $headings, $keys) {
            $out = fopen('php://output', 'w');
            fputcsv($out, array_map([$this, 'sanitizeCsvCell'], $headings));

            foreach ($payload['rows'] as $row) {
                $line = [];
                foreach ($keys as $k) {
                    $line[] = $this->sanitizeCsvCell($row[$k] ?? '');
                }
                fputcsv($out, $line);
            }

            fclose($out);
        }, $fileName, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function sanitizeCsvCell(mixed $value): mixed
    {
        if (!is_string($value) || $value === '' || is_numeric($value)) {
            return $value;
        }
        if (preg_match('/^[=+\-@]/', $value)) {
            return "'" . $value;
        }

        return $value;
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

    private function downloadPdf(Request $request, array $payload, string $slug, string $orientation = 'portrait'): Response
    {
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
