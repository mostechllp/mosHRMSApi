<?php

namespace App\Mail;

use App\Models\AttendanceRequest;
use App\Models\Employee;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class HrOvertimeAlertMail extends Mailable
{
    use Queueable, SerializesModels;

    public Employee $employee;
    public string $date;
    public string $overtimeFormatted;
    public int $overtimeMinutes;
    public ?string $punchInTime;
    public ?string $punchOutTime;
    public ?string $reason;
    public AttendanceRequest $attendanceRequest;

    public function __construct(
        Employee $employee,
        string $date,
        string $overtimeFormatted,
        int $overtimeMinutes,
        ?string $punchInTime,
        ?string $punchOutTime,
        ?string $reason,
        AttendanceRequest $attendanceRequest
    ) {
        $this->employee = $employee;
        $this->date = $date;
        $this->overtimeFormatted = $overtimeFormatted;
        $this->overtimeMinutes = $overtimeMinutes;
        $this->punchInTime = $punchInTime;
        $this->punchOutTime = $punchOutTime;
        $this->reason = $reason;
        $this->attendanceRequest = $attendanceRequest;
    }

    public function envelope(): Envelope
    {
        $name = trim("{$this->employee->first_name} {$this->employee->last_name}");
        return new Envelope(
            subject: "Overtime Confirmation Required: {$name} ({$this->overtimeFormatted}) - {$this->date}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.hr_overtime_alert',
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
