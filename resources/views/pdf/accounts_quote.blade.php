<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Quote {{ $quote->quote_number }}</title>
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
            width: 42%;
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
                <div class="title">QUOTE</div>
                <div style="margin-top: 4px; font-size: 13px; font-weight: bold;">{{ $quote->quote_number }}</div>
                @if($quote->reference_number)
                    <div class="meta-label" style="margin-top: 2px;">Ref #: {{ $quote->reference_number }}</div>
                @endif
            </td>
            <td class="text-right" style="vertical-align: top;">
                <div><span class="status-badge">{{ strtoupper($quote->status) }}</span></div>
                <div style="margin-top: 8px;">
                    <span class="meta-label">Quote Date:</span>
                    <span class="meta-value">{{ optional($quote->quote_date)->format('d/m/Y') }}</span>
                </div>
                @if($quote->expiry_date)
                <div style="margin-top: 2px;">
                    <span class="meta-label">Expiry Date:</span>
                    <span class="meta-value">{{ optional($quote->expiry_date)->format('d/m/Y') }}</span>
                </div>
                @endif
            </td>
        </tr>
    </table>

    <div class="section-box">
        <div class="section-title">Bill To</div>
        <div style="font-size: 12px; font-weight: bold;">{{ $quote->customer?->display_name ?? $quote->customer_name }}</div>
        @if($quote->customer?->company_name)
            <div>{{ $quote->customer->company_name }}</div>
        @endif
        @if($quote->customer?->email)
            <div>{{ $quote->customer->email }}</div>
        @endif
        @if($quote->customer?->trn || $quote->customer?->gstin_pan)
            <div>TRN: {{ $quote->customer->trn ?? $quote->customer->gstin_pan }}</div>
        @endif
        @if($quote->customer?->billing_street1 || $quote->customer?->billing_city)
            <div>
                {{ trim(($quote->customer->billing_street1 ?? '') . ' ' . ($quote->customer->billing_street2 ?? '')) }}<br>
                {{ trim(($quote->customer->billing_city ?? '') . ', ' . ($quote->customer->billing_state ?? '') . ' ' . ($quote->customer->billing_pin_code ?? '')) }}
            </div>
        @endif
    </div>

    <table class="items">
        <thead>
            <tr>
                <th class="text-center" style="width: 6%;">#</th>
                <th style="width: 38%;">Item &amp; Description</th>
                <th class="text-right" style="width: 10%;">Qty</th>
                <th class="text-right" style="width: 14%;">Rate</th>
                <th class="text-center" style="width: 10%;">Currency</th>
                <th class="text-right" style="width: 10%;">VAT %</th>
                <th class="text-right" style="width: 12%;">Amount</th>
            </tr>
        </thead>
        <tbody>
            @foreach($quote->items as $idx => $item)
                <tr>
                    <td class="text-center">{{ $idx + 1 }}</td>
                    <td>
                        <strong>{{ $item->item_name }}</strong>
                        @if($item->description)
                            <div class="item-desc">{{ $item->description }}</div>
                        @endif
                    </td>
                    <td class="text-right">{{ number_format((float) $item->quantity, 2) }}</td>
                    <td class="text-right">{{ number_format((float) $item->rate, 2) }}</td>
                    <td class="text-center">{{ $item->currency ?? $quote->currency }}</td>
                    <td class="text-right">{{ number_format((float) $item->gst_percent, 2) }}%</td>
                    <td class="text-right">{{ number_format((float) $item->amount, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="summary-table">
        <tr>
            <td>Subtotal</td>
            <td class="text-right">{{ number_format((float) $quote->subtotal, 2) }}</td>
        </tr>
        @if((float) $quote->discount_amount > 0)
        <tr>
            <td>
                Discount
                @if($quote->discount_type === 'percent')
                    ({{ number_format((float) $quote->discount_value, 2) }}%)
                @endif
            </td>
            <td class="text-right">-{{ number_format((float) $quote->discount_amount, 2) }}</td>
        </tr>
        @endif
        <tr>
            <td>VAT</td>
            <td class="text-right">{{ number_format((float) $quote->gst_total, 2) }}</td>
        </tr>
        @if((float) $quote->adjustment != 0)
        <tr>
            <td>Adjustment</td>
            <td class="text-right">{{ number_format((float) $quote->adjustment, 2) }}</td>
        </tr>
        @endif
        <tr class="summary-total">
            <td>Total ({{ $quote->currency }})</td>
            <td class="text-right">{{ number_format((float) $quote->total, 2) }}</td>
        </tr>
    </table>

    @if($quote->customer_notes || $quote->terms_and_conditions)
        <div class="notes-box">
            @if($quote->customer_notes)
                <div class="section-title">Customer Notes</div>
                <p>{{ $quote->customer_notes }}</p>
            @endif
            @if($quote->terms_and_conditions)
                <div class="section-title">Terms &amp; Conditions</div>
                <p>{{ $quote->terms_and_conditions }}</p>
            @endif
        </div>
    @endif
</body>
</html>
