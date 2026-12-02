<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>Expense #{{ $expense->id }}</title>
    <style>
        @page { margin: 25px 30px; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #1e293b; background: #fff; margin: 0; padding: 0; font-size: 10px; line-height: 1.45; }
        table { width: 100%; border-collapse: collapse; }
        .doc-title { font-size: 22px; font-weight: bold; color: #0f172a; text-transform: uppercase; letter-spacing: 1px; text-align: right; }
        .doc-number { font-size: 12px; font-weight: bold; color: #059669; text-align: right; margin-top: 2px; }
        .status-badge { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 9px; font-weight: bold; text-transform: uppercase; background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; margin-top: 4px; }
        .divider { border-top: 1px solid #e2e8f0; margin: 14px 0; }
        .section-label { font-size: 9px; font-weight: bold; text-transform: uppercase; color: #64748b; margin-bottom: 4px; }
        .meta-table td { padding: 4px 0; font-size: 10px; }
        .meta-label { color: #64748b; width: 130px; }
        .items-table { margin-top: 14px; }
        .items-table th { background-color: #1e3a5f; color: #ffffff; padding: 7px 8px; font-size: 9.5px; text-align: left; }
        .items-table td { padding: 7px 8px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
        .text-right { text-align: right; }
        .amount-box { margin-top: 16px; padding: 12px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 4px; text-align: right; }
    </style>
</head>
<body>
    <table>
        <tr>
            <td style="width: 55%; vertical-align: top;">
                <div style="font-size: 18px; font-weight: bold; color: #059669;">EXPENSE RECEIPT</div>
                <div style="font-size: 10px; color: #64748b; margin-top: 2px;">{{ $expense->expense_account }}</div>
            </td>
            <td style="width: 45%; text-align: right; vertical-align: top;">
                <div class="doc-title">EXPENSE</div>
                <div class="doc-number">#{{ $expense->id }}</div>
                <div><span class="status-badge">{{ $expense->status }}</span></div>
            </td>
        </tr>
    </table>

    <div class="divider"></div>

    <table class="meta-table">
        <tr>
            <td class="meta-label">Date:</td>
            <td><strong>{{ $expense->expense_date ? $expense->expense_date->format('d M Y') : '-' }}</strong></td>
            <td class="meta-label">Paid Through:</td>
            <td>{{ $expense->paid_through ?? 'Undeposited Funds' }}</td>
        </tr>
        <tr>
            <td class="meta-label">Vendor:</td>
            <td>{{ $expense->vendor_name ?: '-' }}</td>
            <td class="meta-label">Billable:</td>
            <td>{{ $expense->is_billable ? 'Yes' : 'No' }}</td>
        </tr>
        @if($expense->customer_name)
            <tr>
                <td class="meta-label">Customer:</td>
                <td>{{ $expense->customer_name }}</td>
                <td class="meta-label">Invoice #:</td>
                <td>{{ $expense->invoice_number ?: '-' }}</td>
            </tr>
        @endif
        @if($expense->expense_type === 'mileage')
            <tr>
                <td class="meta-label">Distance:</td>
                <td>{{ $expense->distance }} km</td>
                <td class="meta-label">Rate / km:</td>
                <td>{{ $expense->currency }} {{ number_format((float) $expense->rate_per_km, 2) }}</td>
            </tr>
        @endif
    </table>

    @if($expense->items->count() > 0)
        <table class="items-table">
            <thead>
                <tr>
                    <th>Expense Account</th>
                    <th>Description</th>
                    <th class="text-right" style="width: 100px;">Amount</th>
                </tr>
            </thead>
            <tbody>
                @foreach($expense->items as $item)
                    <tr>
                        <td>{{ $item->expense_account }}</td>
                        <td>{{ $item->description ?? '-' }}</td>
                        <td class="text-right">{{ $expense->currency }} {{ number_format((float) $item->amount, 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <div class="amount-box">
        <span style="font-size: 11px; color: #64748b; margin-right: 12px;">Total Expense Amount:</span>
        <strong style="font-size: 16px; color: #0f172a;">{{ $expense->currency }} {{ number_format((float) $expense->amount, 2) }}</strong>
    </div>

    @if($expense->notes)
        <div style="margin-top: 16px; padding: 10px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 4px;">
            <div class="section-label">Notes</div>
            <div>{{ $expense->notes }}</div>
        </div>
    @endif
</body>
</html>
