<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>{{ $report['report_name'] }}</title>
    <style>
        @page { margin: 28px 32px; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #1e293b; background: #fff; font-size: 10px; line-height: 1.4; }
        .header { text-align: center; margin-bottom: 18px; }
        .company-name { font-size: 10.5px; color: #64748b; margin-bottom: 3px; }
        .report-title { font-size: 16px; font-weight: bold; color: #0f172a; margin-bottom: 3px; }
        .report-meta { font-size: 9.5px; color: #64748b; }
        table.kpi { width: 100%; border-collapse: separate; border-spacing: 6px 0; margin-bottom: 16px; }
        table.kpi td { border: 1px solid #e2e8f0; border-radius: 4px; padding: 8px 10px; background: #f8fafc; width: 20%; }
        .kpi-label { font-size: 8px; color: #64748b; text-transform: uppercase; margin-bottom: 4px; }
        .kpi-val { font-size: 13px; font-weight: bold; color: #0f172a; }
        table.data { width: 100%; border-collapse: collapse; }
        table.data th { border-top: 1px solid #cbd5e1; border-bottom: 1px solid #cbd5e1; padding: 7px 9px; font-size: 8.5px; text-transform: uppercase; color: #64748b; background: #f8fafc; text-align: left; }
        table.data th.num, table.data td.num { text-align: right; }
        table.data td { padding: 6px 9px; border-bottom: 1px solid #f1f5f9; }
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

    @if(!empty($report['summaryStats']))
        <table class="kpi">
            <tr>
                @foreach($report['summaryStats'] as $stat)
                    <td>
                        <div class="kpi-label">{{ $stat['label'] }}</div>
                        <div class="kpi-val">{{ $stat['value'] }}</div>
                    </td>
                @endforeach
            </tr>
        </table>
    @endif

    <table class="data">
        <thead>
            <tr>
                @foreach($report['columns'] as $col)
                    <th class="{{ ($col['align'] ?? '') === 'right' ? 'num' : '' }}">{{ $col['label'] }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach($report['rows'] as $row)
                <tr>
                    @foreach($report['columns'] as $col)
                        @php
                            $val = $row[$col['key']] ?? '';
                            $fmt = $col['format'] ?? 'text';
                        @endphp
                        @if($fmt === 'currency')
                            <td class="num">{{ $report['currency_symbol'] }}{{ number_format((float) $val, 2) }}</td>
                        @elseif($fmt === 'percent')
                            <td class="num">{{ number_format((float) $val, 2) }}%</td>
                        @elseif($fmt === 'number')
                            <td class="num">{{ number_format((float) $val, 2) }}</td>
                        @else
                            <td>{{ $val }}</td>
                        @endif
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="footer-note">
        **Amount is displayed in your base currency <span class="currency-badge">{{ $report['base_currency'] }}</span>
    </div>
</body>
</html>
