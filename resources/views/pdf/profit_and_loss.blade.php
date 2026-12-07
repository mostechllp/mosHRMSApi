<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>Profit and Loss</title>
    <style>
        @page { margin: 28px 36px; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #1e293b; background: #fff; font-size: 10.5px; line-height: 1.45; }
        .header { text-align: center; margin-bottom: 22px; }
        .company-name { font-size: 11px; color: #64748b; margin-bottom: 4px; }
        .report-title { font-size: 18px; font-weight: bold; color: #0f172a; margin-bottom: 4px; }
        .report-meta { font-size: 10px; color: #64748b; line-height: 1.5; }
        table { width: 100%; border-collapse: collapse; margin-top: 12px; }
        th { border-top: 1px solid #cbd5e1; border-bottom: 1px solid #cbd5e1; padding: 8px 10px; font-size: 9.5px; font-weight: bold; text-transform: uppercase; color: #64748b; text-align: left; background: #f8fafc; }
        th.num, td.num { text-align: right; }
        td { padding: 7px 10px; border-bottom: 1px solid #f1f5f9; font-size: 10.5px; }
        tr.section-header td { font-weight: bold; color: #0f172a; padding-top: 12px; background: #ffffff; }
        tr.account-row td:first-child { padding-left: 24px; color: #334155; }
        tr.section-total td { color: #1e293b; border-bottom: 1px solid #e2e8f0; }
        tr.summary-row td { font-weight: bold; color: #0f172a; background: #f8fafc; border-top: 1px solid #cbd5e1; border-bottom: 1px solid #cbd5e1; }
        .footer-note { margin-top: 18px; font-size: 9.5px; color: #64748b; }
        .currency-badge { display: inline-block; background: #15803d; color: #fff; font-size: 8.5px; font-weight: bold; padding: 1px 5px; border-radius: 3px; margin-left: 4px; }
    </style>
</head>
<body>
    <div class="header">
        <div class="company-name">{{ $report['company_name'] }}</div>
        <div class="report-title">Profit and Loss</div>
        <div class="report-meta">
            Basis: {{ $report['basis'] }}<br>
            {{ $report['display_period'] }}
            @if(!empty($report['comparison_period']))
                <br>Compared with: {{ $report['comparison_period'] }}
            @endif
        </div>
    </div>

    <table>
        <thead>
            <tr>
                @foreach($report['columns'] as $col)
                    <th class="{{ $col['key'] === 'account' ? '' : 'num' }}">{{ $col['label'] }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach($report['rows'] as $row)
                @php
                    $rowClass = match($row['type']) {
                        'section_header' => 'section-header',
                        'account_row'    => 'account-row',
                        'section_total'  => 'section-total',
                        'summary_row'    => 'summary-row',
                        default          => '',
                    };
                @endphp
                <tr class="{{ $rowClass }}">
                    @foreach($report['columns'] as $col)
                        @php $key = $col['key']; @endphp
                        @if($key === 'account')
                            <td>{{ $row['label'] }}</td>
                        @elseif($row['type'] === 'section_header')
                            <td class="num"></td>
                        @elseif($key === 'total')
                            <td class="num">{{ number_format((float) ($row['total'] ?? 0), 2) }}</td>
                        @elseif($key === 'previous_total')
                            <td class="num">{{ $row['previous_total'] !== null ? number_format((float) $row['previous_total'], 2) : '-' }}</td>
                        @elseif($key === 'variance')
                            <td class="num">{{ $row['variance'] !== null ? number_format((float) $row['variance'], 2) : '-' }}</td>
                        @elseif($key === 'variance_percent')
                            <td class="num">{{ $row['variance_percent'] !== null ? number_format((float) $row['variance_percent'], 2) . '%' : '-' }}</td>
                        @elseif($key === 'percentage_of_income')
                            <td class="num">{{ $row['percentage_of_income'] !== null ? number_format((float) $row['percentage_of_income'], 2) . '%' : '-' }}</td>
                        @else
                            <td class="num">-</td>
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
