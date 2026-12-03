<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $emailSubject ?? 'Purchase Order' }}</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; background-color: #f1f5f9; margin: 0; padding: 0; color: #1e293b; line-height: 1.6; }
        .container { max-width: 600px; margin: 30px auto; background: #ffffff; border-radius: 12px; overflow: hidden; box-shadow: 0 4px 15px rgba(0, 0, 0, 0.05); border: 1px solid #e2e8f0; }
        .header { background: linear-gradient(135deg, #1e3a5f 0%, #2563eb 100%); color: #ffffff; padding: 28px 32px; }
        .header-title { margin: 0; font-size: 22px; font-weight: 700; }
        .header-subtitle { margin: 6px 0 0 0; font-size: 13px; color: #dbeafe; }
        .content { padding: 32px; }
        .message-body { font-size: 14px; color: #334155; white-space: pre-wrap; line-height: 1.7; margin-bottom: 24px; }
        .card { background-color: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 20px; margin: 20px 0; }
        .row { display: flex; justify-content: space-between; padding: 6px 0; font-size: 13px; border-bottom: 1px solid #e2e8f0; }
        .row:last-child { border-bottom: none; font-weight: 700; font-size: 15px; color: #0f172a; padding-top: 10px; }
        .label { color: #64748b; }
        .btn-wrap { text-align: center; margin: 24px 0 8px 0; }
        .btn { display: inline-block; background-color: #1e3a5f; color: #ffffff !important; text-decoration: none; padding: 12px 24px; border-radius: 8px; font-weight: 600; font-size: 14px; }
        .footer { background-color: #f8fafc; padding: 18px 32px; font-size: 12px; color: #64748b; border-top: 1px solid #e2e8f0; }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1 class="header-title">Purchase Order {{ $purchaseOrder->po_number }}</h1>
            <p class="header-subtitle">Status: {{ $purchaseOrder->status }} · Date: {{ $purchaseOrder->po_date ? $purchaseOrder->po_date->format('d M Y') : '-' }}</p>
        </div>
        <div class="content">
            <div class="message-body">{{ $messageBody }}</div>

            <div class="card">
                <div class="row">
                    <span class="label">Vendor</span>
                    <span>{{ $purchaseOrder->vendor_name }}</span>
                </div>
                <div class="row">
                    <span class="label">Order Date</span>
                    <span>{{ $purchaseOrder->po_date ? $purchaseOrder->po_date->format('d M Y') : '-' }}</span>
                </div>
                @if($purchaseOrder->delivery_date)
                    <div class="row">
                        <span class="label">Expected Delivery</span>
                        <span>{{ $purchaseOrder->delivery_date->format('d M Y') }}</span>
                    </div>
                @endif
                <div class="row">
                    <span class="label">Total Amount</span>
                    <span>{{ $purchaseOrder->currency }} {{ number_format((float) $purchaseOrder->total, 2) }}</span>
                </div>
            </div>

            @if(!empty($shareUrl))
                <div class="btn-wrap">
                    <a href="{{ $shareUrl }}" class="btn" target="_blank">View Purchase Order Online</a>
                </div>
            @endif

            @if($hasPdf)
                <p style="font-size: 13px; color: #475569; margin-top: 16px;">Please find the Purchase Order PDF attached to this email.</p>
            @endif
        </div>
        <div class="footer">
            Thank you for your business.
        </div>
    </div>
</body>
</html>
