<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Purchase Order {{ $purchaseOrder->po_number }}</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; background: #f1f5f9; color: #1e293b; padding: 24px 16px; line-height: 1.5; }
        .toolbar { max-width: 860px; margin: 0 auto 16px auto; display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; }
        .toolbar-title { font-size: 14px; font-weight: 600; color: #475569; }
        .actions { display: flex; gap: 10px; }
        .btn { display: inline-flex; align-items: center; gap: 6px; padding: 9px 16px; border-radius: 8px; font-size: 13px; font-weight: 600; text-decoration: none; cursor: pointer; border: 1px solid #cbd5e1; background: #fff; color: #1e293b; }
        .btn-primary { background: #1e3a5f; border-color: #1e3a5f; color: #fff; }
        .sheet { max-width: 860px; margin: 0 auto; background: #ffffff; border-radius: 12px; border: 1px solid #e2e8f0; box-shadow: 0 6px 20px rgba(15, 23, 42, 0.06); padding: 36px 40px; }
        .header { display: flex; justify-content: space-between; align-items: flex-start; gap: 20px; border-bottom: 2px solid #e2e8f0; padding-bottom: 22px; margin-bottom: 24px; flex-wrap: wrap; }
        .brand { font-size: 20px; font-weight: 700; color: #1e3a5f; }
        .po-heading { text-align: right; }
        .po-heading h1 { font-size: 26px; font-weight: 800; color: #0f172a; letter-spacing: 0.5px; }
        .po-num { font-size: 14px; font-weight: 700; color: #2563eb; margin-top: 2px; }
        .badge { display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: 11px; font-weight: 700; text-transform: uppercase; background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; margin-top: 6px; }
        .grid { display: flex; justify-content: space-between; gap: 24px; margin-bottom: 28px; flex-wrap: wrap; }
        .col { flex: 1; min-width: 240px; }
        .section-label { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.6px; color: #64748b; margin-bottom: 6px; }
        .vendor-name { font-size: 16px; font-weight: 700; color: #0f172a; }
        .meta-table { width: 100%; border-collapse: collapse; }
        .meta-table td { padding: 4px 0; font-size: 13px; }
        .meta-table td:first-child { color: #64748b; }
        .meta-table td:last-child { text-align: right; font-weight: 600; color: #0f172a; }
        table.items { width: 100%; border-collapse: collapse; margin-top: 10px; }
        table.items th { background: #1e3a5f; color: #ffffff; padding: 10px 12px; font-size: 12px; text-align: left; }
        table.items td { padding: 11px 12px; border-bottom: 1px solid #e2e8f0; font-size: 13px; vertical-align: top; }
        .text-right { text-align: right !important; }
        .text-center { text-align: center !important; }
        .item-desc { font-size: 12px; color: #64748b; margin-top: 3px; }
        .totals { width: 320px; max-width: 100%; margin-left: auto; margin-top: 20px; border-collapse: collapse; }
        .totals td { padding: 6px 8px; font-size: 13px; }
        .totals .grand td { font-size: 16px; font-weight: 800; color: #0f172a; border-top: 2px solid #0f172a; border-bottom: 2px solid #0f172a; padding: 9px 8px; }
        .notes-box { margin-top: 26px; padding: 16px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; font-size: 13px; color: #334155; }
        @media print {
            body { background: #fff; padding: 0; }
            .toolbar { display: none; }
            .sheet { box-shadow: none; border: none; padding: 0; }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <div class="toolbar-title">Purchase Order #{{ $purchaseOrder->po_number }}</div>
        <div class="actions">
            <button type="button" class="btn" onclick="window.print()">Print</button>
            <a href="{{ url('/purchase-orders/share/' . $purchaseOrder->share_token . '/pdf') }}" class="btn btn-primary">Download PDF</a>
        </div>
    </div>

    <div class="sheet">
        <div class="header">
            <div>
                <div class="brand">{{ $purchaseOrder->company?->company_name ?? $purchaseOrder->company?->name ?? 'Purchase Order' }}</div>
                @if($purchaseOrder->shipment_preference)
                    <div style="font-size: 13px; color: #64748b; margin-top: 4px;">Shipment Preference: {{ $purchaseOrder->shipment_preference }}</div>
                @endif
            </div>
            <div class="po-heading">
                <h1>PURCHASE ORDER</h1>
                <div class="po-num">#{{ $purchaseOrder->po_number }}</div>
                <span class="badge">{{ $purchaseOrder->status }}</span>
            </div>
        </div>

        <div class="grid">
            <div class="col">
                <div class="section-label">Vendor</div>
                <div class="vendor-name">{{ $purchaseOrder->vendor_name }}</div>
                @if($purchaseOrder->vendor_email)
                    <div style="font-size: 13px; color: #475569;">{{ $purchaseOrder->vendor_email }}</div>
                @endif
                @if($purchaseOrder->vendor?->work_phone || $purchaseOrder->vendor?->phone)
                    <div style="font-size: 13px; color: #475569;">{{ $purchaseOrder->vendor->work_phone ?? $purchaseOrder->vendor->phone }}</div>
                @endif

                <div class="section-label" style="margin-top: 14px;">Delivery Address</div>
                <div style="font-size: 13px; color: #334155; white-space: pre-line;">{{ $purchaseOrder->delivery_address }}</div>
            </div>

            <div class="col">
                <table class="meta-table">
                    <tr>
                        <td>Order Date</td>
                        <td>{{ $purchaseOrder->po_date ? $purchaseOrder->po_date->format('d M Y') : '-' }}</td>
                    </tr>
                    <tr>
                        <td>Delivery Date</td>
                        <td>{{ $purchaseOrder->delivery_date ? $purchaseOrder->delivery_date->format('d M Y') : '-' }}</td>
                    </tr>
                    <tr>
                        <td>Payment Terms</td>
                        <td>{{ $purchaseOrder->payment_terms ?? 'Due on receipt' }}</td>
                    </tr>
                    @if($purchaseOrder->reference_number)
                        <tr>
                            <td>Reference #</td>
                            <td>{{ $purchaseOrder->reference_number }}</td>
                        </tr>
                    @endif
                </table>
            </div>
        </div>

        <table class="items">
            <thead>
                <tr>
                    <th class="text-center" style="width: 40px;">#</th>
                    <th>Item &amp; Description</th>
                    <th>Account</th>
                    <th class="text-right">Qty</th>
                    <th class="text-right">Rate</th>
                    <th class="text-right">Amount</th>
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

        <table class="totals">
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
            <tr class="grand">
                <td>Total ({{ $purchaseOrder->currency }})</td>
                <td class="text-right">{{ $purchaseOrder->currency }} {{ number_format((float) $purchaseOrder->total, 2) }}</td>
            </tr>
        </table>

        @if($purchaseOrder->notes || $purchaseOrder->terms)
            <div class="notes-box">
                @if($purchaseOrder->notes)
                    <div class="section-label">Notes</div>
                    <div style="margin-bottom: 12px; white-space: pre-line;">{{ $purchaseOrder->notes }}</div>
                @endif
                @if($purchaseOrder->terms)
                    <div class="section-label">Terms &amp; Conditions</div>
                    <div style="white-space: pre-line;">{{ $purchaseOrder->terms }}</div>
                @endif
            </div>
        @endif
    </div>
</body>
</html>
