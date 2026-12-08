<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>{{ $report['report_name'] }}</title>
    <style>
        @page { margin: 28px 36px; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #1e293b; background: #fff; font-size: 10px; line-height: 1.45; }
        .header { text-align: center; margin-bottom: 20px; }
        .company-name { font-size: 11px; color: #64748b; margin-bottom: 4px; }
        .report-title { font-size: 17px; font-weight: bold; color: #0f172a; margin-bottom: 4px; }
        .report-meta { font-size: 9.5px; color: #64748b; line-height: 1.5; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th { border-top: 1px solid #cbd5e1; border-bottom: 1px solid #cbd5e1; padding: 7px 9px; font-size: 9px; font-weight: bold; text-transform: uppercase; color: #64748b; text-align: left; background: #f8fafc; }
        th.num, td.num { text-align: right; }
        th.center, td.center { text-align: center; }
        td { padding: 6px 9px; border-bottom: 1px solid #f1f5f9; font-size: 10px; }
        tr.heading td { font-weight: bold; color: #0f172a; background: #f8fafc; }
        tr.total td { font-weight: bold; color: #0f172a; background: #f8fafc; border-top: 1px solid #e2e8f0; }
        tr.grand-total td { font-weight: bold; color: #0f172a; background: #ecfdf5; border-top: 1px solid #cbd5e1; border-bottom: 1px solid #cbd5e1; }
        td.indent-1 { padding-left: 24px; color: #334155; }
        td.indent-2 { padding-left: 40px; color: #475569; }
        .footer-note { margin-top: 16px; font-size: 9px; color: #64748b; }
        .currency-badge { display: inline-block; background: #15803d; color: #fff; font-size: 8px; font-weight: bold; padding: 1px 5px; border-radius: 3px; margin-left: 4px; }
    </style>
</head>
<body>
    <div class="header">
        <div class="company-name">{{ $report['company_name'] }}</div>
        <div class="report-title">{{ $report['report_name'] }}</div>
        <div class="report-meta">
            @if(!empty($report['subtitle'])){{ $report['subtitle'] }}<br>@endif
            {{ $report['display_period'] }}
            @if(!empty($report['comparison_period']))<br>Compared with: {{ $report['comparison_period'] }}@endif
        </div>
    </div>

    <table>
        <thead>
            <tr>
                <th>{{ $report['columns'][0] ?? 'PARTICULARS' }}</th>
                <th class="center">{{ $report['columns'][1] ?? 'NOTE NO.' }}</th>
                <th class="num">{{ $report['columns'][2] ?? 'CURRENT' }}</th>
                <th class="num">{{ $report['columns'][3] ?? 'PREVIOUS' }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach($report['rows'] as $row)
                @php
                    $cls = !empty($row['isGrandTotal']) ? 'grand-total'
                        : (!empty($row['isTotal']) ? 'total'
                        : (!empty($row['isHeading']) || !empty($row['isSection']) ? 'heading' : ''));
                    $indent = !empty($row['indent']) ? ($row['indent'] === 2 ? 'indent-2' : 'indent-1') : '';
                @endphp
                <tr class="{{ $cls }}">
                    <td class="{{ $indent }}">{{ $row['label'] }}</td>
                    <td class="center">{{ $row['note'] ?? '' }}</td>
                    <td class="num">{{ $row['current'] !== null ? number_format((float) $row['current'], 2) : '' }}</td>
                    <td class="num">{{ $row['previous'] !== null ? number_format((float) $row['previous'], 2) : '' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="footer-note">
        **Amount is displayed in your base currency <span class="currency-badge">{{ $report['base_currency'] }}</span>
    </div>
</body>
</html>
