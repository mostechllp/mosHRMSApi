<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Exports\AccountsTimesheetExport;
use App\Http\Controllers\Api\ApiController;
use App\Models\AccountsProject;
use App\Models\AccountsProjectTask;
use App\Models\AccountsProjectTimeLog;
use App\Models\AccountsTimesheetComment;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

class TimesheetApiController extends ApiController
{
    /**
     * Display a listing of timesheet entries (excludes live running timers).
     */
    public function index(Request $request): JsonResponse
    {
        $query = $this->buildFilteredQuery($request);

        if ($request->boolean('all')) {
            $entries = $query->get()->map(fn ($log) => $this->formatEntry($log));
            return $this->success($entries);
        }

        $perPage = max(1, (int) $request->input('per_page', 20));
        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(fn ($log) => $this->formatEntry($log));

        return $this->success($paginator);
    }

    /**
     * Dropdown options for the New/Edit Timesheet modal (projects with tasks & users).
     */
    public function formOptions(): JsonResponse
    {
        $user = auth('api')->user();

        $projects = AccountsProject::with(['tasks:id,project_id,name,billable', 'users:id,project_id,user_id,name,email'])
            ->when($user && $user->company_id, function ($query) use ($user) {
                $query->where(function ($q) use ($user) {
                    $q->where('company_id', $user->company_id)
                        ->orWhereNull('company_id');
                });
            })
            ->where('status', 'active')
            ->select('id', 'project_name', 'project_code', 'customer_id', 'customer_name', 'billing_method', 'rate_per_hour')
            ->orderBy('project_name')
            ->get();

        $users = User::with('role:id,name')
            ->when($user && $user->company_id, function ($query) use ($user) {
                $query->where(function ($q) use ($user) {
                    $q->where('company_id', $user->company_id)
                        ->orWhereNull('company_id');
                });
            })
            ->select('id', 'username', 'email', 'role_id')
            ->orderBy('username')
            ->get()
            ->map(fn ($u) => [
                'id'    => $u->id,
                'name'  => $u->username,
                'email' => $u->email,
                'role'  => $u->role?->name ?? 'Staff',
            ]);

        return $this->success([
            'projects' => $projects,
            'users'    => $users,
        ]);
    }

    /**
     * Store a new manual timesheet entry.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date'       => 'required|date',
            'project_id' => 'required|exists:accounts_projects,id',
            'task_id'    => 'nullable|exists:accounts_project_tasks,id',
            'task_name'  => 'nullable|string|max:255',
            'user_id'    => 'nullable|exists:users,id',
            'user_name'  => 'nullable|string|max:255',
            'time_spent' => 'required', // accepts "HH:MM" (e.g. "02:30") or numeric decimal hours (e.g. 2.5)
            'billable'   => 'nullable|boolean',
            'status'     => 'nullable|in:unbilled,billed,non_billable,Unbilled,Billed',
            'notes'      => 'nullable|string|max:2000',
        ]);

        $durationSeconds = $this->parseTimeToSeconds($validated['time_spent']);
        if ($durationSeconds <= 0) {
            return $this->error('Please enter a valid duration (e.g. 02:30 or 2.5).', 422);
        }

        $authUser = auth('api')->user();
        $project = AccountsProject::find($validated['project_id']);

        $taskName = $validated['task_name'] ?? null;
        if (!$taskName && !empty($validated['task_id'])) {
            $taskName = AccountsProjectTask::find($validated['task_id'])?->name;
        }

        $userName = $validated['user_name'] ?? null;
        if (!$userName && !empty($validated['user_id'])) {
            $userName = User::find($validated['user_id'])?->username;
        }
        $userName = $userName ?: ($authUser?->username ?? 'Admin');

        $billable = array_key_exists('billable', $validated) ? (bool) $validated['billable'] : true;
        $status = strtolower($validated['status'] ?? ($billable ? 'unbilled' : 'non_billable'));
        $billed = $status === 'billed';

        $entry = AccountsProjectTimeLog::create([
            'company_id'       => $authUser?->company_id ?? $project?->company_id,
            'project_id'       => $validated['project_id'],
            'task_id'          => $validated['task_id'] ?? null,
            'task_name'        => $taskName ?: 'General Task',
            'user_id'          => $validated['user_id'] ?? $authUser?->id,
            'user_name'        => $userName,
            'date'             => $validated['date'],
            'started_at'       => now(),
            'ended_at'         => now(),
            'duration_seconds' => $durationSeconds,
            'is_running'       => false,
            'billable'         => $billable,
            'billed'           => $billed,
            'status'           => $status,
            'notes'            => $validated['notes'] ?? null,
        ]);

        $entry->load(['project:id,project_name,project_code,customer_name,rate_per_hour,billing_method', 'task:id,name', 'comments']);

        return $this->success($this->formatEntry($entry), 'Time entry created successfully', 201);
    }

    /**
     * Display a single timesheet entry with its comments.
     */
    public function show($id): JsonResponse
    {
        $entry = $this->findScopedEntry($id);
        if (!$entry) {
            return $this->error('Timesheet entry not found', 404);
        }

        $entry->load([
            'project:id,project_name,project_code,customer_name,rate_per_hour,billing_method',
            'task:id,name',
            'comments',
        ]);

        return $this->success($this->formatEntry($entry));
    }

    /**
     * Update an existing timesheet entry.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $entry = $this->findScopedEntry($id);
        if (!$entry) {
            return $this->error('Timesheet entry not found', 404);
        }

        $validated = $request->validate([
            'date'       => 'sometimes|required|date',
            'project_id' => 'sometimes|required|exists:accounts_projects,id',
            'task_id'    => 'nullable|exists:accounts_project_tasks,id',
            'task_name'  => 'nullable|string|max:255',
            'user_id'    => 'nullable|exists:users,id',
            'user_name'  => 'nullable|string|max:255',
            'time_spent' => 'sometimes|required',
            'billable'   => 'nullable|boolean',
            'status'     => 'nullable|in:unbilled,billed,non_billable,Unbilled,Billed',
            'notes'      => 'nullable|string|max:2000',
        ]);

        $durationSeconds = $entry->duration_seconds;
        if ($request->has('time_spent')) {
            $parsed = $this->parseTimeToSeconds($validated['time_spent']);
            if ($parsed <= 0) {
                return $this->error('Please enter a valid duration (e.g. 02:30 or 2.5).', 422);
            }
            $durationSeconds = $parsed;
        }

        $taskName = $request->has('task_name') ? $validated['task_name'] : $entry->task_name;
        if ($request->filled('task_id') && !$request->filled('task_name')) {
            $taskName = AccountsProjectTask::find($validated['task_id'])?->name ?? $taskName;
        }

        $userName = $request->has('user_name') ? $validated['user_name'] : $entry->user_name;
        if ($request->filled('user_id') && !$request->filled('user_name')) {
            $userName = User::find($validated['user_id'])?->username ?? $userName;
        }

        $billable = $request->has('billable') ? (bool) $validated['billable'] : $entry->billable;
        $status = $request->has('status')
            ? strtolower($validated['status'])
            : ($billable ? ($entry->billed ? 'billed' : 'unbilled') : 'non_billable');

        $entry->update([
            'date'             => $validated['date'] ?? $entry->date,
            'project_id'       => $validated['project_id'] ?? $entry->project_id,
            'task_id'          => $request->has('task_id') ? $validated['task_id'] : $entry->task_id,
            'task_name'        => $taskName,
            'user_id'          => $request->has('user_id') ? $validated['user_id'] : $entry->user_id,
            'user_name'        => $userName,
            'duration_seconds' => $durationSeconds,
            'billable'         => $billable,
            'billed'           => $status === 'billed',
            'status'           => $status,
            'notes'            => $request->has('notes') ? $validated['notes'] : $entry->notes,
        ]);

        $entry->load(['project:id,project_name,project_code,customer_name,rate_per_hour,billing_method', 'task:id,name', 'comments']);

        return $this->success($this->formatEntry($entry), 'Time entry updated successfully');
    }

    /**
     * Delete a timesheet entry.
     */
    public function destroy($id): JsonResponse
    {
        $entry = $this->findScopedEntry($id);
        if (!$entry) {
            return $this->error('Timesheet entry not found', 404);
        }

        $entry->delete();

        return $this->success(null, 'Time entry deleted successfully');
    }

    // =========================================================================
    // ── Comments (for Timesheet detail drawer) ───────────────────────────────
    // =========================================================================

    public function addComment(Request $request, $id): JsonResponse
    {
        $entry = $this->findScopedEntry($id);
        if (!$entry) {
            return $this->error('Timesheet entry not found', 404);
        }

        $validated = $request->validate([
            'comment' => 'required|string|max:2000',
        ]);

        $authUser = auth('api')->user();

        $comment = $entry->comments()->create([
            'user_id'   => $authUser?->id,
            'user_name' => $authUser?->username ?? 'Admin',
            'comment'   => trim($validated['comment']),
        ]);

        return $this->success($comment, 'Comment added', 201);
    }

    public function deleteComment($id, $commentId): JsonResponse
    {
        $entry = $this->findScopedEntry($id);
        if (!$entry) {
            return $this->error('Timesheet entry not found', 404);
        }

        $comment = AccountsTimesheetComment::where('time_log_id', $entry->id)->find($commentId);
        if (!$comment) {
            return $this->error('Comment not found', 404);
        }

        $comment->delete();

        return $this->success(null, 'Comment deleted');
    }

    // =========================================================================
    // ── Export (XLSX, CSV, PDF) ──────────────────────────────────────────────
    // =========================================================================

    public function export(Request $request)
    {
        $format = strtolower($request->input('format', 'xlsx'));
        if ($format === 'pdf') {
            return $this->exportPdf($request);
        }

        return $this->exportExcel($request);
    }

    public function exportExcel(Request $request)
    {
        $entries = $this->buildFilteredQuery($request)->get();
        $rows = $this->prepareExportRows($entries);
        $filename = 'accounts_timesheets_' . now()->format('YmdHis');

        $format = strtolower($request->input('format', 'xlsx'));
        if ($format === 'csv') {
            return Excel::download(new AccountsTimesheetExport($rows), $filename . '.csv', \Maatwebsite\Excel\Excel::CSV);
        }

        return Excel::download(new AccountsTimesheetExport($rows), $filename . '.xlsx', \Maatwebsite\Excel\Excel::XLSX);
    }

    public function exportPdf(Request $request)
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $entries = $this->buildFilteredQuery($request)->get();
        $export = new AccountsTimesheetExport($this->prepareExportRows($entries));

        $pdf = Pdf::loadView('reports.generic_pdf', [
            'data'     => $export->array(),
            'headings' => $export->headings(),
            'title'    => 'Accounts Timesheets Report',
        ])->setPaper('a4', 'landscape');

        return $pdf->download('accounts_timesheets_' . now()->format('YmdHis') . '.pdf');
    }

    // =========================================================================
    // ── Private Helpers ──────────────────────────────────────────────────────
    // =========================================================================

    private function buildFilteredQuery(Request $request)
    {
        $query = AccountsProjectTimeLog::with([
            'project:id,project_name,project_code,customer_name,rate_per_hour,billing_method',
            'task:id,name',
            'comments',
        ])
            ->where('is_running', false)
            ->latest('date')
            ->latest('id');

        $user = auth('api')->user();
        if ($user && $user->company_id) {
            $query->where(function ($q) use ($user) {
                $q->where('company_id', $user->company_id)
                    ->orWhereNull('company_id');
            });
        }

        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('user_name', 'like', "%{$search}%")
                    ->orWhere('task_name', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%")
                    ->orWhereHas('project', function ($pq) use ($search) {
                        $pq->where('project_name', 'like', "%{$search}%")
                            ->orWhere('customer_name', 'like', "%{$search}%");
                    })
                    ->orWhereHas('task', function ($tq) use ($search) {
                        $tq->where('name', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('project_id')) {
            $query->where('project_id', $request->project_id);
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }

        if ($request->filled('billable')) {
            $billable = filter_var($request->billable, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($billable !== null) {
                $query->where('billable', $billable);
            }
        }

        if ($request->filled('status')) {
            $query->where('status', strtolower($request->status));
        }

        if ($request->filled('date_from')) {
            $query->whereDate('date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('date', '<=', $request->date_to);
        }

        return $query;
    }

    private function findScopedEntry($id): ?AccountsProjectTimeLog
    {
        $user = auth('api')->user();

        return AccountsProjectTimeLog::query()
            ->when($user && $user->company_id, function ($query) use ($user) {
                $query->where(function ($q) use ($user) {
                    $q->where('company_id', $user->company_id)
                        ->orWhereNull('company_id');
                });
            })
            ->find($id);
    }

    private function parseTimeToSeconds($value): int
    {
        if (is_numeric($value)) {
            return (int) round(((float) $value) * 3600);
        }

        $str = trim((string) $value);
        if (preg_match('/^(\d{1,2}):(\d{1,2})(?::(\d{1,2}))?$/', $str, $m)) {
            $hours = (int) $m[1];
            $minutes = (int) $m[2];
            $seconds = isset($m[3]) ? (int) $m[3] : 0;
            return ($hours * 3600) + ($minutes * 60) + $seconds;
        }

        return 0;
    }

    private function formatSecondsToHHMM(int $seconds): string
    {
        $totalMinutes = (int) floor($seconds / 60);
        $hrs = (int) floor($totalMinutes / 60);
        $mins = $totalMinutes % 60;

        return sprintf('%02d:%02d', $hrs, $mins);
    }

    private function formatEntry(AccountsProjectTimeLog $log): array
    {
        $statusLabel = match ($log->status) {
            'billed'       => 'Billed',
            'non_billable' => 'Non-billable',
            default        => $log->billed ? 'Billed' : ($log->billable ? 'Unbilled' : 'Non-billable'),
        };

        return [
            'id'               => $log->id,
            'date'             => $log->date ? $log->date->format('Y-m-d') : null,
            'project_id'       => $log->project_id,
            'project_name'     => $log->project?->project_name ?? '',
            'customer_name'    => $log->project?->customer_name ?? '',
            'task_id'          => $log->task_id,
            'task_name'        => $log->task?->name ?? $log->task_name ?? 'General Task',
            'user_id'          => $log->user_id,
            'user_name'        => $log->user_name ?? 'Admin',
            'duration_seconds' => (int) ($log->duration_seconds ?? 0),
            'hours'            => $this->formatSecondsToHHMM((int) ($log->duration_seconds ?? 0)),
            'billable'         => (bool) $log->billable,
            'billed'           => (bool) $log->billed,
            'status'           => $statusLabel,
            'notes'            => $log->notes ?? '',
            'comments'         => $log->relationLoaded('comments') ? $log->comments : [],
            'created_at'       => $log->created_at,
            'updated_at'       => $log->updated_at,
        ];
    }

    private function prepareExportRows($entries): array
    {
        $rows = [];
        foreach ($entries as $log) {
            $formatted = $this->formatEntry($log);
            $rows[] = [
                $formatted['date'] ?? '-',
                $formatted['project_name'] ?: '-',
                $formatted['customer_name'] ?: '-',
                $formatted['task_name'] ?: '-',
                $formatted['user_name'] ?: '-',
                $formatted['hours'],
                $formatted['billable'] ? 'Yes' : 'No',
                $formatted['status'],
                $formatted['notes'],
            ];
        }

        return $rows;
    }
}