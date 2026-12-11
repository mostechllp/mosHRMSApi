<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>{{ $payload['report']['name'] }}</title>
    <style>
        @page { margin: 22px 26px; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #1e293b; background: #fff; font-size: 9px; line-height: 1.4; }
        .header { text-align: center; margin-bottom: 16px; }
        .company-name { font-size: 10px; color: #64748b; margin-bottom: 3px; }
        .report-title { font-size: 15px; font-weight: bold; color: #0f172a; margin-bottom: 3px; }
        .report-meta { font-size: 9px; color: #64748b; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th { border-top: 1px solid #cbd5e1; border-bottom: 1px solid #cbd5e1; padding: 6px 7px; font-size: 8px; font-weight: bold; text-transform: uppercase; color: #475569; text-align: left; background: #f8fafc; }
        th.num, td.num { text-align: right; }
        td { padding: 5px 7px; border-bottom: 1px solid #f1f5f9; font-size: 9px; }
        tr.total-row td { border-top: 1px solid #cbd5e1; border-bottom: 2px solid #94a3b8; font-weight: bold; background: #f8fafc; }
        .empty { text-align: center; color: #64748b; padding: 20px; }
    </style>
</head>
<body>
    <div class="header">
        <div class="company-name">{{ $payload['report']['company_name'] }}</div>
        <div class="report-title">{{ $payload['report']['name'] }}</div>
        <div class="report-meta">{{ $payload['report']['display_period'] }}</div>
    </div>

    <table>
        <thead>
            <tr>
                @foreach($payload['columns'] as $col)
                    <th class="{{ ($col['align'] ?? '') === 'right' ? 'num' : '' }}">{{ $col['label'] }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse($payload['rows'] as $row)
                <tr>
                    @foreach($payload['columns'] as $col)
                        @php
                            $key = $col['key'];
                            $val = $row[$key] ?? null;
                            $isRight = ($col['align'] ?? '') === 'right';
                            $format = $col['format'] ?? 'text';
                        @endphp
                        <td class="{{ $isRight ? 'num' : '' }}">
                            @if($format === 'currency' && $val !== null)
                                {{ number_format((float) $val, 2) }}
                            @elseif($format === 'percent' && $val !== null)
                                {{ number_format((float) $val, 2) }}%
                            @elseif($format === 'number' && $val !== null)
                                {{ is_int($val) ? $val : number_format((float) $val, 2) }}
                            @else
                                {{ $val ?? '—' }}
                            @endif
                        </td>
                    @endforeach
                </tr>
            @empty
                <tr>
                    <td colspan="{{ count($payload['columns']) }}" class="empty">
                        There were no project or timesheet entries during the selected date range.
                    </td>
                </tr>
            @endforelse
        </tbody>
        @if(!empty($payload['rows']) && !empty($payload['totals_row']))
            <tfoot>
                <tr class="total-row">
                    @foreach($payload['columns'] as $index => $col)
                        @php
                            $key = $col['key'];
                            $val = $payload['totals_row'][$key] ?? ($index === 0 ? 'Total' : null);
                            $isRight = ($col['align'] ?? '') === 'right';
                            $format = $col['format'] ?? 'text';
                        @endphp
                        <td class="{{ $isRight ? 'num' : '' }}">
                            @if($index === 0 && !isset($payload['totals_row'][$key]))
                                Total
                            @elseif($format === 'currency' && $val !== null)
                                {{ number_format((float) $val, 2) }}
                            @elseif($format === 'percent' && $val !== null)
                                {{ number_format((float) $val, 2) }}%
                            @elseif($format === 'number' && $val !== null)
                                {{ is_int($val) ? $val : number_format((float) $val, 2) }}
                            @else
                                {{ $val ?? '' }}
                            @endif
                        </td>
                    @endforeach
                </tr>
            </tfoot>
        @endif
    </table>
</body>
</html>
