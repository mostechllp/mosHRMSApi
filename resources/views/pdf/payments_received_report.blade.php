<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>{{ $payload['report']['name'] ?? 'Report' }}</title>
    <style>
        @page { margin: 22px 24px; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #1e293b; background: #fff; font-size: 9px; line-height: 1.4; }
        .header { text-align: center; margin-bottom: 14px; }
        .company-name { font-size: 10px; color: #64748b; margin-bottom: 2px; }
        .report-title { font-size: 14px; font-weight: bold; color: #0f172a; margin-bottom: 2px; }
        .report-meta { font-size: 9px; color: #64748b; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th { border-top: 1px solid #cbd5e1; border-bottom: 1px solid #cbd5e1; padding: 6px 6px; font-size: 8px; font-weight: bold; text-transform: uppercase; color: #475569; text-align: left; background: #f8fafc; }
        th.num, td.num { text-align: right; }
        td { padding: 5px 6px; border-bottom: 1px solid #f1f5f9; font-size: 8.5px; }
        tr.group-row td { background: #f1f5f9; font-weight: bold; color: #0f172a; border-top: 1px solid #cbd5e1; }
        .empty { text-align: center; color: #64748b; padding: 20px; }
    </style>
</head>
<body>
    <div class="header">
        <div class="company-name">{{ $payload['report']['company_name'] ?? 'My Company' }}</div>
        <div class="report-title">{{ $payload['report']['name'] ?? 'Payments Received Report' }}</div>
        <div class="report-meta">{{ $payload['report']['display_period'] ?? 'All Time' }}</div>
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
            @if(!empty($payload['groups']))
                @foreach($payload['groups'] as $group)
                    <tr class="group-row">
                        <td colspan="{{ count($payload['columns']) }}">
                            {{ $group['group_label'] }} ({{ $group['count'] }})
                        </td>
                    </tr>
                    @foreach($group['rows'] as $row)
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
                                        {{ number_format((float) $val, 1) }}%
                                    @elseif($format === 'number' && $val !== null)
                                        {{ is_int($val) ? $val : number_format((float) $val, 1) }}
                                    @else
                                        {{ ($val !== null && $val !== '') ? $val : '—' }}
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                @endforeach
            @elseif(!empty($payload['rows']))
                @foreach($payload['rows'] as $row)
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
                                    {{ number_format((float) $val, 1) }}%
                                @elseif($format === 'number' && $val !== null)
                                    {{ is_int($val) ? $val : number_format((float) $val, 1) }}
                                @else
                                    {{ ($val !== null && $val !== '') ? $val : '—' }}
                                @endif
                            </td>
                        @endforeach
                    </tr>
                @endforeach
            @else
                <tr>
                    <td colspan="{{ count($payload['columns']) }}" class="empty">
                        There are no transactions during the selected date range.
                    </td>
                </tr>
            @endif
        </tbody>
    </table>
</body>
</html>
