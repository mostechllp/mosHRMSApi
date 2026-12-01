<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>Invoice - {{ $invoice->invoice_number }}</title>
    <style>
        @page { margin: 25px 30px; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #1e293b; background: #fff; margin: 0; padding: 0; font-size: 10px; line-height: 1.45; }
        table { width: 100%; border-collapse: collapse; }
        .header-table td { vertical-align: top; }
        .inv-title { font-size: 22px; font-weight: bold; color: #0f172a; text-transform: uppercase; letter-spacing: 1px; text-align: right; }
        .inv-number { font-size: 12px; font-weight: bold; color: #059669; text-align: right; margin-top: 2px; }
        .status-badge { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 9px; font-weight: bold; text-transform: uppercase; background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; margin-top: 4px; }
        .divider { border-top: 1px solid #e2e8f0; margin: 14px 0; }
        .section-label { font-size: 9px; font-weight: bold; text-transform: uppercase; color: #64748b; margin-bottom: 4px; }
        .meta-table td { padding: 3px 0; font-size: 10px; }
        .meta-label { color: #64748b; width: 110px; }
        .items-table { margin-top: 14px; }
        .items-table th { background-color: #1e3a5f; color: #ffffff; padding: 7px 8px; font-size: 9.5px; text-align: left; }
        .items-table td { padding: 7px 8px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
        .text-right { text-align: right; }
        .text-center { text-align: center; }
        .item-desc { font-size: 8.5px; color: #64748b; margin-top: 2px; }
        .totals-table { width: 45%; margin-left: auto; margin-top: 14px; }
        .totals-table td { padding: 4px 6px; font-size: 10px; }
        .totals-table .grand-total td { font-size: 12px; font-weight: bold; border-top: 1.5px solid #0f172a; border-bottom: 1.5px solid #0f172a; padding: 6px; color: #0f172a; }
        .notes-box { margin-top: 18px; padding: 10px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 4px; }
    </style>
</head>
<body>
    <table class="header-table">
        <tr>
            <td style="width: 55%;">
                <div style="font-size: 18px; font-weight: bold; color: #059669;">INVOICE</div>
                <div style="font-size: 10px; color: #64748b; margin-top: 2px;">{{ $invoice->subject ?? '' }}</div>
            </td>
            <td style="width: 45%; text-align: right;">
                <div class="inv-title">INVOICE</div>
                <div class="inv-number">{{ $invoice->invoice_number }}</div>
                <div><span class="status-badge">{{ $invoice->status }}</span></div>
            </td>
        </tr>
    </table>

    <div class="divider"></div>

    <table>
        <tr>
            <td style="width: 55%; vertical-align: top;">
                <div class="section-label">Bill To</div>
                <div style="font-size: 12px; font-weight: bold; color: #0f172a;">{{ $invoice->customer_name }}</div>
                @if($invoice->customer_email)
                    <div style="color: #475569;">{{ $invoice->customer_email }}</div>
                @endif
                @if($invoice->customer?->billing_street1)
                    <div style="color: #475569;">{{ $invoice->customer->billing_street1 }}</div>
                @endif
                @if($invoice->customer?->billing_city || $invoice->customer?->billing_state)
                    <div style="color: #475569;">{{ trim(($invoice->customer->billing_city ?? '') . ', ' . ($invoice->customer->billing_state ?? ''), ', ') }}</div>
                @endif
                @if($invoice->customer?->billing_country)
                    <div style="color: #475569;">{{ $invoice->customer->billing_country }}</div>
                @endif
            </td>
            <td style="width: 45%; vertical-align: top;">
                <table class="meta-table">
                    <tr>
                        <td class="meta-label">Invoice Date:</td>
                        <td class="text-right"><strong>{{ $invoice->invoice_date ? $invoice->invoice_date->format('d M Y') : '-' }}</strong></td>
                    </tr>
                    <tr>
                        <td class="meta-label">Due Date:</td>
                        <td class="text-right"><strong>{{ $invoice->due_date ? $invoice->due_date->format('d M Y') : '-' }}</strong></td>
                    </tr>
                    <tr>
                        <td class="meta-label">Payment Terms:</td>
                        <td class="text-right">{{ $invoice->payment_terms ?? 'Due on Receipt' }}</td>
                    </tr>
                    @if($invoice->order_number)
                        <tr>
                            <td class="meta-label">Order #:</td>
                            <td class="text-right">{{ $invoice->order_number }}</td>
                        </tr>
                    @endif
                    @if($invoice->salesperson)
                        <tr>
                            <td class="meta-label">Salesperson:</td>
                            <td class="text-right">{{ $invoice->salesperson }}</td>
                        </tr>
                    @endif
                </table>
            </td>
        </tr>
    </table>

    <table class="items-table">
        <thead>
            <tr>
                <th class="text-center" style="width: 30px;">#</th>
                <th>Item &amp; Description</th>
                <th class="text-right" style="width: 55px;">Qty</th>
                <th class="text-right" style="width: 75px;">Rate</th>
                <th class="text-right" style="width: 55px;">Tax %</th>
                <th class="text-right" style="width: 85px;">Amount</th>
            </tr>
        </thead>
        <tbody>
            @foreach($invoice->items as $idx => $item)
                <tr>
                    <td class="text-center">{{ $idx + 1 }}</td>
                    <td>
                        <strong>{{ $item->name }}</strong>
                        @if($item->description)
                            <div class="item-desc">{{ $item->description }}</div>
                        @endif
                    </td>
                    <td class="text-right">{{ number_format((float) $item->qty, 2) }}</td>
                    <td class="text-right">{{ $item->currency }} {{ number_format((float) $item->rate, 2) }}</td>
                    <td class="text-right">{{ number_format((float) $item->tax, 2) }}%</td>
                    <td class="text-right">{{ $item->currency }} {{ number_format((float) $item->amount, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="totals-table">
        <tr>
            <td>Subtotal</td>
            <td class="text-right">{{ $invoice->currency }} {{ number_format((float) $invoice->subtotal, 2) }}</td>
        </tr>
        @if((float) $invoice->discount_amount > 0)
            <tr>
                <td>Discount</td>
                <td class="text-right">-{{ $invoice->currency }} {{ number_format((float) $invoice->discount_amount, 2) }}</td>
            </tr>
        @endif
        <tr>
            <td>Tax</td>
            <td class="text-right">{{ $invoice->currency }} {{ number_format((float) $invoice->tax_total, 2) }}</td>
        </tr>
        @if((float) $invoice->adjustment != 0)
            <tr>
                <td>Adjustment</td>
                <td class="text-right">{{ $invoice->currency }} {{ number_format((float) $invoice->adjustment, 2) }}</td>
            </tr>
        @endif
        <tr class="grand-total">
            <td>Total</td>
            <td class="text-right">{{ $invoice->currency }} {{ number_format((float) $invoice->total, 2) }}</td>
        </tr>
        <tr>
            <td>Amount Paid</td>
            <td class="text-right">{{ $invoice->currency }} {{ number_format((float) $invoice->amount_paid, 2) }}</td>
        </tr>
        <tr>
            <td><strong>Balance Due</strong></td>
            <td class="text-right"><strong>{{ $invoice->currency }} {{ number_format((float) $invoice->balance_due, 2) }}</strong></td>
        </tr>
    </table>

    @if($invoice->notes)
        <div class="notes-box">
            <div class="section-label">Notes</div>
            <div>{{ $invoice->notes }}</div>
        </div>
    @endif

    @if($invoice->terms)
        <div class="notes-box">
            <div class="section-label">Terms &amp; Conditions</div>
            <div>{{ $invoice->terms }}</div>
        </div>
    @endif
</body>
</html>
