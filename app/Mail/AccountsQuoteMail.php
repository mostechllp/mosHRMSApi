<?php

namespace App\Mail;

use App\Models\AccountsQuote;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class AccountsQuoteMail extends Mailable
{
    use Queueable, SerializesModels;

    public AccountsQuote $quote;
    public string $emailSubject;
    public string $messageBody;
    public ?string $pdfContent;
    public ?string $pdfFilename;

    public function __construct(
        AccountsQuote $quote,
        string $emailSubject,
        string $messageBody,
        ?string $pdfContent = null,
        ?string $pdfFilename = null
    ) {
        $this->quote = $quote;
        $this->emailSubject = $emailSubject;
        $this->messageBody = $messageBody;
        $this->pdfContent = $pdfContent;
        $this->pdfFilename = $pdfFilename ?? ('Quote_' . ($quote->quote_number ?? $quote->id) . '.pdf');
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->emailSubject,
        );
    }

    public function content(): Content
    {
        if (view()->exists('emails.accounts_quote')) {
            return new Content(
                view: 'emails.accounts_quote',
                with: [
                    'quote'        => $this->quote,
                    'messageBody'  => $this->messageBody,
                    'emailSubject' => $this->emailSubject,
                    'hasPdf'       => !empty($this->pdfContent),
                    'pdfFilename'  => $this->pdfFilename,
                ],
            );
        }

        return new Content(
            htmlString: $this->buildHtmlFallback(),
        );
    }

    private function buildHtmlFallback(): string
    {
        $quoteNumber = e($this->quote->quote_number ?? ('#' . $this->quote->id));
        $customerName = e($this->quote->customer?->display_name ?? $this->quote->customer_name ?? 'Customer');
        $body = nl2br(e($this->messageBody));
        $currency = e($this->quote->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($this->quote->company_id ?? null));
        $total = number_format((float) ($this->quote->total ?? 0), 2);
        $quoteDate = $this->quote->quote_date ? e($this->quote->quote_date->format('d/m/Y')) : null;
        $expiryDate = $this->quote->expiry_date ? e($this->quote->expiry_date->format('d/m/Y')) : null;

        $dateRows = '';
        if ($quoteDate) {
            $dateRows .= "<tr><td style=\"color:#64748b;padding:6px 0;\">Quote Date:</td><td style=\"text-align:right;font-weight:600;padding:6px 0;\">{$quoteDate}</td></tr>";
        }
        if ($expiryDate) {
            $dateRows .= "<tr><td style=\"color:#64748b;padding:6px 0;\">Expiry Date:</td><td style=\"text-align:right;font-weight:600;padding:6px 0;\">{$expiryDate}</td></tr>";
        }

        $attachmentHtml = !empty($this->pdfContent)
            ? '<div style="background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;padding:12px 16px;margin:20px 0;font-size:13px;color:#1e40af;"><strong>Attached:</strong> ' . e($this->pdfFilename) . '</div>'
            : '';

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>{$quoteNumber}</title></head>
<body style="font-family:Arial,Helvetica,sans-serif;background:#f1f5f9;margin:0;padding:24px;color:#1e293b;">
    <div style="max-width:600px;margin:0 auto;background:#ffffff;border-radius:12px;overflow:hidden;border:1px solid #e2e8f0;">
        <div style="background:#1e3a5f;color:#ffffff;padding:24px 32px;">
            <h1 style="margin:0;font-size:22px;">Quote {$quoteNumber}</h1>
            <p style="margin:6px 0 0 0;font-size:13px;color:#bfdbfe;">Prepared for {$customerName}</p>
        </div>
        <div style="padding:32px;">
            <div style="font-size:14px;color:#334155;line-height:1.7;margin-bottom:24px;">{$body}</div>
            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:20px;margin:24px 0;">
                <table style="width:100%;border-collapse:collapse;font-size:13px;">
                    <tr><td style="color:#64748b;padding:6px 0;">Quote Number:</td><td style="text-align:right;font-weight:600;padding:6px 0;">{$quoteNumber}</td></tr>
                    {$dateRows}
                    <tr><td style="color:#64748b;padding:6px 0;">Total Amount:</td><td style="text-align:right;font-weight:700;font-size:16px;color:#2563eb;padding:6px 0;">{$currency} {$total}</td></tr>
                </table>
            </div>
            {$attachmentHtml}
        </div>
        <div style="padding:16px 32px;background:#f8fafc;border-top:1px solid #e2e8f0;font-size:12px;color:#64748b;text-align:center;">
            This email was sent from Accounts Quote Management.
        </div>
    </div>
</body>
</html>
HTML;
    }

    /**
     * @return array<int, \Illuminate\Mail\Mailables\Attachment>
     */
    public function attachments(): array
    {
        if (empty($this->pdfContent)) {
            return [];
        }

        return [
            Attachment::fromData(fn () => $this->pdfContent, $this->pdfFilename)
                ->withMime('application/pdf'),
        ];
    }
}
