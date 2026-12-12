<?php

namespace App\Jobs;

use App\Models\AccountsReportSchedule;
use App\Models\AccountsReportScheduleLog;
use App\Models\User;
use App\Services\Accounts\ReportsHub\ScheduledReportGeneratorService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;

class RunScheduledReportJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 300;
    public int $uniqueFor = 300;

    public function __construct(
        public int $scheduleId,
        public string $triggeredBy = 'scheduler',
        public ?int $triggeredByUserId = null
    ) {
        if (config('queue.default') === 'database') {
            $this->onConnection('reports_db');
        }
        $this->onQueue('reports');
    }

    public function uniqueId(): string
    {
        return "accounts_report_schedule_{$this->scheduleId}_{$this->triggeredBy}";
    }

    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function handle(ScheduledReportGeneratorService $generator): void
    {
        $startedAt = now();
        $schedule = AccountsReportSchedule::with(['reportDefinition', 'customReport'])->find($this->scheduleId);
        if (!$schedule || $schedule->trashed()) {
            return;
        }

        if ($this->triggeredBy === 'scheduler' && $schedule->status !== 'active') {
            return;
        }

        $recipients = $this->resolveRecipients($schedule);

        $log = AccountsReportScheduleLog::create([
            'schedule_id'          => $schedule->id,
            'triggered_by'         => $this->triggeredBy,
            'triggered_by_user_id' => $this->triggeredByUserId,
            'status'               => 'processing',
            'recipient_emails'     => $recipients,
            'file_format'          => $schedule->file_format,
            'started_at'           => $startedAt,
        ]);

        try {
            $attachment = $generator->generateAttachment($schedule);

            Storage::disk('local')->put(
                "scheduled-reports/{$schedule->id}/{$attachment['filename']}",
                $attachment['binary']
            );

            $finishedAt = now();
            $log->update([
                'status'          => 'sent',
                'file_size_bytes' => strlen($attachment['binary']),
                'duration_ms'     => (int) $startedAt->diffInMilliseconds($finishedAt),
                'finished_at'     => $finishedAt,
            ]);

            $schedule->update([
                'last_run_at'          => $finishedAt,
                'consecutive_failures' => 0,
            ]);
        } catch (\Throwable $e) {
            $finishedAt = now();
            $log->update([
                'status'        => 'failed',
                'error_message' => $e->getMessage(),
                'duration_ms'   => (int) $startedAt->diffInMilliseconds($finishedAt),
                'finished_at'   => $finishedAt,
            ]);

            $failures = $schedule->consecutive_failures + 1;
            $updates = ['consecutive_failures' => $failures];
            if ($failures >= 5) {
                $updates['status'] = 'paused';
            }
            $schedule->update($updates);

            throw $e;
        }
    }

    private function resolveRecipients(AccountsReportSchedule $schedule): array
    {
        $emails = [];
        $userIds = array_filter(array_map('intval', $schedule->recipient_user_ids ?? []));

        if (!empty($userIds)) {
            $userEmails = User::query()
                ->where('status', 'active')
                ->when($schedule->company_id !== null, fn ($q) => $q->where('company_id', $schedule->company_id), fn ($q) => $q->whereNull('company_id'))
                ->whereIn('id', $userIds)
                ->pluck('email')
                ->all();
            $emails = array_merge($emails, $userEmails);
        }

        foreach ($schedule->external_emails ?? [] as $ext) {
            if (is_string($ext) && filter_var(trim($ext), FILTER_VALIDATE_EMAIL)) {
                $emails[] = strtolower(trim($ext));
            }
        }

        return array_values(array_unique(array_filter($emails)));
    }
}
