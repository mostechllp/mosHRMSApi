<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>{{ $report['report_name'] }}</title>
    <style>
        @page { margin: 28px 36px; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #1e293b; background: #fff; font-size: 10.5px; line-height: 1.45; }
        .header { text-align: center; margin-bottom: 20px; }
        .company-name { font-size: 11px; color: #64748b; margin-bottom: 4px; }
        .report-title { font-size: 18px; font-weight: bold; color: #0f172a; margin-bottom: 4px; }
        .report-meta { font-size: 10px; color: #64748b; line-height: 1.5; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th { border-top: 1px solid #cbd5e1; border-bottom: 1px solid #cbd5e1; padding: 8px 10px; font-size: 9.5px; font-weight: bold; text-transform: uppercase; color: #64748b; text-align: left; background: #f8fafc; }
        th.num, td.num { text-align: right; }
        td { padding: 6px 10px; border-bottom: 1px solid #f1f5f9; font-size: 10.5px; }
        tr.heading td { font-weight: bold; color: #0f172a; }
        tr.total td { font-weight: bold; color: #0f172a; background: #f8fafc; border-top: 1px solid #e2e8f0; }
        tr.grand-total td { font-weight: bold; color: #0f172a; background: #ecfdf5; border-top: 1px solid #cbd5e1; border-bottom: 1px solid #cbd5e1; }
        td.indent-1 { padding-left: 22px; }
        td.indent-2 { padding-left: 36px; }
        td.indent-3 { padding-left: 50px; }
        td.indent-4 { padding-left: 64px; }
        .footer-note { margin-top: 16px; font-size: 9.5px; color: #64748b; }
        .currency-badge { display: inline-block; background: #15803d; color: #fff; font-size: 8.5px; font-weight: bold; padding: 1px 5px; border-radius: 3px; margin-left: 4px; }
    </style>
</head>
<body>
    <div class="header">
        <div class="company-name">{{ $report['company_name'] }}</div>
        <div class="report-title">{{ $report['report_name'] }}</div>
        <div class="report-meta">
            Basis: {{ $report['basis'] }}<br>
            {{ $report['display_period'] }}
        </div>
    </div>

    <table>
        <thead>
            <tr>
                <th>ACCOUNT</th>
                <th class="num">TOTAL</th>
            </tr>
        </thead>
        <tbody>
            @foreach($report['flatRows'] as $row)
                @php
                    $cls = !empty($row['isGrandTotal']) ? 'grand-total'
                        : (!empty($row['isTotal']) ? 'total'
                        : (!empty($row['isHeading']) ? 'heading' : ''));
                    $indentLvl = (int) ($row['indent'] ?? 0);
                    $indentCls = $indentLvl > 0 ? 'indent-' . min(4, $indentLvl) : '';
                @endphp
                <tr class="{{ $cls }}">
                    <td class="{{ $indentCls }}">{{ $row['label'] }}</td>
                    <td class="num">{{ $row['amount'] !== null ? number_format((float) $row['amount'], 2) : '' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="footer-note">
        **Amount is displayed in your base currency <span class="currency-badge">{{ $report['base_currency'] }}</span>
    </div>
</body>
</html>
