<?php

namespace App\Console\Commands;

use App\Services\HrAttendanceAlertService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SendDailyOvertimeSummary extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'attendance:send-daily-overtime-summary {--date= : Date in YYYY-MM-DD format (defaults to today)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Send an end-of-day summary email to HR listing all employees who marked overtime on punch-out.';

    public function handle(HrAttendanceAlertService $alertService): int
    {
        $timezone = 'Asia/Dubai';
        $date = $this->option('date')
            ? Carbon::parse($this->option('date'), $timezone)->toDateString()
            : Carbon::now($timezone)->toDateString();

        try {
            $result = $alertService->sendDailyOvertimeSummary($date, null, ['shamila@mostech.ae'], $timezone);

            if (!$result['email_sent']) {
                $this->info("No employees marked overtime for {$date}. Nothing to send.");
                Log::info("SendDailyOvertimeSummary: no overtime records for {$date}.");
                return self::SUCCESS;
            }

            $this->info("Daily overtime summary sent to HR for {$date} ({$result['count']} employee(s)).");
            Log::info("SendDailyOvertimeSummary: sent summary for {$date} ({$result['count']} employee(s)).");
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Failed to send daily overtime summary: ' . $e->getMessage());
            Log::error('SendDailyOvertimeSummary Error: ' . $e->getMessage());
            return self::FAILURE;
        }
    }
}
