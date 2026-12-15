<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

class HrMissingPunchMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $date;
    public Collection $notPunchedIn;
    public Collection $notPunchedOut;
    public string $type;

    public function __construct(string $date, Collection $notPunchedIn, Collection $notPunchedOut, string $type = 'both')
    {
        $this->date = $date;
        $this->notPunchedIn = $notPunchedIn;
        $this->notPunchedOut = $notPunchedOut;
        $this->type = $type;
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "HR Alert: Employees Not Punched In / Out ({$this->date})",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.hr_missing_punch',
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
