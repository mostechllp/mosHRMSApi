<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Exports\AccountantReportExport;
use App\Http\Controllers\Api\ApiController;
use App\Services\Accounts\Reports\BankingReportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BankingReportApiController extends ApiController
{
    public function __construct(private readonly BankingReportService $service)
    {
    }

    /**
     * Shared filter dropdown options for Banking reports.
     */
    public function formOptions(): JsonResponse
    {
        return $this->success($this->service->formOptions(auth('api')->user()?->company_id));
    }

    /* ------------------------------------------------------------------
     * Reconciliation Status
     * ------------------------------------------------------------------ */

    public function reconciliationStatus(Request $request): JsonResponse
    {
        return $this->success($this->service->reconciliationStatus(
            auth('api')->user()?->company_id,
            $this->validateReportRequest($request)
        ));
    }

    public function exportReconciliationStatus(Request $request): StreamedResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->reconciliationStatus(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadCsv($payload, 'reconciliation_status');
    }

    public function exportReconciliationStatusExcel(Request $request): BinaryFileResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->reconciliationStatus(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadExcel($payload, 'reconciliation_status');
    }

    public function exportReconciliationStatusPdf(Request $request): Response
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->reconciliationStatus(auth('api')->user()?->company_id, $this->validateReportRequest($request));

        return $this->downloadPdf($request, $payload, 'reconciliation_status', 'landscape');
    }

    /* ------------------------------------------------------------------
     * Validation & Export Helpers
     * ------------------------------------------------------------------ */

    private function validateReportRequest(Request $request): array
    {
        return $request->validate([
            'date_range'       => 'nullable|in:today,yesterday,this_week,previous_week,last_week,this_month,previous_month,last_month,this_quarter,previous_quarter,last_quarter,this_year,previous_year,last_year,all,custom',
            'date_from'        => 'nullable|date',
            'date_to'          => 'nullable|date|after_or_equal:date_from',
            'view'             => 'nullable|in:summary,transactions',
            'bank_account_id'  => 'nullable|integer',
            'status'           => 'nullable|string|max:50',
            'transaction_type' => 'nullable|in:debit,credit,all',
            'currency'         => 'nullable|string|max:20',
            'search'           => 'nullable|string|max:150',
            'sort_by'          => 'nullable|string|max:60',
            'sort_dir'         => 'nullable|in:asc,desc',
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
        $fileName = "{$slug}_" . now()->format('Ymd_His') . '.pdf';

        $pdf = Pdf::loadView('pdf.banking_report', [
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
