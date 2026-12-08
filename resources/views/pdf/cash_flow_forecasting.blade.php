<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>{{ $report['report_name'] }}</title>
    <style>
        @page { margin: 22px 26px; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #1e293b; background: #fff; font-size: 9px; line-height: 1.4; }
        .header { text-align: center; margin-bottom: 14px; }
        .company-name { font-size: 10px; color: #64748b; margin-bottom: 3px; }
        .report-title { font-size: 16px; font-weight: bold; color: #0f172a; margin-bottom: 3px; }
        .report-meta { font-size: 9.5px; color: #64748b; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th { border-top: 1px solid #cbd5e1; border-bottom: 1px solid #cbd5e1; padding: 6px 6px; font-size: 8px; font-weight: bold; text-transform: uppercase; color: #64748b; text-align: left; background: #f8fafc; }
        th.num, td.num { text-align: right; }
        td { padding: 5px 6px; border-bottom: 1px solid #f1f5f9; }
        tr.heading td { font-weight: bold; color: #0f172a; background: #f8fafc; }
        tr.highlight td { font-weight: bold; color: #0f172a; background: #f1f5f9; }
        tr.subtotal td { font-weight: bold; color: #1e293b; background: #f8fafc; border-top: 1px solid #e2e8f0; }
        tr.grand-total td { font-weight: bold; color: #0f172a; background: #ecfdf5; border-top: 1px solid #cbd5e1; border-bottom: 1px solid #cbd5e1; }
        .footer-note { margin-top: 14px; font-size: 8.5px; color: #64748b; }
        .currency-badge { display: inline-block; background: #15803d; color: #fff; font-size: 8px; font-weight: bold; padding: 1px 5px; border-radius: 3px; margin-left: 4px; }
    </style>
</head>
<body>
    <div class="header">
        <div class="company-name">{{ $report['company_name'] }}</div>
        <div class="report-title">{{ $report['report_name'] }}</div>
        <div class="report-meta">{{ $report['display_period'] }}</div>
    </div>

    <table>
        <thead>
            <tr>
                <th>{{ $report['accountHeader'] ?? 'ACCOUNT' }}</th>
                @foreach($report['periods'] as $period)
                    <th class="num">{{ $period }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach($report['rows'] as $row)
                @php
                    $cls = !empty($row['isGrandTotal']) ? 'grand-total'
                        : (!empty($row['isSubtotal']) ? 'subtotal'
                        : (!empty($row['isHighlight']) ? 'highlight'
                        : (!empty($row['isHeading']) ? 'heading' : '')));
                @endphp
                <tr class="{{ $cls }}">
                    <td>{{ $row['label'] }}</td>
                    @if($row['values'] === null)
                        @foreach($report['periods'] as $p)
                            <td class="num"></td>
                        @endforeach
                    @else
                        @foreach($row['values'] as $val)
                            <td class="num">{{ number_format((float) $val, 2) }}</td>
                        @endforeach
                    @endif
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="footer-note">
        **Amount is displayed in your base currency <span class="currency-badge">{{ $report['base_currency'] }}</span>
    </div>
</body>
</html>
