<?php

namespace App\Services\Accounts\ReportsHub;

use App\Exports\CustomReportExport;
use App\Models\AccountsReportDefinition;
use App\Models\AccountsReportSchedule;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;

class ScheduledReportGeneratorService
{
    public const PDF_ROW_LIMIT = 1000;

    public function __construct(
        private readonly CustomReportExecutionService $executionService,
        private readonly ReportAccessService $accessService
    ) {
    }

    /**
     * Authorize and generate the report binary attachment for a scheduled run.
     *
     * @return array{filename: string, mime: string, binary: string, report_name: string}
     */
    public function generateAttachment(AccountsReportSchedule $schedule): array
    {
        $owner = User::find($schedule->scheduled_by);
        if (!$owner || $owner->status !== 'active') {
            throw new \RuntimeException('Schedule owner is inactive or missing.');
        }

        if ($this->accessService->companyScopeId($owner->company_id) !== (int) $schedule->company_scope_id) {
            throw new \RuntimeException('Schedule owner no longer belongs to the scheduled company.');
        }

        // Bind auth('api') user for legacy controllers during headless execution, then restore cleanly.
        $previousUser = Auth::guard('api')->user();
        Auth::guard('api')->setUser($owner);

        try {
            $filters = $schedule->report_filters ?? [];

            if ($schedule->report_type === 'custom') {
                $customReport = $schedule->customReport;
                if (!$customReport || $customReport->trashed()) {
                    throw new \RuntimeException('Target custom report no longer exists.');
                }
                if (!$this->accessService->canExportCustomReport($owner, $customReport)) {
                    throw new \RuntimeException('Schedule owner no longer has export permission for this custom report.');
                }

                $reportName = $customReport->name;
                $payload = $this->executionService->runCustomReport($customReport, $schedule->company_id, $filters, true);
            } else {
                $definition = $schedule->reportDefinition ?? AccountsReportDefinition::findOrFail($schedule->report_definition_id);
                $reportName = $definition->name;
                $payload = $this->executionService->executeSystemDefinition($definition, $schedule->company_id, $filters);
            }
        } finally {
            if ($previousUser) {
                Auth::guard('api')->setUser($previousUser);
            } else {
                Auth::guard('api')->logout();
            }
        }

        return $this->renderPayloadToFormat($reportName, $payload, $schedule->file_format);
    }

    public function renderPayloadToFormat(string $reportName, array $payload, string $format): array
    {
        $slug = Str::slug($reportName ?: 'report');
        $timestamp = now()->format('Ymd_His');
        [$headings, $rows] = $this->extractTable($payload);

        if ($format === 'pdf') {
            $truncated = count($rows) > self::PDF_ROW_LIMIT;
            $pdfRows = array_slice($rows, 0, self::PDF_ROW_LIMIT);

            $binary = Pdf::loadView('accounts.reports.custom_report_pdf', [
                'reportName' => $reportName,
                'headings'   => $headings,
                'rows'       => $pdfRows,
                'truncated'  => $truncated,
                'totalRows'  => count($rows),
                'generatedAt'=> now()->toDateTimeString(),
            ])->setPaper('a4', count($headings) > 6 ? 'landscape' : 'portrait')->output();

            return [
                'filename'    => "{$slug}_{$timestamp}.pdf",
                'mime'        => 'application/pdf',
                'binary'      => $binary,
                'report_name' => $reportName,
            ];
        }

        $writerType = $format === 'csv' ? ExcelWriter::CSV : ExcelWriter::XLSX;
        $ext = $format === 'csv' ? 'csv' : 'xlsx';
        $mime = $format === 'csv'
            ? 'text/csv'
            : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

        $binary = Excel::raw(
            new CustomReportExport($rows, $headings, $reportName),
            $writerType
        );

        return [
            'filename'    => "{$slug}_{$timestamp}.{$ext}",
            'mime'        => $mime,
            'binary'      => $binary,
            'report_name' => $reportName,
        ];
    }

    private function extractTable(array $payload): array
    {
        $rawColumns = $payload['columns'] ?? [];
        $rawRows = $payload['rows'] ?? ($payload['data'] ?? []);

        if (empty($rawColumns) && !empty($rawRows) && is_array($rawRows[0] ?? null)) {
            $keys = array_keys($rawRows[0]);
            $headings = array_map(fn ($k) => ucwords(str_replace('_', ' ', (string) $k)), $keys);
        } else {
            $keys = array_map(fn ($col) => is_array($col) ? ($col['key'] ?? '') : (string) $col, $rawColumns);
            $headings = array_map(fn ($col) => is_array($col) ? ($col['label'] ?? $col['key'] ?? '') : (string) $col, $rawColumns);
        }

        $rows = [];
        foreach ($rawRows as $r) {
            if (!is_array($r)) {
                continue;
            }
            $line = [];
            foreach ($keys as $idx => $key) {
                $val = $key !== '' && array_key_exists($key, $r) ? $r[$key] : ($r[$idx] ?? '');
                $line[] = is_scalar($val) || $val === null ? (string) ($val ?? '') : json_encode($val);
            }
            $rows[] = $line;
        }

        return [$headings, $rows];
    }
}
