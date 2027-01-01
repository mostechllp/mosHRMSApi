<?php

namespace App\Modules\Subscriptions\Http\Controllers;

use Symfony\Component\HttpFoundation\StreamedResponse;

trait ExportsCsv
{
    private function csv(string $filename, array $headings, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($headings, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // lets Excel read UTF-8
            fputcsv($out, $headings, ',', '"', '');
            foreach ($rows as $row) {
                // Stop spreadsheet apps running typed-in text as a formula.
                fputcsv($out, array_map(
                    fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v,
                    $row,
                ), ',', '"', '');
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function localDate($timestamp): ?string
    {
        return $timestamp?->copy()->setTimezone(config('subscriptions.timezone'))->toDateString();
    }
}
