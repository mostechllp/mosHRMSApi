<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

class HrDailyOvertimeSummaryMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $date;
    public Collection $overtimeEmployees;

    public function __construct(string $date, Collection $overtimeEmployees)
    {
        $this->date = $date;
        $this->overtimeEmployees = $overtimeEmployees;
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "End-of-Day Overtime Summary ({$this->date}) - {$this->overtimeEmployees->count()} Employee(s)",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.hr_daily_overtime_summary',
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
