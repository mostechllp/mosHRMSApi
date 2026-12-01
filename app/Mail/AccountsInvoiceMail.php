<?php

namespace App\Mail;

use App\Models\AccountsInvoice;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class AccountsInvoiceMail extends Mailable
{
    use Queueable, SerializesModels;

    public AccountsInvoice $invoice;
    public string $emailSubject;
    public string $messageBody;
    public ?string $pdfContent;
    public string $pdfFilename;

    public function __construct(
        AccountsInvoice $invoice,
        string $emailSubject,
        string $messageBody,
        ?string $pdfContent = null,
        ?string $pdfFilename = null
    ) {
        $this->invoice = $invoice;
        $this->emailSubject = $emailSubject;
        $this->messageBody = $messageBody;
        $this->pdfContent = $pdfContent;
        $this->pdfFilename = $pdfFilename ?? ('Invoice_' . ($invoice->invoice_number ?? $invoice->id) . '.pdf');
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->emailSubject,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.invoice',
            with: [
                'invoice' => $this->invoice,
                'messageBody' => $this->messageBody,
                'emailSubject' => $this->emailSubject,
                'hasPdf' => !empty($this->pdfContent),
            ],
        );
    }

    /**
     * @return array<int, Attachment>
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
