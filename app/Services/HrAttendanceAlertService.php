<?php

namespace App\Services;

use App\Mail\HrDailyOvertimeSummaryMail;
use App\Mail\HrMissingPunchMail;
use App\Mail\HrOvertimeAlertMail;
use App\Models\AttendanceLog;
use App\Models\AttendanceRequest;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Models\WorkingHour;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class HrAttendanceAlertService
{
    /**
     * Resolve active HR/Admin email recipients, or use provided override emails.
     */
    public function resolveHrEmails(?array $overrideEmails = null): array
    {
        if (!empty($overrideEmails)) {
            return collect($overrideEmails)
                ->map(fn($email) => trim((string) $email))
                ->filter(fn($email) => filter_var($email, FILTER_VALIDATE_EMAIL))
                ->unique()
                ->values()
                ->all();
        }

        return User::where(function ($q) {
            $q->whereIn('type', ['admin', 'hr'])
                ->orWhereHas('role', function ($rq) {
                    $rq->whereIn('name', ['Super Admin', 'Sub Admin', 'HR Manager', 'Admin']);
                });
        })
            ->where('status', 'active')
            ->whereNotNull('email')
            ->pluck('email')
            ->map(fn($email) => trim((string) $email))
            ->filter(fn($email) => filter_var($email, FILTER_VALIDATE_EMAIL))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Send email to HR listing employees who have not punched in or not punched out for a date.
     */
    public function sendMissingPunchAlert(
        string $date,
        string $type = 'both',
        ?int $companyId = null,
        ?array $overrideEmails = null,
        string $timezone = 'Asia/Dubai'
    ): array {
        $onLeaveEmployeeIds = LeaveRequest::where('status', 'approved')
            ->whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date)
            ->pluck('employee_id');

        $employeesQuery = Employee::with(['user.department'])
            ->whereNotIn('id', $onLeaveEmployeeIds)
            ->whereHas('user', function ($q) use ($companyId) {
                $q->where('status', 'active')
                    ->where('type', '!=', 'admin');
                if ($companyId) {
                    $q->where('company_id', $companyId);
                }
            });

        $employees = $employeesQuery->get();

        $logsByUserId = AttendanceLog::whereDate('log_date', $date)
            ->get()
            ->keyBy('userid');

        $notPunchedIn = collect();
        $notPunchedOut = collect();

        foreach ($employees as $employee) {
            $log = $logsByUserId->get($employee->user_id);
            $name = trim(($employee->first_name ?? '') . ' ' . ($employee->last_name ?? ''));
            $department = optional(optional($employee->user)->department)->name;
            $email = $employee->company_email ?: $employee->personal_email ?: optional($employee->user)->email;

            if (!$log || is_null($log->punch_in)) {
                if ($type === 'both' || $type === 'punch_in') {
                    $notPunchedIn->push([
                        'employee_id' => $employee->id,
                        'user_id' => $employee->user_id,
                        'employee_code' => $employee->employee_id,
                        'name' => $name ?: optional($employee->user)->username,
                        'email' => $email,
                        'department' => $department,
                    ]);
                }
            } elseif (is_null($log->punch_out)) {
                if ($type === 'both' || $type === 'punch_out') {
                    $logTz = $log->timezone ?: $timezone;
                    $notPunchedOut->push([
                        'employee_id' => $employee->id,
                        'user_id' => $employee->user_id,
                        'employee_code' => $employee->employee_id,
                        'name' => $name ?: optional($employee->user)->username,
                        'email' => $email,
                        'department' => $department,
                        'punch_in' => Carbon::parse($log->punch_in)->setTimezone($logTz)->format('h:i A'),
                    ]);
                }
            }
        }

        if ($notPunchedIn->isEmpty() && $notPunchedOut->isEmpty()) {
            return [
                'email_sent' => false,
                'reason' => 'No employees pending punch-in or punch-out for this date.',
                'date' => $date,
                'type' => $type,
                'recipients' => [],
                'not_punched_in_count' => 0,
                'not_punched_out_count' => 0,
                'not_punched_in' => [],
                'not_punched_out' => [],
            ];
        }

        $recipients = $this->resolveHrEmails($overrideEmails);
        if (empty($recipients)) {
            throw new \RuntimeException('No active HR/Admin email recipients found.');
        }

        Mail::to($recipients)->send(new HrMissingPunchMail($date, $notPunchedIn, $notPunchedOut, $type));

        return [
            'email_sent' => true,
            'date' => $date,
            'type' => $type,
            'recipients' => $recipients,
            'not_punched_in_count' => $notPunchedIn->count(),
            'not_punched_out_count' => $notPunchedOut->count(),
            'not_punched_in' => $notPunchedIn->values()->all(),
            'not_punched_out' => $notPunchedOut->values()->all(),
        ];
    }

    /**
     * Record/update same-day overtime request and email HR with overtime taken time.
     */
    public function sendOvertimeAlert(
        Employee $employee,
        string $date,
        ?int $overtimeMinutes = null,
        ?string $reason = null,
        ?array $overrideEmails = null,
        string $timezone = 'Asia/Dubai'
    ): array {
        $log = AttendanceLog::where('userid', $employee->user_id)
            ->whereDate('log_date', $date)
            ->first();

        if ($overtimeMinutes === null) {
            $overtimeMinutes = $this->calculateOvertimeMinutesFromLog($log, $date, $timezone);
        }

        if ($overtimeMinutes <= 0) {
            throw new \InvalidArgumentException(
                'Overtime minutes must be greater than 0. Provide overtime_minutes/overtime_hours or ensure the employee worked beyond scheduled hours.'
            );
        }

        $formattedDuration = $this->formatMinutesDuration($overtimeMinutes);

        // Store overtime duration in HH:MM:SS (capped at 23:59:59 for SQL TIME column)
        $cappedMinutes = min($overtimeMinutes, 23 * 60 + 59);
        $requestTime = sprintf('%02d:%02d:00', intdiv($cappedMinutes, 60), $cappedMinutes % 60);

        $attendanceRequest = AttendanceRequest::updateOrCreate(
            [
                'employee_id' => $employee->id,
                'type' => 'overtime',
                'request_date' => $date,
            ],
            [
                'request_time' => $requestTime,
                'reason' => trim((string) ($reason ?: "Overtime taken: {$formattedDuration}")),
                'status' => 'pending',
            ]
        );

        if ($log && !$log->is_overtime) {
            $log->update(['is_overtime' => 1]);
        }

        $recipients = $this->resolveHrEmails($overrideEmails);
        if (empty($recipients)) {
            throw new \RuntimeException('No active HR/Admin email recipients found.');
        }

        $logTz = ($log && $log->timezone) ? $log->timezone : $timezone;
        $punchInTime = ($log && $log->punch_in)
            ? Carbon::parse($log->punch_in)->setTimezone($logTz)->format('h:i A')
            : null;
        $punchOutTime = ($log && $log->punch_out)
            ? Carbon::parse($log->punch_out)->setTimezone($logTz)->format('h:i A')
            : null;

        try {
            Mail::to($recipients)->send(new HrOvertimeAlertMail(
                $employee,
                $date,
                $formattedDuration,
                $overtimeMinutes,
                $punchInTime,
                $punchOutTime,
                $attendanceRequest->reason,
                $attendanceRequest
            ));
        } catch (\Throwable $e) {
            Log::error("Failed to send HR overtime alert for employee {$employee->id}: " . $e->getMessage());
            throw $e;
        }

        return [
            'email_sent' => true,
            'request_id' => $attendanceRequest->id,
            'employee_id' => $employee->id,
            'employee_name' => trim(($employee->first_name ?? '') . ' ' . ($employee->last_name ?? '')),
            'date' => $date,
            'overtime_minutes' => $overtimeMinutes,
            'overtime_formatted' => $formattedDuration,
            'status' => $attendanceRequest->status,
            'recipients' => $recipients,
        ];
    }

    public function formatMinutesDuration(int $minutes): string
    {
        $hours = intdiv($minutes, 60);
        $mins = $minutes % 60;

        if ($hours === 0) {
            return "{$mins} mins";
        }
        if ($mins === 0) {
            return "{$hours} hrs";
        }
        return "{$hours} hrs {$mins} mins";
    }

    /**
     * Send end-of-day summary email to HR listing all employees who ticked overtime (is_overtime = 1).
     */
    public function sendDailyOvertimeSummary(
        string $date,
        ?int $companyId = null,
        ?array $overrideEmails = null,
        string $timezone = 'Asia/Dubai'
    ): array {
        $logsQuery = AttendanceLog::with(['user.employee', 'user.department'])
            ->whereDate('log_date', $date)
            ->where('is_overtime', 1);

        if ($companyId) {
            $logsQuery->where('company_id', $companyId);
        }

        $logs = $logsQuery->get();

        if ($logs->isEmpty()) {
            return [
                'email_sent' => false,
                'reason' => 'No employees marked overtime for this date.',
                'date' => $date,
                'count' => 0,
                'employees' => [],
                'recipients' => [],
            ];
        }

        $rows = collect();
        foreach ($logs as $log) {
            $user = $log->user;
            $employee = optional($user)->employee;
            $name = $employee
                ? trim(($employee->first_name ?? '') . ' ' . ($employee->last_name ?? ''))
                : (optional($user)->username ?? 'Unknown');

            $logTz = $log->timezone ?: $timezone;
            $workedMinutes = (int) ($log->working_hours ?? 0);
            if ($workedMinutes <= 0 && $log->punch_in && $log->punch_out) {
                $total = Carbon::parse($log->punch_in, $logTz)->diffInMinutes(Carbon::parse($log->punch_out, $logTz));
                $breakMinutes = (int) $log->breaks()->sum('duration_minutes');
                $workedMinutes = max(0, $total - max(0, $breakMinutes - 60));
            }

            $overtimeMinutes = $this->calculateOvertimeMinutesFromLog($log, $date, $timezone);

            $rows->push([
                'employee_id' => optional($employee)->id,
                'user_id' => $log->userid,
                'employee_code' => optional($employee)->employee_id,
                'name' => $name,
                'department' => optional(optional($user)->department)->name,
                'punch_in' => $log->punch_in ? Carbon::parse($log->punch_in)->setTimezone($logTz)->format('h:i A') : null,
                'punch_out' => $log->punch_out ? Carbon::parse($log->punch_out)->setTimezone($logTz)->format('h:i A') : null,
                'worked_minutes' => $workedMinutes,
                'worked_formatted' => $this->formatMinutesDuration($workedMinutes),
                'overtime_minutes' => $overtimeMinutes,
                'overtime_formatted' => $overtimeMinutes > 0 ? $this->formatMinutesDuration($overtimeMinutes) : 'Marked (0 mins over schedule)',
            ]);
        }

        $recipients = $this->resolveHrEmails($overrideEmails);
        if (empty($recipients)) {
            throw new \RuntimeException('No active HR/Admin email recipients found.');
        }

        Mail::to($recipients)->send(new HrDailyOvertimeSummaryMail($date, $rows));

        return [
            'email_sent' => true,
            'date' => $date,
            'count' => $rows->count(),
            'employees' => $rows->values()->all(),
            'recipients' => $recipients,
        ];
    }

    private function calculateOvertimeMinutesFromLog(?AttendanceLog $log, string $date, string $timezone): int
    {
        if (!$log || !$log->punch_in) {
            return 0;
        }

        $workedMinutes = (int) ($log->working_hours ?? 0);
        if ($workedMinutes <= 0 && $log->punch_out) {
            $logTz = $log->timezone ?: $timezone;
            $total = Carbon::parse($log->punch_in, $logTz)->diffInMinutes(Carbon::parse($log->punch_out, $logTz));
            $breakMinutes = (int) $log->breaks()->sum('duration_minutes');
            $workedMinutes = max(0, $total - max(0, $breakMinutes - 60));
        }

        $dayName = Carbon::parse($date, $timezone)->format('l');
        $workingHour = WorkingHour::where('day', $dayName)->where('is_enabled', true)->first();

        $scheduledMinutes = 480; // Default 8 hours
        if ($workingHour && $workingHour->start_time && $workingHour->end_time) {
            $start = Carbon::createFromFormat('Y-m-d H:i:s', "{$date} {$workingHour->start_time}", $timezone);
            $end = Carbon::createFromFormat('Y-m-d H:i:s', "{$date} {$workingHour->end_time}", $timezone);
            if ($end->gt($start)) {
                $scheduledMinutes = $start->diffInMinutes($end);
            }
        }

        return max(0, $workedMinutes - $scheduledMinutes);
    }
}
