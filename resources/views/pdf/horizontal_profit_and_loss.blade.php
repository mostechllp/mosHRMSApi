<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>{{ $report['report_name'] }}</title>
    <style>
        @page { margin: 24px 28px; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #1e293b; background: #fff; font-size: 9.5px; line-height: 1.4; }
        .header { text-align: center; margin-bottom: 16px; }
        .company-name { font-size: 10.5px; color: #64748b; margin-bottom: 3px; }
        .report-title { font-size: 16px; font-weight: bold; color: #0f172a; margin-bottom: 3px; }
        .report-meta { font-size: 9.5px; color: #64748b; }
        table.layout { width: 100%; border-collapse: separate; border-spacing: 12px 0; }
        td.col-pane { width: 50%; vertical-align: top; }
        table.inner { width: 100%; border-collapse: collapse; }
        table.inner th { border-top: 1px solid #cbd5e1; border-bottom: 1px solid #cbd5e1; padding: 6px 8px; font-size: 8.5px; text-transform: uppercase; color: #64748b; background: #f8fafc; text-align: left; }
        table.inner th.num, table.inner td.num { text-align: right; }
        table.inner td { padding: 5px 8px; border-bottom: 1px solid #f1f5f9; }
        tr.heading td { font-weight: bold; color: #0f172a; background: #f8fafc; }
        tr.subtotal td { font-weight: bold; color: #1e293b; background: #f8fafc; border-top: 1px solid #e2e8f0; }
        tr.total td { font-weight: bold; color: #0f172a; background: #ecfdf5; border-top: 1px solid #cbd5e1; border-bottom: 1px solid #cbd5e1; }
        tfoot tr td { font-weight: bold; color: #0f172a; background: #f1f5f9; border-top: 1px solid #cbd5e1; border-bottom: 1px solid #cbd5e1; }
        .footer-note { margin-top: 14px; font-size: 9px; color: #64748b; }
        .currency-badge { display: inline-block; background: #15803d; color: #fff; font-size: 8px; font-weight: bold; padding: 1px 5px; border-radius: 3px; margin-left: 4px; }
    </style>
</head>
<body>
    <div class="header">
        <div class="company-name">{{ $report['company_name'] }}</div>
        <div class="report-title">{{ $report['report_name'] }}</div>
        <div class="report-meta">{{ $report['display_period'] }} | Basis: {{ $report['basis'] }}</div>
    </div>

    <table class="layout">
        <tr>
            @foreach([
                ['header' => $report['leftHeader'], 'rows' => $report['leftRows'], 'total' => $report['leftTotal']],
                ['header' => $report['rightHeader'], 'rows' => $report['rightRows'], 'total' => $report['rightTotal']],
            ] as $side)
                <td class="col-pane">
                    <table class="inner">
                        <thead>
                            <tr>
                                <th>{{ $side['header'] }}</th>
                                <th class="num">Amount</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($side['rows'] as $row)
                                @php
                                    $cls = !empty($row['isTotal']) ? 'total'
                                        : (!empty($row['isSubtotal']) ? 'subtotal'
                                        : (!empty($row['isHeading']) ? 'heading' : ''));
                                    $indent = (int) ($row['indent'] ?? 0) * 14;
                                @endphp
                                <tr class="{{ $cls }}">
                                    <td style="padding-left: {{ 8 + $indent }}px;">{{ $row['label'] }}</td>
                                    <td class="num">{{ $row['amount'] !== null ? number_format((float) $row['amount'], 2) : '' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr>
                                <td>Total</td>
                                <td class="num">{{ number_format((float) ($side['total'] ?? 0), 2) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </td>
            @endforeach
        </tr>
    </table>

    <div class="footer-note">
        **Amount is displayed in your base currency <span class="currency-badge">{{ $report['base_currency'] }}</span>
    </div>
</body>
</html>
