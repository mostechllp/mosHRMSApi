<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>Accounts Dashboard</title>
    <style>
        @page { margin: 28px 36px; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #1e293b; background: #fff; font-size: 10px; line-height: 1.45; }
        .header { text-align: center; margin-bottom: 18px; }
        .company-name { font-size: 11px; color: #64748b; }
        .report-title { font-size: 18px; font-weight: bold; color: #0f172a; margin: 4px 0; }
        .report-meta { font-size: 9.5px; color: #64748b; }
        h4 { font-size: 11px; color: #0f172a; margin: 14px 0 6px; border-bottom: 1px solid #cbd5e1; padding-bottom: 3px; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        th, td { padding: 6px 8px; border-bottom: 1px solid #f1f5f9; text-align: left; }
        th { background: #f8fafc; font-size: 9px; text-transform: uppercase; color: #64748b; }
        th.num, td.num { text-align: right; }
    </style>
</head>
<body>
    <div class="header">
        <div class="company-name">{{ $dashboard['company_name'] }}</div>
        <div class="report-title">Accounts Overview</div>
        <div class="report-meta">{{ $dashboard['start_date'] }} to {{ $dashboard['end_date'] }} ({{ $dashboard['base_currency'] }})</div>
    </div>

    <h4>Key Performance Indicators</h4>
    <table>
        <tr><td>Total Receivables</td><td class="num">{{ number_format($dashboard['kpis']['total_receivables'], 2) }}</td></tr>
        <tr><td>Overdue Receivable</td><td class="num">{{ number_format($dashboard['kpis']['overdue_receivable'], 2) }}</td></tr>
        <tr><td>Total Payables</td><td class="num">{{ number_format($dashboard['kpis']['total_payables'], 2) }}</td></tr>
        <tr><td>Overdue Payable</td><td class="num">{{ number_format($dashboard['kpis']['overdue_payable'], 2) }}</td></tr>
        <tr><td>Cash Position</td><td class="num">{{ number_format($dashboard['kpis']['cash_position'], 2) }}</td></tr>
        <tr><td>Net Revenue</td><td class="num">{{ number_format($dashboard['kpis']['net_revenue'], 2) }}</td></tr>
    </table>

    <h4>Invoices &amp; Bills Summary</h4>
    <table>
        <thead><tr><th>Metric</th><th class="num">Invoices</th><th class="num">Bills</th></tr></thead>
        <tbody>
            <tr><td>Paid</td><td class="num">{{ number_format($dashboard['invoices']['paid'], 2) }}</td><td class="num">{{ number_format($dashboard['bills']['paid'], 2) }}</td></tr>
            <tr><td>Outstanding</td><td class="num">{{ number_format($dashboard['invoices']['outstanding'], 2) }}</td><td class="num">{{ number_format($dashboard['bills']['outstanding'], 2) }}</td></tr>
            <tr><td>Due Soon</td><td class="num">{{ number_format($dashboard['invoices']['due_soon'], 2) }}</td><td class="num">{{ number_format($dashboard['bills']['due_soon'], 2) }}</td></tr>
            <tr><td>Overdue</td><td class="num">{{ number_format($dashboard['invoices']['overdue'], 2) }}</td><td class="num">{{ number_format($dashboard['bills']['overdue'], 2) }}</td></tr>
        </tbody>
    </table>

    <h4>Receivables Aging</h4>
    <table>
        <thead><tr><th>Bucket</th><th class="num">Amount</th></tr></thead>
        <tbody>
            @foreach($dashboard['receivables_aging']['buckets'] as $b)
                <tr><td>{{ $b['label'] }}</td><td class="num">{{ number_format($b['value'], 2) }}</td></tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
