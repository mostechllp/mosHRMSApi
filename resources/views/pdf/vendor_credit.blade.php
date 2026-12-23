<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>Vendor Credit - {{ $vendorCredit->credit_note_number }}</title>
    <style>
        @page { margin: 25px 30px; }
        body {
            font-family: 'DejaVu Sans', sans-serif;
            color: #1e293b;
            background: #fff;
            margin: 0;
            padding: 0;
            font-size: 10.5px;
            line-height: 1.45;
        }
        table { width: 100%; border-collapse: collapse; }
        .header-table td { vertical-align: top; }
        .status-badge {
            display: inline-block;
            padding: 2px 8px;
            border-radius: 4px;
            font-size: 9px;
            font-weight: bold;
            text-transform: uppercase;
            background: #f1f5f9;
            color: #334155;
            border: 1px solid #cbd5e1;
            margin-bottom: 8px;
        }
        .company-name { font-size: 15px; font-weight: bold; color: #0f172a; }
        .company-meta { font-size: 10px; color: #64748b; }
        .doc-title { font-size: 22px; font-weight: bold; color: #0f172a; text-align: right; }
        .doc-number { font-size: 12px; font-weight: bold; color: #475569; text-align: right; margin-top: 2px; }
        .credits-rem-label { font-size: 8.5px; font-weight: bold; text-transform: uppercase; color: #64748b; text-align: right; margin-top: 10px; }
        .credits-rem-val { font-size: 14px; font-weight: bold; color: #0f172a; text-align: right; }
        .divider { border-top: 1px solid #e2e8f0; margin: 16px 0; }
        .section-label { font-size: 9px; font-weight: bold; text-transform: uppercase; color: #64748b; margin-bottom: 4px; }
        .items-table { margin-top: 14px; }
        .items-table th {
            border-bottom: 1.5px solid #cbd5e1;
            color: #64748b;
            padding: 7px 8px;
            font-size: 9px;
            text-transform: uppercase;
            text-align: left;
        }
        .items-table td { padding: 8px; border-bottom: 1px solid #f1f5f9; vertical-align: top; }
        .text-right { text-align: right !important; }
        .item-desc { font-size: 9px; color: #64748b; margin-top: 2px; }
        .totals-table { width: 42%; margin-left: auto; margin-top: 16px; }
        .totals-table td { padding: 5px 8px; font-size: 10.5px; }
        .totals-table .grand-total td {
            font-size: 12px;
            font-weight: bold;
            border-top: 1px solid #cbd5e1;
            padding-top: 8px;
            color: #0f172a;
        }
        .totals-table .remaining-row td {
            background: #f8fafc;
            font-weight: bold;
            color: #0f172a;
            border-radius: 4px;
        }
        .signature-box {
            width: 180px;
            margin-left: auto;
            margin-top: 48px;
            border-top: 1px solid #cbd5e1;
            padding-top: 6px;
            text-align: center;
            font-size: 9.5px;
            color: #64748b;
        }
    </style>
</head>
<body>
    @php
        $fallbackCurrency = \App\Models\RegionalSetting::getDefaultCurrency($vendorCredit->company_id ?? null);
        $activeCurrency = strtoupper((string) ($vendorCredit->currency ?? $fallbackCurrency));
        $currencySymbol = \App\Models\RegionalSetting::getCurrencySymbol($activeCurrency, $vendorCredit->company_id ?? null);
    @endphp

    <div><span class="status-badge">{{ strtoupper($vendorCredit->status) }}</span></div>

    <table class="header-table">
        <tr>
            <td style="width: 55%;">
                <div class="company-name">{{ $vendorCredit->company?->company_name ?? config('app.name') }}</div>
                @if($vendorCredit->company?->address)
                    <div class="company-meta">{{ $vendorCredit->company->address }}</div>
                @endif
                @if($vendorCredit->company?->country)
                    <div class="company-meta">{{ $vendorCredit->company->country }}</div>
                @endif
                @if($vendorCredit->company?->email)
                    <div class="company-meta">{{ $vendorCredit->company->email }}</div>
                @endif
            </td>
            <td style="width: 45%;">
                <div class="doc-title">Vendor credit</div>
                <div class="doc-number">#{{ $vendorCredit->credit_note_number }}</div>
                <div class="credits-rem-label">Credits Remaining</div>
                <div class="credits-rem-val">{{ $currencySymbol }}{{ number_format((float) $vendorCredit->credits_remaining, 2) }}</div>
            </td>
        </tr>
    </table>

    <div class="divider"></div>

    <table>
        <tr>
            <td style="width: 55%; vertical-align: top;">
                <div class="section-label">Vendor</div>
                <div style="font-size: 12px; font-weight: bold; color: #0f172a;">{{ $vendorCredit->vendor_name }}</div>
                @if($vendorCredit->vendor_email)
                    <div style="color: #475569; font-size: 10px;">{{ $vendorCredit->vendor_email }}</div>
                @endif
            </td>
            <td style="width: 45%; vertical-align: top; text-align: right;">
                <span style="color: #64748b;">Date</span>&nbsp;&nbsp;
                <strong>{{ $vendorCredit->vendor_credit_date ? $vendorCredit->vendor_credit_date->format('Y-m-d') : '-' }}</strong>
                @if($vendorCredit->order_number)
                    <div style="margin-top: 4px; color: #64748b;">Order # <strong>{{ $vendorCredit->order_number }}</strong></div>
                @endif
            </td>
        </tr>
    </table>

    <table class="items-table">
        <thead>
            <tr>
                <th style="width: 6%;">#</th>
                <th style="width: 46%;">Item</th>
                <th class="text-right" style="width: 14%;">Qty</th>
                <th class="text-right" style="width: 16%;">Rate</th>
                <th class="text-right" style="width: 18%;">Amount</th>
            </tr>
        </thead>
        <tbody>
            @foreach($vendorCredit->items as $idx => $item)
                <tr>
                    <td>{{ $idx + 1 }}</td>
                    <td>
                        <strong>{{ $item->name }}</strong>
                        @if($item->description)
                            <div class="item-desc">{{ $item->description }}</div>
                        @endif
                    </td>
                    <td class="text-right">{{ number_format((float) $item->qty, 2) }}</td>
                    <td class="text-right">{{ number_format((float) $item->rate, 2) }}</td>
                    <td class="text-right">{{ number_format((float) $item->amount, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="totals-table">
        <tr>
            <td style="color: #64748b;">Subtotal</td>
            <td class="text-right">{{ number_format((float) $vendorCredit->subtotal, 2) }}</td>
        </tr>
        @if((float) $vendorCredit->discount_amount > 0)
            <tr>
                <td style="color: #64748b;">Discount</td>
                <td class="text-right">-{{ number_format((float) $vendorCredit->discount_amount, 2) }}</td>
            </tr>
        @endif
        @if($vendorCredit->tax_type && (float) $vendorCredit->tax_amount > 0)
            <tr>
                <td style="color: #64748b;">{{ $vendorCredit->tax_type }}{{ $vendorCredit->tax_name ? ' (' . $vendorCredit->tax_name . ')' : '' }}</td>
                <td class="text-right">{{ $vendorCredit->tax_type === 'TDS' ? '-' : '' }}{{ number_format((float) $vendorCredit->tax_amount, 2) }}</td>
            </tr>
        @endif
        @if((float) $vendorCredit->adjustment != 0)
            <tr>
                <td style="color: #64748b;">Adjustment</td>
                <td class="text-right">{{ number_format((float) $vendorCredit->adjustment, 2) }}</td>
            </tr>
        @endif
        <tr class="grand-total">
            <td>Total</td>
            <td class="text-right">{{ $currencySymbol }}{{ number_format((float) $vendorCredit->total, 2) }}</td>
        </tr>
        <tr class="remaining-row">
            <td>Credits remaining</td>
            <td class="text-right">{{ $currencySymbol }}{{ number_format((float) $vendorCredit->credits_remaining, 2) }}</td>
        </tr>
    </table>

    <div class="signature-box">Authorized signature</div>
</body>
</html>
