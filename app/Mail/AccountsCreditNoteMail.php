<?php

namespace App\Mail;

use App\Models\AccountsCreditNote;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class AccountsCreditNoteMail extends Mailable
{
    use Queueable, SerializesModels;

    public AccountsCreditNote $creditNote;
    public string $emailSubject;
    public string $messageBody;
    public ?string $pdfContent;
    public ?string $pdfFilename;

    public function __construct(
        AccountsCreditNote $creditNote,
        string $emailSubject,
        string $messageBody,
        ?string $pdfContent = null,
        ?string $pdfFilename = null
    ) {
        $this->creditNote = $creditNote;
        $this->emailSubject = $emailSubject;
        $this->messageBody = $messageBody;
        $this->pdfContent = $pdfContent;
        $this->pdfFilename = $pdfFilename ?? ('CreditNote_' . ($creditNote->credit_note_number ?? $creditNote->id) . '.pdf');
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->emailSubject,
        );
    }

    public function content(): Content
    {
        if (view()->exists('emails.accounts_credit_note')) {
            return new Content(
                view: 'emails.accounts_credit_note',
                with: [
                    'creditNote'   => $this->creditNote,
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
        $creditNoteNumber = e($this->creditNote->credit_note_number ?? ('#' . $this->creditNote->id));
        $customerName = e($this->creditNote->customer?->display_name ?? $this->creditNote->customer_name ?? 'Customer');
        $body = nl2br(e($this->messageBody));
        $currency = e($this->creditNote->currency ?? \App\Models\RegionalSetting::getDefaultCurrency($this->creditNote->company_id ?? null));
        $total = number_format((float) ($this->creditNote->total ?? 0), 2);
        $creditsRemaining = number_format((float) ($this->creditNote->credits_remaining ?? 0), 2);
        $creditNoteDate = $this->creditNote->credit_note_date ? e($this->creditNote->credit_note_date->format('d/m/Y')) : null;

        $dateRow = '';
        if ($creditNoteDate) {
            $dateRow = "<tr><td style=\"color:#64748b;padding:6px 0;\">Credit Note Date:</td><td style=\"text-align:right;font-weight:600;padding:6px 0;\">{$creditNoteDate}</td></tr>";
        }

        $attachmentHtml = !empty($this->pdfContent)
            ? '<div style="background:#ecfdf5;border:1px solid #a7f3d0;border-radius:8px;padding:12px 16px;margin:20px 0;font-size:13px;color:#065f46;"><strong>Attached:</strong> ' . e($this->pdfFilename) . '</div>'
            : '';

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>{$creditNoteNumber}</title></head>
<body style="font-family:Arial,Helvetica,sans-serif;background:#f1f5f9;margin:0;padding:24px;color:#1e293b;">
    <div style="max-width:600px;margin:0 auto;background:#ffffff;border-radius:12px;overflow:hidden;border:1px solid #e2e8f0;">
        <div style="background:#059669;color:#ffffff;padding:24px 32px;">
            <h1 style="margin:0;font-size:22px;">Credit Note {$creditNoteNumber}</h1>
            <p style="margin:6px 0 0 0;font-size:13px;color:#d1fae5;">Prepared for {$customerName}</p>
        </div>
        <div style="padding:32px;">
            <div style="font-size:14px;color:#334155;line-height:1.7;margin-bottom:24px;">{$body}</div>
            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:20px;margin:24px 0;">
                <table style="width:100%;border-collapse:collapse;font-size:13px;">
                    <tr><td style="color:#64748b;padding:6px 0;">Credit Note Number:</td><td style="text-align:right;font-weight:600;padding:6px 0;">{$creditNoteNumber}</td></tr>
                    {$dateRow}
                    <tr><td style="color:#64748b;padding:6px 0;">Total Amount:</td><td style="text-align:right;font-weight:700;font-size:16px;color:#059669;padding:6px 0;">{$currency} {$total}</td></tr>
                    <tr><td style="color:#64748b;padding:6px 0;">Credits Remaining:</td><td style="text-align:right;font-weight:600;padding:6px 0;">{$currency} {$creditsRemaining}</td></tr>
                </table>
            </div>
            {$attachmentHtml}
        </div>
        <div style="padding:16px 32px;background:#f8fafc;border-top:1px solid #e2e8f0;font-size:12px;color:#64748b;text-align:center;">
            This email was sent from Accounts Credit Note Management.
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
