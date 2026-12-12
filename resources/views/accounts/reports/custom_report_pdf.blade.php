<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>{{ $reportName }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #1f2937; }
        h1 { font-size: 16px; margin-bottom: 4px; color: #111827; }
        .meta { font-size: 10px; color: #6b7280; margin-bottom: 12px; }
        .notice { background: #fef3c7; border: 1px solid #f59e0b; padding: 6px 8px; margin-bottom: 10px; font-size: 10px; }
        table { width: 100%; border-collapse: collapse; }
        th { background: #1e3a5f; color: #ffffff; text-align: left; padding: 6px 8px; font-size: 10px; }
        td { border-bottom: 1px solid #e5e7eb; padding: 5px 8px; font-size: 10px; word-break: break-word; }
        tr:nth-child(even) td { background: #f9fafb; }
    </style>
</head>
<body>
    <h1>{{ $reportName }}</h1>
    <div class="meta">Generated on {{ $generatedAt }} &bull; Total Rows: {{ $totalRows }}</div>

    @if(!empty($truncated))
        <div class="notice">
            Showing first {{ count($rows) }} of {{ $totalRows }} rows in PDF. Export as XLSX or CSV for the complete dataset.
        </div>
    @endif

    <table>
        <thead>
            <tr>
                @foreach($headings as $heading)
                    <th>{{ $heading }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $row)
                <tr>
                    @foreach($row as $cell)
                        <td>{{ $cell }}</td>
                    @endforeach
                </tr>
            @empty
                <tr>
                    <td colspan="{{ max(1, count($headings)) }}">No data available.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
