<?php

namespace App\Mail;

use App\Models\AccountsPurchaseOrder;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class AccountsPurchaseOrderMail extends Mailable
{
    use Queueable, SerializesModels;

    public AccountsPurchaseOrder $purchaseOrder;
    public string $emailSubject;
    public string $messageBody;
    public ?string $pdfContent;
    public string $pdfFilename;
    public ?string $shareUrl;

    public function __construct(
        AccountsPurchaseOrder $purchaseOrder,
        string $emailSubject,
        string $messageBody,
        ?string $pdfContent = null,
        ?string $pdfFilename = null,
        ?string $shareUrl = null
    ) {
        $this->purchaseOrder = $purchaseOrder;
        $this->emailSubject = $emailSubject;
        $this->messageBody = $messageBody;
        $this->pdfContent = $pdfContent;
        $this->pdfFilename = $pdfFilename ?? ('PO_' . ($purchaseOrder->po_number ?? $purchaseOrder->id) . '.pdf');
        $this->shareUrl = $shareUrl;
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
            view: 'emails.purchase_order',
            with: [
                'purchaseOrder' => $this->purchaseOrder,
                'messageBody'   => $this->messageBody,
                'emailSubject'  => $this->emailSubject,
                'hasPdf'        => !empty($this->pdfContent),
                'shareUrl'      => $this->shareUrl,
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
