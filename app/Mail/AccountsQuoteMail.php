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
