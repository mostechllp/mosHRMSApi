<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Exports\AccountantReportExport;
use App\Http\Controllers\Api\ApiController;
use App\Services\Accounts\Reports\RetentionReportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RetentionReportApiController extends ApiController
{
    public function __construct(private readonly RetentionReportService $service)
    {
    }

    /**
     * Filter dropdown options for Retention reports.
     */
    public function formOptions(): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        return $this->success($this->service->formOptions($companyId));
    }

    /**
     * Retention -> Renewal Failures report (Table & Chart data).
     */
    public function renewalFailures(Request $request): JsonResponse
    {
        $filters = $this->validateRenewalFailuresRequest($request);

        return $this->success($this->service->renewalFailures(auth('api')->user()?->company_id, $filters));
    }

    public function exportRenewalFailures(Request $request): StreamedResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->renewalFailures(
            auth('api')->user()?->company_id,
            $this->validateRenewalFailuresRequest($request)
        );

        return $this->downloadCsv($payload, 'renewal_failures');
    }

    public function exportRenewalFailuresExcel(Request $request): BinaryFileResponse
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->renewalFailures(
            auth('api')->user()?->company_id,
            $this->validateRenewalFailuresRequest($request)
        );

        return $this->downloadExcel($payload, 'renewal_failures');
    }

    public function exportRenewalFailuresPdf(Request $request): Response
    {
        $this->authenticateFromToken($request);
        $payload = $this->service->renewalFailures(
            auth('api')->user()?->company_id,
            $this->validateRenewalFailuresRequest($request)
        );

        return $this->downloadPdf($request, $payload, 'renewal_failures', 'landscape');
    }

    /**
     * Mark a renewal failure record as resolved.
     */
    public function resolveFailure(int $id): JsonResponse
    {
        $failure = $this->service->resolveFailure(auth('api')->user()?->company_id, $id);
        if (!$failure) {
            return $this->error('Renewal failure record not found', 404);
        }

        return $this->success($failure, 'Renewal failure marked as resolved');
    }

    private function validateRenewalFailuresRequest(Request $request): array
    {
        return $request->validate([
            'as_of'                => 'nullable|date',
            'as_of_date'           => 'nullable|date',
            'date_range'           => 'nullable|string|max:50',
            'date_from'            => 'nullable|date',
            'date_to'              => 'nullable|date',
            'customer_id'          => 'nullable|integer',
            'recurring_invoice_id' => 'nullable|integer',
            'status'               => 'nullable|string|max:30',
            'currency'             => 'nullable|string|max:12',
            'group_by'             => 'nullable|string|max:40',
            'columns'              => 'nullable',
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
