<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $emailSubject ?? 'Quote' }}</title>
    <style>
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
            background-color: #f1f5f9;
            margin: 0;
            padding: 0;
            color: #1e293b;
            line-height: 1.6;
        }
        .container {
            max-width: 600px;
            margin: 30px auto;
            background: #ffffff;
            border-radius: 12px;
            overflow: hidden;
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.05);
            border: 1px solid #e2e8f0;
        }
        .header {
            background: linear-gradient(135deg, #1e3a5f 0%, #2563eb 100%);
            color: #ffffff;
            padding: 28px 32px;
        }
        .header-title {
            margin: 0;
            font-size: 22px;
            font-weight: 700;
        }
        .header-subtitle {
            margin: 6px 0 0 0;
            font-size: 13px;
            color: #bfdbfe;
        }
        .content {
            padding: 32px;
        }
        .message-body {
            font-size: 14px;
            color: #334155;
            white-space: pre-wrap;
            line-height: 1.7;
            margin-bottom: 24px;
        }
        .quote-card {
            background-color: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 20px;
            margin: 24px 0;
        }
        .quote-card-header {
            font-size: 12px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: #64748b;
            margin-bottom: 14px;
            border-bottom: 1px solid #e2e8f0;
            padding-bottom: 8px;
        }
        .quote-grid {
            width: 100%;
            border-collapse: collapse;
        }
        .quote-grid td {
            padding: 6px 0;
            font-size: 13px;
        }
        .quote-grid .label {
            color: #64748b;
            width: 40%;
        }
        .quote-grid .value {
            color: #0f172a;
            font-weight: 600;
            text-align: right;
        }
        .quote-grid .grand-total {
            color: #2563eb;
            font-size: 16px;
            font-weight: 700;
        }
        .attachment-badge {
            background-color: #eff6ff;
            border: 1px solid #bfdbfe;
            border-radius: 8px;
            padding: 12px 16px;
            margin: 20px 0;
            font-size: 13px;
            color: #1e40af;
        }
        .footer {
            padding: 20px 32px;
            background-color: #f8fafc;
            border-top: 1px solid #e2e8f0;
            font-size: 12px;
            color: #64748b;
            text-align: center;
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1 class="header-title">Quote {{ $quote->quote_number ?? ('#' . $quote->id) }}</h1>
            <p class="header-subtitle">Prepared for {{ $quote->customer?->display_name ?? $quote->customer_name }}</p>
        </div>

        <div class="content">
            <div class="message-body">{{ $messageBody }}</div>

            <div class="quote-card">
                <div class="quote-card-header">Quote Summary</div>
                <table class="quote-grid">
                    <tr>
                        <td class="label">Quote Number:</td>
                        <td class="value">{{ $quote->quote_number ?? ('#' . $quote->id) }}</td>
                    </tr>
                    @if($quote->quote_date)
                    <tr>
                        <td class="label">Quote Date:</td>
                        <td class="value">{{ $quote->quote_date->format('d/m/Y') }}</td>
                    </tr>
                    @endif
                    @if($quote->expiry_date)
                    <tr>
                        <td class="label">Expiry Date:</td>
                        <td class="value">{{ $quote->expiry_date->format('d/m/Y') }}</td>
                    </tr>
                    @endif
                    <tr>
                        <td class="label">Total Amount:</td>
                        <td class="value grand-total">{{ $quote->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($quote->company_id ?? null) }} {{ number_format((float) ($quote->total ?? 0), 2) }}</td>
                    </tr>
                </table>
            </div>

            @if(!empty($hasPdf))
            <div class="attachment-badge">
                <strong>Attached:</strong> {{ $pdfFilename ?? ('Quote_' . ($quote->quote_number ?? $quote->id) . '.pdf') }}
            </div>
            @endif
        </div>

        <div class="footer">
            <p style="margin: 0;">This email was sent from Accounts Quote Management.</p>
        </div>
    </div>
</body>
</html>
