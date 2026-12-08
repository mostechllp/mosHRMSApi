<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>{{ $report['report_name'] }}</title>
    <style>
        @page { margin: 24px 30px; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #1e293b; background: #fff; font-size: 9.5px; line-height: 1.4; }
        .header { text-align: center; margin-bottom: 18px; }
        .company-name { font-size: 10.5px; color: #64748b; margin-bottom: 3px; }
        .report-title { font-size: 16px; font-weight: bold; color: #0f172a; margin-bottom: 3px; }
        .report-meta { font-size: 9.5px; color: #64748b; line-height: 1.45; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th { border-top: 1px solid #cbd5e1; border-bottom: 1px solid #cbd5e1; padding: 7px 8px; font-size: 8.5px; font-weight: bold; text-transform: uppercase; color: #64748b; text-align: left; background: #f8fafc; }
        th.num, td.num { text-align: right; }
        td { padding: 6px 8px; border-bottom: 1px solid #f1f5f9; font-size: 9.5px; }
        tr.heading-row td { font-weight: bold; color: #0f172a; padding-top: 10px; background: #f8fafc; }
        tr.indent-row td:first-child { padding-left: 20px; color: #334155; }
        tr.total-row td { font-weight: bold; color: #0f172a; background: #f8fafc; border-top: 1px solid #cbd5e1; border-bottom: 1px solid #cbd5e1; }
        .footer-note { margin-top: 14px; font-size: 8.5px; color: #64748b; }
        .currency-badge { display: inline-block; background: #15803d; color: #fff; font-size: 8px; font-weight: bold; padding: 1px 5px; border-radius: 3px; margin-left: 4px; }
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
                @foreach($report['columns'] as $col)
                    <th class="{{ ($col['align'] ?? '') === 'right' ? 'num' : '' }}">{{ $col['label'] }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse($report['rows'] as $row)
                @php
                    $classes = [];
                    if (!empty($row['isHeading'])) $classes[] = 'heading-row';
                    if (!empty($row['indent'])) $classes[] = 'indent-row';
                    if (!empty($row['isTotal'])) $classes[] = 'total-row';
                @endphp
                <tr class="{{ implode(' ', $classes) }}">
                    @foreach($report['columns'] as $col)
                        @php
                            $key = $col['key'];
                            $val = $row[$key] ?? null;
                            $isRight = ($col['align'] ?? '') === 'right';
                            $isCurrency = ($col['format'] ?? '') === 'currency';
                        @endphp
                        <td class="{{ $isRight ? 'num' : '' }}">
                            @if($isCurrency)
                                @if($val === null)
                                    {{ '' }}
                                @elseif((float) $val < 0)
                                    ({{ number_format(abs((float) $val), 2) }})
                                @else
                                    {{ number_format((float) $val, 2) }}
                                @endif
                            @else
                                {{ $val ?? '' }}
                            @endif
                        </td>
                    @endforeach
                </tr>
            @empty
                <tr>
                    <td colspan="{{ count($report['columns']) }}" style="text-align: center; color: #64748b; padding: 20px;">
                        There are no transactions during the selected date range.
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>

    @if(!empty($report['footer_note']))
        <div class="footer-note">
            {{ $report['footer_note'] }} <span class="currency-badge">{{ $report['base_currency'] }}</span>
        </div>
    @endif
</body>
</html>
