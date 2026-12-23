<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>Payment Made - {{ $payment->payment_number }}</title>
    <style>
        @page { margin: 28px 32px; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #1e293b; background: #fff; margin: 0; padding: 0; font-size: 10.5px; line-height: 1.5; }
        table { width: 100%; border-collapse: collapse; }
        .status-badge { display: inline-block; padding: 3px 10px; border-radius: 4px; font-size: 9px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.5px; }
        .status-draft { background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; }
        .status-paid { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }
        .company-name { font-size: 13px; font-weight: bold; color: #0f172a; margin-top: 10px; }
        .company-meta { font-size: 10px; color: #475569; }
        .voucher-title { text-align: center; font-size: 16px; font-weight: bold; color: #0f172a; margin: 18px 0 14px; padding-bottom: 6px; border-bottom: 1px solid #e2e8f0; }
        .details-table td { padding: 4px 0; vertical-align: top; }
        .meta-label { color: #64748b; width: 130px; font-size: 10px; }
        .meta-value { color: #0f172a; font-weight: 600; font-size: 10.5px; }
        .amount-box { background: #10b981; color: #ffffff; border-radius: 8px; padding: 18px 16px; text-align: center; }
        .amount-box-label { font-size: 9px; text-transform: uppercase; letter-spacing: 0.8px; opacity: 0.9; }
        .amount-box-value { font-size: 18px; font-weight: bold; margin-top: 4px; }
        .words-section { margin-top: 18px; padding-top: 10px; border-top: 1px solid #f1f5f9; }
        .section-label { font-size: 9px; font-weight: bold; text-transform: uppercase; color: #64748b; letter-spacing: 0.5px; margin-bottom: 4px; }
        .words-text { font-style: italic; color: #0f172a; font-size: 10.5px; }
        .bills-section { margin-top: 20px; }
        .bills-table th { background-color: #f8fafc; color: #475569; padding: 7px 8px; font-size: 9.5px; text-align: left; border-top: 1px solid #e2e8f0; border-bottom: 1px solid #e2e8f0; }
        .bills-table td { padding: 7px 8px; border-bottom: 1px solid #e2e8f0; font-size: 10px; }
        .text-right { text-align: right; }
        .notes-box { margin-top: 18px; padding: 10px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 4px; }
    </style>
</head>
<body>
    @php
        $fallbackCurrency = \App\Models\RegionalSetting::getDefaultCurrency($payment->company_id ?? null);
        $activeCurrency = strtoupper((string) ($payment->currency ?? $fallbackCurrency));
        $symbol = \App\Models\RegionalSetting::getCurrencySymbol($activeCurrency, $payment->company_id ?? null);
        $isPaid = strtolower((string) $payment->status) === 'paid';
    @endphp

    <div>
        <span class="status-badge {{ $isPaid ? 'status-paid' : 'status-draft' }}">
            {{ strtoupper($payment->status ?? 'DRAFT') }}
        </span>
    </div>

    @if($payment->company)
        <div class="company-name">{{ $payment->company->company_name }}</div>
        <div class="company-meta">
            @if($payment->company->address)
                <div>{{ $payment->company->address }}</div>
            @endif
            @if($payment->company->country)
                <div>{{ $payment->company->country }}</div>
            @endif
            @if($payment->company->email)
                <div>{{ $payment->company->email }}</div>
            @endif
        </div>
    @endif

    <div class="voucher-title">Payments made</div>

    <table>
        <tr>
            <td style="width: 62%; vertical-align: top; padding-right: 16px;">
                <table class="details-table">
                    <tr>
                        <td class="meta-label">Payment #</td>
                        <td class="meta-value">{{ $payment->payment_number }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Payment date</td>
                        <td class="meta-value">{{ $payment->payment_date ? $payment->payment_date->format('Y-m-d') : '-' }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Paid to</td>
                        <td class="meta-value">{{ $payment->vendor_name }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Payment mode</td>
                        <td class="meta-value">{{ $payment->payment_mode ?? 'Cash' }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Paid through</td>
                        <td class="meta-value">{{ $payment->paid_through ?? 'Petty cash' }}</td>
                    </tr>
                    @if($payment->reference_number)
                        <tr>
                            <td class="meta-label">Reference #</td>
                            <td class="meta-value">{{ $payment->reference_number }}</td>
                        </tr>
                    @endif
                    @if($payment->payment_type === 'vendor_advance')
                        @if($payment->deposit_to)
                            <tr>
                                <td class="meta-label">Deposit to</td>
                                <td class="meta-value">{{ $payment->deposit_to }}</td>
                            </tr>
                        @endif
                        @if($payment->tds_tax_name || (float) $payment->tds_amount > 0)
                            <tr>
                                <td class="meta-label">TDS</td>
                                <td class="meta-value">
                                    {{ $payment->tds_tax_name ?? 'TDS' }}
                                    ({{ $symbol }}{{ number_format((float) $payment->tds_amount, 2) }})
                                </td>
                            </tr>
                        @endif
                    @endif
                </table>
            </td>
            <td style="width: 38%; vertical-align: top;">
                <div class="amount-box">
                    <div class="amount-box-label">Amount Paid</div>
                    <div class="amount-box-value">{{ $symbol }}{{ number_format((float) $payment->amount_paid, 2) }}</div>
                </div>
            </td>
        </tr>
    </table>

    <div class="words-section">
        <div class="section-label">Amount in Words</div>
        <div class="words-text">{{ $payment->amount_in_words }}</div>
    </div>

    @if($payment->bills && $payment->bills->count() > 0)
        <div class="bills-section">
            <div class="section-label">Applied Bills</div>
            <table class="bills-table">
                <thead>
                    <tr>
                        <th>Bill #</th>
                        <th>Bill date</th>
                        <th class="text-right">Bill amount</th>
                        <th class="text-right">Applied</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($payment->bills as $item)
                        <tr>
                            <td>{{ $item->bill_number }}</td>
                            <td>{{ $item->bill_date ? $item->bill_date->format('Y-m-d') : '-' }}</td>
                            <td class="text-right">{{ $symbol }}{{ number_format((float) $item->bill_amount, 2) }}</td>
                            <td class="text-right">{{ $symbol }}{{ number_format((float) $item->applied_amount, 2) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if($payment->internal_notes)
        <div class="notes-box">
            <div class="section-label">Internal Notes</div>
            <div>{{ $payment->internal_notes }}</div>
        </div>
    @endif
</body>
</html>
