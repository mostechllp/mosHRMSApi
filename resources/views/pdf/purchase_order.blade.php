<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>Purchase Order - {{ $purchaseOrder->po_number }}</title>
    <style>
        @page { margin: 25px 30px; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #1e293b; background: #fff; margin: 0; padding: 0; font-size: 10px; line-height: 1.45; }
        table { width: 100%; border-collapse: collapse; }
        .header-table td { vertical-align: top; }
        .doc-title { font-size: 22px; font-weight: bold; color: #0f172a; text-transform: uppercase; letter-spacing: 1px; text-align: right; }
        .doc-number { font-size: 12px; font-weight: bold; color: #1e3a5f; text-align: right; margin-top: 2px; }
        .status-badge { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 9px; font-weight: bold; text-transform: uppercase; background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; margin-top: 4px; }
        .divider { border-top: 1px solid #e2e8f0; margin: 14px 0; }
        .section-label { font-size: 9px; font-weight: bold; text-transform: uppercase; color: #64748b; margin-bottom: 4px; }
        .meta-table td { padding: 3px 0; font-size: 10px; }
        .meta-label { color: #64748b; width: 120px; }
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
                <div style="font-size: 18px; font-weight: bold; color: #1e3a5f;">PURCHASE ORDER</div>
                @if($purchaseOrder->shipment_preference)
                    <div style="font-size: 10px; color: #64748b; margin-top: 2px;">Shipment: {{ $purchaseOrder->shipment_preference }}</div>
                @endif
            </td>
            <td style="width: 45%; text-align: right;">
                <div class="doc-title">PURCHASE ORDER</div>
                <div class="doc-number">#{{ $purchaseOrder->po_number }}</div>
                <div><span class="status-badge">{{ $purchaseOrder->status }}</span></div>
            </td>
        </tr>
    </table>

    <div class="divider"></div>

    <table>
        <tr>
            <td style="width: 55%; vertical-align: top;">
                <div class="section-label">Vendor</div>
                <div style="font-size: 12px; font-weight: bold; color: #0f172a;">{{ $purchaseOrder->vendor_name }}</div>
                @if($purchaseOrder->vendor_email)
                    <div style="color: #475569;">{{ $purchaseOrder->vendor_email }}</div>
                @endif
                @if($purchaseOrder->vendor?->work_phone || $purchaseOrder->vendor?->phone)
                    <div style="color: #475569;">{{ $purchaseOrder->vendor->work_phone ?? $purchaseOrder->vendor->phone }}</div>
                @endif

                <div class="section-label" style="margin-top: 10px;">Delivery Address</div>
                <div style="color: #334155; white-space: pre-line;">{{ $purchaseOrder->delivery_address }}</div>
            </td>
            <td style="width: 45%; vertical-align: top;">
                <table class="meta-table">
                    <tr>
                        <td class="meta-label">Date:</td>
                        <td class="text-right"><strong>{{ $purchaseOrder->po_date ? $purchaseOrder->po_date->format('d M Y') : '-' }}</strong></td>
                    </tr>
                    <tr>
                        <td class="meta-label">Delivery Date:</td>
                        <td class="text-right"><strong>{{ $purchaseOrder->delivery_date ? $purchaseOrder->delivery_date->format('d M Y') : '-' }}</strong></td>
                    </tr>
                    <tr>
                        <td class="meta-label">Payment Terms:</td>
                        <td class="text-right">{{ $purchaseOrder->payment_terms ?? 'Due on receipt' }}</td>
                    </tr>
                    @if($purchaseOrder->reference_number)
                        <tr>
                            <td class="meta-label">Reference #:</td>
                            <td class="text-right">{{ $purchaseOrder->reference_number }}</td>
                        </tr>
                    @endif
                    @if($purchaseOrder->shipment_preference)
                        <tr>
                            <td class="meta-label">Shipment Pref.:</td>
                            <td class="text-right">{{ $purchaseOrder->shipment_preference }}</td>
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
                <th>Account</th>
                <th class="text-right" style="width: 55px;">Qty</th>
                <th class="text-right" style="width: 75px;">Rate</th>
                <th class="text-right" style="width: 85px;">Amount</th>
            </tr>
        </thead>
        <tbody>
            @foreach($purchaseOrder->items as $idx => $item)
                <tr>
                    <td class="text-center">{{ $idx + 1 }}</td>
                    <td>
                        <strong>{{ $item->name }}</strong>
                        @if($item->description)
                            <div class="item-desc">{{ $item->description }}</div>
                        @endif
                    </td>
                    <td>{{ $item->account ?? '-' }}</td>
                    <td class="text-right">{{ number_format((float) $item->qty, 2) }}</td>
                    <td class="text-right">{{ number_format((float) $item->rate, 2) }}</td>
                    <td class="text-right">{{ number_format((float) $item->amount, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="totals-table">
        <tr>
            <td>Subtotal</td>
            <td class="text-right">{{ $purchaseOrder->currency }} {{ number_format((float) $purchaseOrder->subtotal, 2) }}</td>
        </tr>
        @if((float) $purchaseOrder->discount_amount > 0)
            <tr>
                <td>Discount {{ $purchaseOrder->discount_type === 'percentage' ? "({$purchaseOrder->discount}%)" : '' }}</td>
                <td class="text-right">-{{ $purchaseOrder->currency }} {{ number_format((float) $purchaseOrder->discount_amount, 2) }}</td>
            </tr>
        @endif
        @if((float) $purchaseOrder->tax_total > 0)
            <tr>
                <td>{{ $purchaseOrder->tax_type ? $purchaseOrder->tax_type . ($purchaseOrder->tax_name ? " ({$purchaseOrder->tax_name})" : '') : 'Tax' }}</td>
                <td class="text-right">{{ $purchaseOrder->tax_type === 'TDS' ? '-' : '' }}{{ $purchaseOrder->currency }} {{ number_format((float) $purchaseOrder->tax_total, 2) }}</td>
            </tr>
        @endif
        @if((float) $purchaseOrder->adjustment != 0)
            <tr>
                <td>Adjustment</td>
                <td class="text-right">{{ $purchaseOrder->currency }} {{ number_format((float) $purchaseOrder->adjustment, 2) }}</td>
            </tr>
        @endif
        <tr class="grand-total">
            <td>Total ({{ $purchaseOrder->currency }})</td>
            <td class="text-right">{{ $purchaseOrder->currency }} {{ number_format((float) $purchaseOrder->total, 2) }}</td>
        </tr>
    </table>

    @if($purchaseOrder->notes || $purchaseOrder->terms)
        <div class="notes-box">
            @if($purchaseOrder->notes)
                <div class="section-label">Notes</div>
                <div style="margin-bottom: 8px;">{{ $purchaseOrder->notes }}</div>
            @endif
            @if($purchaseOrder->terms)
                <div class="section-label">Terms &amp; Conditions</div>
                <div>{{ $purchaseOrder->terms }}</div>
            @endif
        </div>
    @endif
</body>
</html>
