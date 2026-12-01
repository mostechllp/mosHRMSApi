<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $emailSubject ?? 'Invoice' }}</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; background-color: #f1f5f9; margin: 0; padding: 0; color: #1e293b; line-height: 1.6; }
        .container { max-width: 600px; margin: 30px auto; background: #ffffff; border-radius: 12px; overflow: hidden; box-shadow: 0 4px 15px rgba(0, 0, 0, 0.05); border: 1px solid #e2e8f0; }
        .header { background: linear-gradient(135deg, #059669 0%, #10b981 100%); color: #ffffff; padding: 28px 32px; }
        .header-title { margin: 0; font-size: 22px; font-weight: 700; }
        .header-subtitle { margin: 6px 0 0 0; font-size: 13px; color: #d1fae5; }
        .content { padding: 32px; }
        .message-body { font-size: 14px; color: #334155; white-space: pre-wrap; line-height: 1.7; margin-bottom: 24px; }
        .card { background-color: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 20px; margin: 20px 0; }
        .row { display: flex; justify-content: space-between; padding: 6px 0; font-size: 13px; border-bottom: 1px solid #e2e8f0; }
        .row:last-child { border-bottom: none; font-weight: 700; font-size: 15px; color: #0f172a; padding-top: 10px; }
        .label { color: #64748b; }
        .footer { background-color: #f8fafc; padding: 18px 32px; font-size: 12px; color: #64748b; border-top: 1px solid #e2e8f0; }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1 class="header-title">Invoice {{ $invoice->invoice_number }}</h1>
            <p class="header-subtitle">Status: {{ $invoice->status }} · Due: {{ $invoice->due_date ? $invoice->due_date->format('d M Y') : 'On Receipt' }}</p>
        </div>
        <div class="content">
            <div class="message-body">{{ $messageBody }}</div>

            <div class="card">
                <div class="row">
                    <span class="label">Customer</span>
                    <span>{{ $invoice->customer_name }}</span>
                </div>
                <div class="row">
                    <span class="label">Invoice Date</span>
                    <span>{{ $invoice->invoice_date ? $invoice->invoice_date->format('d M Y') : '-' }}</span>
                </div>
                <div class="row">
                    <span class="label">Total Amount</span>
                    <span>{{ $invoice->currency }} {{ number_format((float) $invoice->total, 2) }}</span>
                </div>
                <div class="row">
                    <span class="label">Balance Due</span>
                    <span>{{ $invoice->currency }} {{ number_format((float) $invoice->balance_due, 2) }}</span>
                </div>
            </div>

            @if($hasPdf)
                <p style="font-size: 13px; color: #475569;">Please find the invoice PDF attached to this email.</p>
            @endif
        </div>
        <div class="footer">
            Thank you for your business.
        </div>
    </div>
</body>
</html>
