<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Credit Note {{ $creditNote->credit_note_number }}</title>
    <style>
        body {
            font-family: 'DejaVu Sans', sans-serif;
            font-size: 11px;
            color: #1f2937;
            margin: 0;
            padding: 28px 34px;
        }
        .header-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 24px;
            border-bottom: 2px solid #1e3a5f;
            padding-bottom: 14px;
        }
        .title {
            font-size: 24px;
            font-weight: bold;
            color: #1e3a5f;
        }
        .meta-label {
            color: #6b7280;
            font-size: 10px;
        }
        .meta-value {
            font-weight: bold;
            color: #111827;
        }
        .status-badge {
            display: inline-block;
            padding: 3px 8px;
            border-radius: 4px;
            font-size: 10px;
            font-weight: bold;
            text-transform: uppercase;
            background: #e5e7eb;
            color: #1f2937;
        }
        .section-box {
            margin-bottom: 18px;
        }
        .section-title {
            font-size: 10px;
            font-weight: bold;
            text-transform: uppercase;
            color: #6b7280;
            margin-bottom: 4px;
        }
        table.items {
            width: 100%;
            border-collapse: collapse;
            margin-top: 12px;
        }
        table.items thead tr {
            background: #1e3a5f;
            color: #ffffff;
        }
        table.items th, table.items td {
            padding: 8px;
            border: 1px solid #d1d5db;
            font-size: 10.5px;
        }
        table.items th {
            text-align: left;
        }
        .text-right {
            text-align: right !important;
        }
        .text-center {
            text-align: center !important;
        }
        .item-desc {
            font-size: 9.5px;
            color: #6b7280;
            margin-top: 2px;
        }
        .summary-table {
            width: 44%;
            margin-left: auto;
            margin-top: 16px;
            border-collapse: collapse;
        }
        .summary-table td {
            padding: 5px 8px;
            border-bottom: 1px solid #e5e7eb;
        }
        .summary-total td {
            font-size: 13px;
            font-weight: bold;
            color: #1e3a5f;
            border-top: 2px solid #1e3a5f;
            border-bottom: 2px solid #1e3a5f;
        }
        .notes-box {
            margin-top: 24px;
            padding-top: 12px;
            border-top: 1px solid #e5e7eb;
        }
        .notes-box p {
            margin: 4px 0 12px 0;
            color: #374151;
            white-space: pre-line;
        }
    </style>
</head>
<body>
    <table class="header-table">
        <tr>
            <td style="vertical-align: top;">
                <div class="title">CREDIT NOTE</div>
                <div style="margin-top: 4px; font-size: 13px; font-weight: bold;">{{ $creditNote->credit_note_number }}</div>
                @if($creditNote->reference_number)
                    <div class="meta-label" style="margin-top: 2px;">Ref #: {{ $creditNote->reference_number }}</div>
                @endif
                @if($creditNote->subject)
                    <div class="meta-label" style="margin-top: 2px;">Subject: {{ $creditNote->subject }}</div>
                @endif
            </td>
            <td class="text-right" style="vertical-align: top;">
                <div><span class="status-badge">{{ strtoupper($creditNote->status) }}</span></div>
                <div style="margin-top: 8px;">
                    <span class="meta-label">Credit Note Date:</span>
                    <span class="meta-value">{{ optional($creditNote->credit_note_date)->format('d/m/Y') }}</span>
                </div>
                @if($creditNote->accounts_receivable)
                <div style="margin-top: 2px;">
                    <span class="meta-label">Accounts Receivable:</span>
                    <span class="meta-value">{{ $creditNote->accounts_receivable }}</span>
                </div>
                @endif
                @if($creditNote->salesperson_name)
                <div style="margin-top: 2px;">
                    <span class="meta-label">Salesperson:</span>
                    <span class="meta-value">{{ $creditNote->salesperson_name }}</span>
                </div>
                @endif
            </td>
        </tr>
    </table>

    <div class="section-box">
        <div class="section-title">Credit To</div>
        <div style="font-size: 12px; font-weight: bold;">{{ $creditNote->customer?->display_name ?? $creditNote->customer_name }}</div>
        @if($creditNote->customer?->company_name)
            <div>{{ $creditNote->customer->company_name }}</div>
        @endif
        @if($creditNote->customer?->email)
            <div>{{ $creditNote->customer->email }}</div>
        @endif
        @if($creditNote->customer?->gstin_pan)
            <div>GSTIN / PAN: {{ $creditNote->customer->gstin_pan }}</div>
        @endif
        @if($creditNote->customer?->billing_street1 || $creditNote->customer?->billing_city)
            <div>
                {{ trim(($creditNote->customer->billing_street1 ?? '') . ' ' . ($creditNote->customer->billing_street2 ?? '')) }}<br>
                {{ trim(($creditNote->customer->billing_city ?? '') . ', ' . ($creditNote->customer->billing_state ?? '') . ' ' . ($creditNote->customer->billing_pin_code ?? '')) }}
            </div>
        @endif
    </div>

    <table class="items">
        <thead>
            <tr>
                <th class="text-center" style="width: 5%;">#</th>
                <th style="width: 31%;">Item &amp; Description</th>
                <th style="width: 14%;">Account</th>
                <th class="text-right" style="width: 9%;">Qty</th>
                <th class="text-right" style="width: 12%;">Rate</th>
                <th class="text-center" style="width: 9%;">Currency</th>
                <th class="text-right" style="width: 8%;">GST %</th>
                <th class="text-right" style="width: 12%;">Amount</th>
            </tr>
        </thead>
        <tbody>
            @foreach($creditNote->items as $idx => $item)
                <tr>
                    <td class="text-center">{{ $idx + 1 }}</td>
                    <td>
                        <strong>{{ $item->item_name }}</strong>
                        @if($item->description)
                            <div class="item-desc">{{ $item->description }}</div>
                        @endif
                    </td>
                    <td>{{ $item->account ?? 'Sales' }}</td>
                    <td class="text-right">{{ number_format((float) $item->quantity, 2) }}</td>
                    <td class="text-right">{{ number_format((float) $item->rate, 2) }}</td>
                    <td class="text-center">{{ $item->currency ?? $creditNote->currency }}</td>
                    <td class="text-right">{{ number_format((float) $item->gst_percent, 2) }}%</td>
                    <td class="text-right">{{ number_format((float) $item->amount, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="summary-table">
        <tr>
            <td>Subtotal</td>
            <td class="text-right">{{ number_format((float) $creditNote->subtotal, 2) }}</td>
        </tr>
        @if((float) $creditNote->discount_amount > 0)
        <tr>
            <td>
                Discount
                @if($creditNote->discount_type === 'percent')
                    ({{ number_format((float) $creditNote->discount_value, 2) }}%)
                @endif
            </td>
            <td class="text-right">-{{ number_format((float) $creditNote->discount_amount, 2) }}</td>
        </tr>
        @endif
        <tr>
            <td>GST</td>
            <td class="text-right">{{ number_format((float) $creditNote->gst_total, 2) }}</td>
        </tr>
        @if((float) $creditNote->adjustment != 0)
        <tr>
            <td>Adjustment</td>
            <td class="text-right">{{ number_format((float) $creditNote->adjustment, 2) }}</td>
        </tr>
        @endif
        <tr class="summary-total">
            <td>Total ({{ $creditNote->currency }})</td>
            <td class="text-right">{{ number_format((float) $creditNote->total, 2) }}</td>
        </tr>
        <tr>
            <td><strong>Credits Remaining</strong></td>
            <td class="text-right"><strong>{{ number_format((float) $creditNote->credits_remaining, 2) }}</strong></td>
        </tr>
    </table>

    @if($creditNote->customer_notes || $creditNote->terms_and_conditions)
        <div class="notes-box">
            @if($creditNote->customer_notes)
                <div class="section-title">Customer Notes</div>
                <p>{{ $creditNote->customer_notes }}</p>
            @endif
            @if($creditNote->terms_and_conditions)
                <div class="section-title">Terms &amp; Conditions</div>
                <p>{{ $creditNote->terms_and_conditions }}</p>
            @endif
        </div>
    @endif
</body>
</html>
