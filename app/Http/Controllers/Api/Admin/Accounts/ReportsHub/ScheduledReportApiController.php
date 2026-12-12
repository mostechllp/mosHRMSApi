<?php

namespace App\Http\Controllers\Api\Admin\Accounts\ReportsHub;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Accounts\ReportsHub\StoreReportScheduleRequest;
use App\Http\Requests\Accounts\ReportsHub\UpdateReportScheduleRequest;
use App\Jobs\RunScheduledReportJob;
use App\Models\AccountsCustomReport;
use App\Models\AccountsReportDefinition;
use App\Models\AccountsReportSchedule;
use App\Models\User;
use App\Services\Accounts\ReportsHub\ReportAccessService;
use App\Services\Accounts\ReportsHub\ScheduleNextRunService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ScheduledReportApiController extends ApiController
{
    public function __construct(
        private readonly ReportAccessService $accessService,
        private readonly ScheduleNextRunService $nextRunService
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $user = auth('api')->user();
        $scopeId = $this->accessService->companyScopeId($user->company_id);

        $query = AccountsReportSchedule::query()
            ->with(['scheduledBy:id,username,email,avatar', 'reportDefinition:id,slug,name,category', 'customReport:id,name,category'])
            ->where('company_scope_id', $scopeId);

        if ($request->filled('status') && $request->status !== 'all') {
            $query->where('status', $request->status);
        }
        if ($request->filled('frequency') && $request->frequency !== 'all') {
            $query->where('frequency', $request->frequency);
        }
        if ($request->filled('report_type') && $request->report_type !== 'all') {
            $query->where('report_type', $request->report_type);
        }

        $schedules = $query->orderByDesc('created_at')->get();

        $allUserIds = $schedules->pluck('recipient_user_ids')->flatten()->filter()->unique()->values()->all();
        $usersById = empty($allUserIds)
            ? collect()
            : User::query()->whereIn('id', $allUserIds)->get(['id', 'username', 'email', 'avatar'])->keyBy('id');

        $items = $schedules->map(function (AccountsReportSchedule $s) use ($usersById) {
            $reportName = $s->report_type === 'system'
                ? ($s->reportDefinition?->name ?? 'System Report')
                : ($s->customReport?->name ?? 'Custom Report');

            $recipientUsers = collect($s->recipient_user_ids ?? [])
                ->map(fn ($uid) => $usersById->get((int) $uid))
                ->filter()
                ->map(fn (User $u) => [
                    'id'         => $u->id,
                    'name'       => $u->username ?? $u->email,
                    'email'      => $u->email,
                    'avatar_url' => $u->avatar_url,
                ])
                ->values();

            $externalEmails = array_values($s->external_emails ?? []);

            return [
                'id'               => $s->id,
                'report_type'      => $s->report_type,
                'report_id'        => $s->report_type === 'system' ? $s->report_definition_id : $s->custom_report_id,
                'report_name'      => $reportName,
                'schedule_name'    => $s->schedule_name,
                'frequency'        => $s->frequency,
                'frequency_label'  => ucfirst($s->frequency),
                'recurrence_config'=> $s->recurrence_config,
                'timezone'         => $s->timezone,
                'scheduled_by'     => [
                    'user_id' => $s->scheduled_by,
                    'name'    => $s->scheduledBy?->username ?? $s->scheduledBy?->email ?? 'User',
                ],
                'next_scheduled_on'=> $s->next_run_at?->copy()->setTimezone($s->timezone)->toIso8601String(),
                'last_run_at'      => $s->last_run_at?->copy()->setTimezone($s->timezone)->toIso8601String(),
                'email_recipients' => [
                    'users'           => $recipientUsers,
                    'external_emails' => $externalEmails,
                    'total_count'     => $recipientUsers->count() + count($externalEmails),
                ],
                'status'           => $s->status,
                'file_format'      => $s->file_format,
            ];
        });

        if ($request->filled('search')) {
            $needle = strtolower(trim((string) $request->search));
            $items = $items->filter(fn (array $i) => str_contains(strtolower($i['report_name']), $needle)
                || str_contains(strtolower((string) ($i['schedule_name'] ?? '')), $needle));
        }

        return $this->success(['items' => $items->values()], 'Scheduled reports fetched successfully');
    }

    public function formOptions(): JsonResponse
    {
        $user = auth('api')->user();
        $scopeId = $this->accessService->companyScopeId($user->company_id);

        $systemReports = AccountsReportDefinition::query()
            ->where('is_active', true)
            ->where('supports_scheduling', true)
            ->orderBy('sort_order')
            ->get(['id', 'slug', 'name', 'category']);

        $customReports = AccountsCustomReport::query()
            ->where('company_scope_id', $scopeId)
            ->where('created_by', $user->id)
            ->get(['id', 'name', 'category']);

        $users = User::query()
            ->where('status', 'active')
            ->when($user->company_id !== null, fn ($q) => $q->where('company_id', $user->company_id), fn ($q) => $q->whereNull('company_id'))
            ->orderBy('username')
            ->get(['id', 'username', 'email']);

        return $this->success([
            'system_reports' => $systemReports,
            'custom_reports' => $customReports,
            'users'          => $users,
            'frequencies'    => ['hourly', 'daily', 'weekly', 'monthly', 'quarterly', 'yearly'],
            'file_formats'   => ['pdf', 'xlsx', 'csv'],
        ]);
    }

    public function store(StoreReportScheduleRequest $request): JsonResponse
    {
        $user = auth('api')->user();
        $validated = $request->validated();
        $scopeId = $this->accessService->companyScopeId($user->company_id);

        if ($validated['report_type'] === 'system') {
            $def = AccountsReportDefinition::where('is_active', true)->find($validated['report_id']);
            if (!$def || !$def->supports_scheduling) {
                return $this->error('Report definition not found or cannot be scheduled.', 404);
            }
        } else {
            $custom = AccountsCustomReport::find($validated['report_id']);
            if (!$custom || !$this->accessService->canExportCustomReport($user, $custom)) {
                return $this->error('Custom report not found or export permission denied.', 403);
            }
        }

        $validUserIds = [];
        if (!empty($validated['recipient_user_ids'])) {
            $validUserIds = User::query()
                ->where('status', 'active')
                ->when($user->company_id !== null, fn ($q) => $q->where('company_id', $user->company_id), fn ($q) => $q->whereNull('company_id'))
                ->whereIn('id', array_unique(array_map('intval', $validated['recipient_user_ids'])))
                ->pluck('id')
                ->all();
        }

        $tz = $validated['timezone'] ?? 'Asia/Kolkata';
        $startsAt = Carbon::parse($validated['starts_at'], $tz);
        $endsAt = !empty($validated['ends_at']) ? Carbon::parse($validated['ends_at'], $tz) : null;

        $nextRun = $this->nextRunService->computeNextRunUtc(
            $validated['frequency'],
            $validated['recurrence_config'] ?? [],
            $tz,
            $startsAt,
            $endsAt,
            now('UTC')->subSecond()
        );

        $schedule = AccountsReportSchedule::create([
            'company_id'           => $user->company_id,
            'company_scope_id'     => $scopeId,
            'scheduled_by'         => $user->id,
            'report_type'          => $validated['report_type'],
            'report_definition_id' => $validated['report_type'] === 'system' ? $validated['report_id'] : null,
            'custom_report_id'     => $validated['report_type'] === 'custom' ? $validated['report_id'] : null,
            'schedule_name'        => $validated['schedule_name'] ?? null,
            'frequency'            => $validated['frequency'],
            'recurrence_config'    => $validated['recurrence_config'] ?? null,
            'timezone'             => $tz,
            'starts_at'            => $startsAt->copy()->setTimezone('UTC'),
            'ends_at'              => $endsAt?->copy()->setTimezone('UTC'),
            'next_run_at'          => $nextRun,
            'recipient_user_ids'   => $validUserIds,
            'external_emails'      => array_values(array_unique($validated['external_emails'] ?? [])),
            'email_subject'        => $validated['email_subject'] ?? null,
            'email_body'           => $validated['email_body'] ?? null,
            'file_format'          => $validated['file_format'],
            'report_filters'       => $validated['report_filters'] ?? null,
            'status'               => $nextRun ? 'active' : 'completed',
        ]);

        return $this->success($schedule, 'Report schedule created successfully', 201);
    }

    public function show(int $id): JsonResponse
    {
        $user = auth('api')->user();
        $scopeId = $this->accessService->companyScopeId($user->company_id);

        $schedule = AccountsReportSchedule::with(['reportDefinition:id,slug,name', 'customReport:id,name'])
            ->where('company_scope_id', $scopeId)
            ->find($id);

        if (!$schedule) {
            return $this->error('Schedule not found.', 404);
        }

        return $this->success($schedule);
    }

    public function update(UpdateReportScheduleRequest $request, int $id): JsonResponse
    {
        $user = auth('api')->user();
        $scopeId = $this->accessService->companyScopeId($user->company_id);

        $schedule = AccountsReportSchedule::where('company_scope_id', $scopeId)->find($id);
        if (!$schedule) {
            return $this->error('Schedule not found.', 404);
        }

        $validated = $request->validated();
        $tz = $validated['timezone'] ?? $schedule->timezone;
        $frequency = $validated['frequency'] ?? $schedule->frequency;
        $config = $validated['recurrence_config'] ?? ($schedule->recurrence_config ?? []);
        $startsAt = isset($validated['starts_at']) ? Carbon::parse($validated['starts_at'], $tz) : $schedule->starts_at;
        $endsAt = array_key_exists('ends_at', $validated)
            ? ($validated['ends_at'] ? Carbon::parse($validated['ends_at'], $tz) : null)
            : $schedule->ends_at;

        if (isset($validated['recipient_user_ids'])) {
            $validated['recipient_user_ids'] = User::query()
                ->where('status', 'active')
                ->when($user->company_id !== null, fn ($q) => $q->where('company_id', $user->company_id), fn ($q) => $q->whereNull('company_id'))
                ->whereIn('id', array_unique(array_map('intval', $validated['recipient_user_ids'])))
                ->pluck('id')
                ->all();
        }

        $schedule->fill($validated);
        $schedule->timezone = $tz;
        $schedule->starts_at = $startsAt->copy()->setTimezone('UTC');
        $schedule->ends_at = $endsAt?->copy()->setTimezone('UTC');

        if ($schedule->status === 'active') {
            $schedule->next_run_at = $this->nextRunService->computeNextRunUtc(
                $frequency,
                $config,
                $tz,
                $startsAt,
                $endsAt,
                now('UTC')
            );
        }

        $schedule->save();

        return $this->success($schedule, 'Report schedule updated successfully');
    }

    public function toggleStatus(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'required|in:active,paused',
        ]);

        $user = auth('api')->user();
        $scopeId = $this->accessService->companyScopeId($user->company_id);
        $schedule = AccountsReportSchedule::where('company_scope_id', $scopeId)->find($id);

        if (!$schedule) {
            return $this->error('Schedule not found.', 404);
        }

        $nextRun = $schedule->next_run_at;
        if ($validated['status'] === 'active') {
            $nextRun = $this->nextRunService->computeNextRunUtc(
                $schedule->frequency,
                $schedule->recurrence_config ?? [],
                $schedule->timezone,
                $schedule->starts_at,
                $schedule->ends_at,
                now('UTC')
            );
        }

        $schedule->update([
            'status'      => $validated['status'],
            'next_run_at' => $nextRun,
        ]);

        return $this->success($schedule, 'Schedule status updated successfully');
    }

    public function runNow(int $id): JsonResponse
    {
        $user = auth('api')->user();
        $scopeId = $this->accessService->companyScopeId($user->company_id);
        $schedule = AccountsReportSchedule::where('company_scope_id', $scopeId)->find($id);

        if (!$schedule) {
            return $this->error('Schedule not found.', 404);
        }

        RunScheduledReportJob::dispatch($schedule->id, 'manual', $user->id);

        return $this->success(['schedule_id' => $schedule->id], 'Scheduled report queued for immediate execution');
    }

    public function destroy(int $id): JsonResponse
    {
        $user = auth('api')->user();
        $scopeId = $this->accessService->companyScopeId($user->company_id);
        $schedule = AccountsReportSchedule::where('company_scope_id', $scopeId)->find($id);

        if (!$schedule) {
            return $this->error('Schedule not found.', 404);
        }

        $schedule->delete();

        return $this->success(null, 'Schedule deleted successfully');
    }

    public function logs(int $id): JsonResponse
    {
        $user = auth('api')->user();
        $scopeId = $this->accessService->companyScopeId($user->company_id);
        $schedule = AccountsReportSchedule::where('company_scope_id', $scopeId)->find($id);

        if (!$schedule) {
            return $this->error('Schedule not found.', 404);
        }

        $logs = $schedule->logs()->orderByDesc('created_at')->limit(100)->get();

        return $this->success($logs, 'Schedule execution logs fetched successfully');
    }
}
