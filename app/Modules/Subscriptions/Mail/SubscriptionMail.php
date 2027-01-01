<?php

namespace App\Modules\Subscriptions\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class SubscriptionMail extends Mailable
{
    public function __construct(public string $title, public string $clientName, public array $lines)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->title);
    }

    public function content(): Content
    {
        return new Content(view: 'subscriptions::mail');
    }
}
