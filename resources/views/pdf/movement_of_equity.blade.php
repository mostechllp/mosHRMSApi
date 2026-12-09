<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>{{ $report['report_name'] }}</title>
    <style>
        @page { margin: 24px 26px; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #1e293b; background: #fff; font-size: 9px; line-height: 1.4; }
        .header { text-align: center; margin-bottom: 14px; }
        .company-name { font-size: 10px; color: #64748b; margin-bottom: 3px; }
        .report-title { font-size: 16px; font-weight: bold; color: #0f172a; margin-bottom: 3px; }
        .report-meta { font-size: 9px; color: #64748b; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        th { border: 1px solid #cbd5e1; padding: 5px 6px; font-size: 8px; font-weight: bold; text-transform: uppercase; color: #475569; background: #f8fafc; text-align: left; word-wrap: break-word; }
        th.num, td.num { text-align: right; }
        td { padding: 5px 6px; border-bottom: 1px solid #f1f5f9; word-wrap: break-word; }
        tr.heading td { font-weight: bold; color: #0f172a; background: #f8fafc; }
        tr.total td { font-weight: bold; color: #0f172a; border-top: 1px solid #cbd5e1; background: #f8fafc; }
        tr.grand-total td { font-weight: bold; color: #0f172a; border-top: 1px solid #94a3b8; border-bottom: 2px solid #94a3b8; background: #ecfdf5; }
        .footer-note { margin-top: 14px; font-size: 8.5px; color: #64748b; }
        .currency-badge { display: inline-block; background: #15803d; color: #fff; font-size: 7.5px; font-weight: bold; padding: 1px 5px; border-radius: 3px; margin-left: 4px; }
    </style>
</head>
<body>
    <div class="header">
        <div class="company-name">{{ $report['company_name'] }}</div>
        <div class="report-title">{{ $report['report_name'] }}</div>
        <div class="report-meta">Basis: {{ $report['basis'] }} | {{ $report['display_period'] }}</div>
    </div>

    <table>
        <thead>
            <tr>
                <th rowspan="2" style="width: 18%;">ACCOUNT</th>
                @foreach($report['periods'] as $p)
                    <th colspan="2" style="text-align: center;">{{ $p['label'] }}</th>
                @endforeach
                <th rowspan="2" style="width: 14%;">ACCOUNT DESCRIPTION</th>
            </tr>
            <tr>
                @foreach($report['periods'] as $p)
                    <th class="num">TOTAL</th>
                    <th class="num">% OF COLUMN</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach($report['matrix_rows'] as $row)
                @php
                    $cls = !empty($row['isGrandTotal']) ? 'grand-total'
                        : (!empty($row['isTotal']) ? 'total'
                        : (!empty($row['isHeading']) ? 'heading' : ''));
                    $indent = (int) ($row['indent'] ?? 0) * 12;
                @endphp
                <tr class="{{ $cls }}">
                    <td style="padding-left: {{ 6 + $indent }}px;">{{ $row['label'] }}</td>
                    @foreach($report['periods'] as $p)
                        @if($row['values'] === null)
                            <td class="num"></td>
                            <td class="num"></td>
                        @else
                            @php $cell = $row['values'][$p['key']] ?? ['total' => 0, 'percent_of_column' => 0]; @endphp
                            <td class="num">{{ number_format((float) $cell['total'], 2) }}</td>
                            <td class="num">{{ number_format((float) $cell['percent_of_column'], 2) }}%</td>
                        @endif
                    @endforeach
                    <td>{{ $row['account_description'] ?? '' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="footer-note">
        **Amount is displayed in your base currency <span class="currency-badge">{{ $report['base_currency'] }}</span>
    </div>
</body>
</html>
