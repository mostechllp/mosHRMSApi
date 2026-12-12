<?php

namespace App\Console\Commands;

use App\Jobs\RunScheduledReportJob;
use App\Models\AccountsReportSchedule;
use App\Services\Accounts\ReportsHub\ScheduleNextRunService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RunScheduledAccountsReports extends Command
{
    protected $signature = 'accounts:run-scheduled-reports';
    protected $description = 'Dispatch due scheduled Accounts reports to the reports queue.';

    public function handle(ScheduleNextRunService $nextRunService): int
    {
        $nowUtc = now('UTC');

        $dueIds = AccountsReportSchedule::query()
            ->where('status', 'active')
            ->whereNotNull('next_run_at')
            ->where('next_run_at', '<=', $nowUtc)
            ->pluck('id');

        $dispatched = 0;

        foreach ($dueIds as $scheduleId) {
            $claimed = DB::transaction(function () use ($scheduleId, $nowUtc, $nextRunService) {
                $schedule = AccountsReportSchedule::query()
                    ->where('id', $scheduleId)
                    ->where('status', 'active')
                    ->whereNotNull('next_run_at')
                    ->where('next_run_at', '<=', $nowUtc)
                    ->lockForUpdate()
                    ->first();

                if (!$schedule) {
                    return false;
                }

                if ($schedule->ends_at && $schedule->ends_at->copy()->setTimezone('UTC')->lessThan($nowUtc)) {
                    $schedule->update([
                        'status'      => 'completed',
                        'next_run_at' => null,
                    ]);
                    return false;
                }

                $nextRun = $nextRunService->computeNextRunUtc(
                    $schedule->frequency,
                    $schedule->recurrence_config ?? [],
                    $schedule->timezone,
                    $schedule->starts_at,
                    $schedule->ends_at,
                    $nowUtc
                );

                $schedule->update([
                    'next_run_at' => $nextRun,
                    'status'      => $nextRun === null ? 'completed' : 'active',
                ]);

                return true;
            });

            if ($claimed) {
                RunScheduledReportJob::dispatch((int) $scheduleId, 'scheduler', null);
                $dispatched++;
            }
        }

        $this->info("Dispatched {$dispatched} scheduled Accounts report(s).");

        return self::SUCCESS;
    }
}
