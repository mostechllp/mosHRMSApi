<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Exports\AccountantReportExport;
use App\Http\Controllers\Api\ApiController;
use App\Services\Accounts\Reports\PurchasesExpensesReportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PurchasesExpensesReportApiController extends ApiController
{
    public function __construct(private readonly PurchasesExpensesReportService $service)
    {
    }

    /**
     * Shared filter dropdown options for Purchases and Expenses reports.
     */
    public function formOptions(): JsonResponse
    {
        return $this->success($this->service->formOptions(auth('api')->user()?->company_id));
    }

    /* ------------------------------------------------------------------
     * 1. Purchases by Vendor
     * ------------------------------------------------------------------ */

    public function purchasesByVendor(Request $request): JsonResponse
    {
        return $this->success($this->service->purchasesByVendor(
            auth('api')->user()?->company_id,
            $this->validateReportRequest($request)
        ));
    }

    public function exportPurchasesByVendor(Request $request): StreamedResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->purchasesByVendor(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadCsv($payload, 'purchases_by_vendor');
    }

    public function exportPurchasesByVendorExcel(Request $request): BinaryFileResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->purchasesByVendor(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadExcel($payload, 'purchases_by_vendor');
    }

    public function exportPurchasesByVendorPdf(Request $request): Response
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->purchasesByVendor(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadPdf($request, $payload, 'purchases_by_vendor', 'landscape');
    }

    /* ------------------------------------------------------------------
     * 2. Purchases by Item
     * ------------------------------------------------------------------ */

    public function purchasesByItem(Request $request): JsonResponse
    {
        return $this->success($this->service->purchasesByItem(
            auth('api')->user()?->company_id,
            $this->validateReportRequest($request)
        ));
    }

    public function exportPurchasesByItem(Request $request): StreamedResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->purchasesByItem(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadCsv($payload, 'purchases_by_item');
    }

    public function exportPurchasesByItemExcel(Request $request): BinaryFileResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->purchasesByItem(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadExcel($payload, 'purchases_by_item');
    }

    public function exportPurchasesByItemPdf(Request $request): Response
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->purchasesByItem(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadPdf($request, $payload, 'purchases_by_item', 'portrait');
    }

    /* ------------------------------------------------------------------
     * 3. Expense Details
     * ------------------------------------------------------------------ */

    public function expenseDetails(Request $request): JsonResponse
    {
        return $this->success($this->service->expenseDetails(
            auth('api')->user()?->company_id,
            $this->validateReportRequest($request)
        ));
    }

    public function exportExpenseDetails(Request $request): StreamedResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->expenseDetails(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadCsv($payload, 'expense_details');
    }

    public function exportExpenseDetailsExcel(Request $request): BinaryFileResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->expenseDetails(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadExcel($payload, 'expense_details');
    }

    public function exportExpenseDetailsPdf(Request $request): Response
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->expenseDetails(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadPdf($request, $payload, 'expense_details', 'landscape');
    }

    /* ------------------------------------------------------------------
     * 4. Expenses by Category
     * ------------------------------------------------------------------ */

    public function expensesByCategory(Request $request): JsonResponse
    {
        return $this->success($this->service->expensesByCategory(
            auth('api')->user()?->company_id,
            $this->validateReportRequest($request)
        ));
    }

    public function exportExpensesByCategory(Request $request): StreamedResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->expensesByCategory(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadCsv($payload, 'expenses_by_category');
    }

    public function exportExpensesByCategoryExcel(Request $request): BinaryFileResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->expensesByCategory(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadExcel($payload, 'expenses_by_category');
    }

    public function exportExpensesByCategoryPdf(Request $request): Response
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->expensesByCategory(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadPdf($request, $payload, 'expenses_by_category', 'portrait');
    }

    /* ------------------------------------------------------------------
     * Validation & Export Helpers
     * ------------------------------------------------------------------ */

    private function validateReportRequest(Request $request): array
    {
        return $request->validate([
            'date_range'      => 'nullable|in:today,yesterday,this_week,previous_week,last_week,this_month,previous_month,last_month,this_quarter,previous_quarter,last_quarter,this_year,previous_year,last_year,all,custom',
            'date_from'       => 'nullable|date',
            'date_to'         => 'nullable|date|after_or_equal:date_from',
            'compare_with'    => 'nullable|in:none,previous_period,previous_year',
            'filter_by'       => 'nullable|in:expenses_only,all_transactions',
            'vendor_id'       => 'nullable|integer',
            'customer_id'     => 'nullable|integer',
            'item_id'         => 'nullable|integer',
            'expense_account' => 'nullable|string|max:150',
            'paid_through'    => 'nullable|string|max:150',
            'status'          => 'nullable|string|max:50',
            'currency'        => 'nullable|string|max:20',
            'search'          => 'nullable|string|max:150',
            'sort_by'         => 'nullable|string|max:60',
            'sort_dir'        => 'nullable|in:asc,desc',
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

    private function downloadPdf(Request $request, array $payload, string $slug, string $orientation = 'portrait'): Response
    {
        $fileName = "{$slug}_" . now()->format('Ymd_His') . '.pdf';

        $pdf = Pdf::loadView('pdf.purchases_expenses_report', [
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
