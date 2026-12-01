<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Exports\AccountsProjectExport;
use App\Http\Controllers\Api\ApiController;
use App\Models\AccountsCustomer;
use App\Models\AccountsProject;
use App\Models\AccountsProjectPreference;
use App\Models\AccountsProjectTimeLog;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;

class ProjectApiController extends ApiController
{
    /**
     * Display a listing of accounts projects with filters & computed stats.
     */
    public function index(Request $request): JsonResponse
    {
        $query = $this->buildFilteredQuery($request);

        if ($request->boolean('all')) {
            $projects = $query->get()->map(fn ($p) => $this->appendComputedStats($p));
            return $this->success($projects);
        }

        $perPage = max(1, (int) $request->input('per_page', 15));
        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(fn ($p) => $this->appendComputedStats($p));

        return $this->success($paginator);
    }

    /**
     * Dropdown / form options for creating or editing a project.
     */
    public function formOptions(): JsonResponse
    {
        $user = auth('api')->user();

        $customers = AccountsCustomer::query()
            ->when($user && $user->company_id, function ($query) use ($user) {
                $query->where(function ($q) use ($user) {
                    $q->where('company_id', $user->company_id)
                        ->orWhereNull('company_id');
                });
            })
            ->where('status', 'active')
            ->select('id', 'display_name', 'company_name', 'email')
            ->orderBy('display_name')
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
            'customers'       => $customers,
            'users'           => $users,
            'billing_methods' => [
                'Hourly Rate Per Project',
                'Fixed Cost',
                'Hourly Rate Per Task',
            ],
            'preferences'     => $this->resolveCompanyPreferences($user),
        ]);
    }

    /**
     * Store a newly created accounts project.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'project_name'          => 'required|string|max:255',
            'project_code'          => 'nullable|string|max:100',
            'customer_id'           => 'nullable|exists:accounts_customers,id',
            'customer_name'         => 'required_without:customer_id|nullable|string|max:255',
            'billing_method'        => 'required|string|max:100',
            'rate_per_hour'         => 'nullable|numeric|min:0',
            'description'           => 'nullable|string|max:2000',
            'cost_budget'           => 'nullable|numeric|min:0',
            'revenue_budget'        => 'nullable|numeric|min:0',
            'budget_hours'          => 'nullable|numeric|min:0',
            'watchlist'             => 'nullable|boolean',
            'status'                => 'nullable|in:active,inactive,completed,Active,Inactive,Completed',
            'tasks'                 => 'nullable|array',
            'tasks.*.name'          => 'nullable|string|max:255',
            'tasks.*.description'   => 'nullable|string',
            'tasks.*.billable'      => 'nullable|boolean',
            'tasks.*.rate_per_hour' => 'nullable|numeric|min:0',
            'users'                 => 'nullable|array',
            'users.*.user_id'       => 'nullable|exists:users,id',
            'users.*.name'          => 'required_with:users|string|max:255',
            'users.*.email'         => 'nullable|email|max:255',
            'users.*.role'          => 'nullable|string|max:100',
        ]);

        $authUser = auth('api')->user();

        $customerName = $validated['customer_name'] ?? null;
        if (!$customerName && !empty($validated['customer_id'])) {
            $customer = AccountsCustomer::find($validated['customer_id']);
            $customerName = $customer?->display_name ?? $customer?->company_name;
        }

        $project = DB::transaction(function () use ($validated, $authUser, $customerName) {
            $project = AccountsProject::create([
                'company_id'     => $authUser?->company_id,
                'project_name'   => $validated['project_name'],
                'project_code'   => $validated['project_code'] ?? null,
                'customer_id'    => $validated['customer_id'] ?? null,
                'customer_name'  => $customerName,
                'billing_method' => $validated['billing_method'],
                'rate_per_hour'  => (float) ($validated['rate_per_hour'] ?? 0),
                'description'    => $validated['description'] ?? null,
                'cost_budget'    => isset($validated['cost_budget']) ? (float) $validated['cost_budget'] : null,
                'revenue_budget' => isset($validated['revenue_budget']) ? (float) $validated['revenue_budget'] : null,
                'budget_hours'   => isset($validated['budget_hours']) ? (float) $validated['budget_hours'] : null,
                'watchlist'      => $validated['watchlist'] ?? true,
                'status'         => strtolower($validated['status'] ?? 'active'),
                'created_by'     => $authUser?->id,
            ]);

            $this->syncTasks($project, $validated['tasks'] ?? []);
            $this->syncUsers($project, $validated['users'] ?? []);

            return $project;
        });

        $project->load(['customer:id,display_name,company_name,email', 'tasks', 'users', 'timeLogs.task:id,name,rate_per_hour']);

        return $this->success(
            $this->appendComputedStats($project),
            'Project created successfully',
            201
        );
    }

    /**
     * Display the specified project.
     */
    public function show($id): JsonResponse
    {
        $project = $this->findScopedProject($id);
        if (!$project) {
            return $this->error('Project not found', 404);
        }

        $project->load([
            'customer:id,display_name,company_name,email',
            'tasks',
            'users',
            'timeLogs' => fn ($q) => $q->with('task:id,name,rate_per_hour')->latest('date')->latest('id'),
        ]);

        return $this->success($this->appendComputedStats($project));
    }

    /**
     * Update the specified project.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $project = $this->findScopedProject($id);
        if (!$project) {
            return $this->error('Project not found', 404);
        }

        $validated = $request->validate([
            'project_name'          => 'sometimes|required|string|max:255',
            'project_code'          => 'nullable|string|max:100',
            'customer_id'           => 'nullable|exists:accounts_customers,id',
            'customer_name'         => 'nullable|string|max:255',
            'billing_method'        => 'sometimes|required|string|max:100',
            'rate_per_hour'         => 'nullable|numeric|min:0',
            'description'           => 'nullable|string|max:2000',
            'cost_budget'           => 'nullable|numeric|min:0',
            'revenue_budget'        => 'nullable|numeric|min:0',
            'budget_hours'          => 'nullable|numeric|min:0',
            'watchlist'             => 'nullable|boolean',
            'status'                => 'nullable|in:active,inactive,completed,Active,Inactive,Completed',
            'tasks'                 => 'nullable|array',
            'tasks.*.name'          => 'nullable|string|max:255',
            'tasks.*.description'   => 'nullable|string',
            'tasks.*.billable'      => 'nullable|boolean',
            'tasks.*.rate_per_hour' => 'nullable|numeric|min:0',
            'users'                 => 'nullable|array',
            'users.*.user_id'       => 'nullable|exists:users,id',
            'users.*.name'          => 'required_with:users|string|max:255',
            'users.*.email'         => 'nullable|email|max:255',
            'users.*.role'          => 'nullable|string|max:100',
        ]);

        $authUser = auth('api')->user();

        DB::transaction(function () use ($request, $project, $validated, $authUser) {
            $customerName = $validated['customer_name'] ?? $project->customer_name;
            if ($request->filled('customer_id') && !$request->filled('customer_name')) {
                $customer = AccountsCustomer::find($validated['customer_id']);
                $customerName = $customer?->display_name ?? $customer?->company_name ?? $customerName;
            }

            $project->update([
                'project_name'   => $validated['project_name'] ?? $project->project_name,
                'project_code'   => $request->has('project_code') ? $validated['project_code'] : $project->project_code,
                'customer_id'    => $request->has('customer_id') ? $validated['customer_id'] : $project->customer_id,
                'customer_name'  => $customerName,
                'billing_method' => $validated['billing_method'] ?? $project->billing_method,
                'rate_per_hour'  => $request->has('rate_per_hour') ? (float) ($validated['rate_per_hour'] ?? 0) : $project->rate_per_hour,
                'description'    => $request->has('description') ? $validated['description'] : $project->description,
                'cost_budget'    => $request->has('cost_budget') ? ($validated['cost_budget'] !== null ? (float) $validated['cost_budget'] : null) : $project->cost_budget,
                'revenue_budget' => $request->has('revenue_budget') ? ($validated['revenue_budget'] !== null ? (float) $validated['revenue_budget'] : null) : $project->revenue_budget,
                'budget_hours'   => $request->has('budget_hours') ? ($validated['budget_hours'] !== null ? (float) $validated['budget_hours'] : null) : $project->budget_hours,
                'watchlist'      => $request->has('watchlist') ? (bool) $validated['watchlist'] : $project->watchlist,
                'status'         => $request->has('status') ? strtolower($validated['status']) : $project->status,
                'updated_by'     => $authUser?->id,
            ]);

            if ($request->has('tasks')) {
                $project->tasks()->delete();
                $this->syncTasks($project, $validated['tasks'] ?? []);
            }

            if ($request->has('users')) {
                $project->users()->delete();
                $this->syncUsers($project, $validated['users'] ?? []);
            }
        });

        $fresh = $project->fresh([
            'customer:id,display_name,company_name,email',
            'tasks',
            'users',
            'timeLogs' => fn ($q) => $q->with('task:id,name,rate_per_hour')->latest('date')->latest('id'),
        ]);

        return $this->success(
            $this->appendComputedStats($fresh),
            'Project updated successfully'
        );
    }

    /**
     * Soft-delete the specified project.
     */
    public function destroy($id): JsonResponse
    {
        $project = $this->findScopedProject($id);
        if (!$project) {
            return $this->error('Project not found', 404);
        }

        $project->delete();

        return $this->success(null, 'Project deleted successfully');
    }

    // =========================================================================
    // ── Timer & Time Logs ────────────────────────────────────────────────────
    // =========================================================================

    /**
     * Get the currently running timer for the authenticated user.
     */
    public function activeTimer(): JsonResponse
    {
        $user = auth('api')->user();

        $timer = AccountsProjectTimeLog::with(['project:id,project_name,project_code,customer_name', 'task:id,name'])
            ->where('is_running', true)
            ->when($user, fn ($q) => $q->where('user_id', $user->id))
            ->latest('started_at')
            ->first();

        if (!$timer) {
            return $this->success(null);
        }

        $elapsed = $timer->started_at
            ? max(0, (int) round(abs(now()->diffInSeconds($timer->started_at))))
            : 0;

        $payload = $timer->toArray();
        $payload['elapsed_seconds'] = $elapsed;

        return $this->success($payload);
    }

    /**
     * Start a live timer on a project.
     */
    public function startTimer(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'project_id' => 'required|exists:accounts_projects,id',
            'task_id'    => 'nullable|exists:accounts_project_tasks,id',
            'billable'   => 'nullable|boolean',
            'notes'      => 'nullable|string|max:1000',
        ]);

        $project = $this->findScopedProject($validated['project_id']);
        if (!$project) {
            return $this->error('Project not found', 404);
        }

        $user = auth('api')->user();

        // Check if user already has an active running timer
        $existing = AccountsProjectTimeLog::where('is_running', true)
            ->when($user, fn ($q) => $q->where('user_id', $user->id))
            ->first();

        if ($existing) {
            return $this->error('A timer is already running. Stop or discard it before starting a new one.', 422);
        }

        $prefs = $this->resolveCompanyPreferences($user);

        $timer = AccountsProjectTimeLog::create([
            'company_id'       => $user?->company_id ?? $project->company_id,
            'project_id'       => $project->id,
            'task_id'          => $validated['task_id'] ?? null,
            'user_id'          => $user?->id,
            'user_name'        => $user?->username ?? 'Admin',
            'date'             => now()->toDateString(),
            'started_at'       => now(),
            'ended_at'         => null,
            'duration_seconds' => 0,
            'is_running'       => true,
            'billable'         => $request->has('billable') ? (bool) $validated['billable'] : (bool) $prefs['default_billable'],
            'billed'           => false,
            'notes'            => $validated['notes'] ?? null,
        ]);

        $timer->load(['project:id,project_name,project_code,customer_name', 'task:id,name']);
        $payload = $timer->toArray();
        $payload['elapsed_seconds'] = 0;

        return $this->success($payload, 'Timer started', 201);
    }

    /**
     * Stop the active running timer and log elapsed duration.
     */
    public function stopTimer(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'timer_id' => 'nullable|exists:accounts_project_time_logs,id',
            'task_id'  => 'nullable|exists:accounts_project_tasks,id',
            'billable' => 'nullable|boolean',
            'notes'    => 'nullable|string|max:1000',
        ]);

        $user = auth('api')->user();

        $query = AccountsProjectTimeLog::where('is_running', true);
        if (!empty($validated['timer_id'])) {
            $query->where('id', $validated['timer_id']);
        } elseif ($user) {
            $query->where('user_id', $user->id);
        }

        $timer = $query->latest('started_at')->first();
        if (!$timer) {
            return $this->error('No active timer found', 404);
        }

        $endedAt = now();
        $rawSeconds = $timer->started_at
            ? max(1, (int) round(abs($endedAt->diffInSeconds($timer->started_at))))
            : 60;

        // Apply rounding preference if configured
        $prefs = $this->resolveCompanyPreferences($user);
        $roundMins = (int) ($prefs['round_time_to_minutes'] ?? 0);
        $finalSeconds = $roundMins > 0
            ? (int) (ceil($rawSeconds / ($roundMins * 60)) * ($roundMins * 60))
            : $rawSeconds;

        $timer->update([
            'ended_at'         => $endedAt,
            'duration_seconds' => $finalSeconds,
            'is_running'       => false,
            'task_id'          => $request->has('task_id') ? $validated['task_id'] : $timer->task_id,
            'billable'         => $request->has('billable') ? (bool) $validated['billable'] : $timer->billable,
            'notes'            => $request->has('notes') ? $validated['notes'] : $timer->notes,
        ]);

        $project = AccountsProject::with([
            'customer:id,display_name,company_name,email',
            'tasks',
            'users',
            'timeLogs' => fn ($q) => $q->with('task:id,name,rate_per_hour')->latest('date')->latest('id'),
        ])->find($timer->project_id);

        return $this->success([
            'time_log' => $timer->fresh(['project:id,project_name', 'task:id,name']),
            'project'  => $project ? $this->appendComputedStats($project) : null,
        ], 'Time logged successfully');
    }

    /**
     * Discard the currently running timer without saving a log.
     */
    public function discardTimer(Request $request): JsonResponse
    {
        $user = auth('api')->user();

        $query = AccountsProjectTimeLog::where('is_running', true);
        if ($request->filled('timer_id')) {
            $query->where('id', $request->timer_id);
        } elseif ($user) {
            $query->where('user_id', $user->id);
        }

        $timer = $query->latest('started_at')->first();
        if (!$timer) {
            return $this->error('No active timer found', 404);
        }

        $timer->delete();

        return $this->success(null, 'Timer discarded');
    }

    /**
     * Log manual time directly against a project.
     */
    public function storeTimeLog(Request $request, $projectId): JsonResponse
    {
        $project = $this->findScopedProject($projectId);
        if (!$project) {
            return $this->error('Project not found', 404);
        }

        $validated = $request->validate([
            'task_id'  => 'nullable|exists:accounts_project_tasks,id',
            'date'     => 'nullable|date',
            'hours'    => 'required|numeric|min:0.01|max:24',
            'billable' => 'nullable|boolean',
            'notes'    => 'nullable|string|max:1000',
        ]);

        $user = auth('api')->user();
        $prefs = $this->resolveCompanyPreferences($user);
        $seconds = (int) round(((float) $validated['hours']) * 3600);

        $log = AccountsProjectTimeLog::create([
            'company_id'       => $user?->company_id ?? $project->company_id,
            'project_id'       => $project->id,
            'task_id'          => $validated['task_id'] ?? null,
            'user_id'          => $user?->id,
            'user_name'        => $user?->username ?? 'Admin',
            'date'             => $validated['date'] ?? now()->toDateString(),
            'started_at'       => now(),
            'ended_at'         => now(),
            'duration_seconds' => max(60, $seconds),
            'is_running'       => false,
            'billable'         => $request->has('billable') ? (bool) $validated['billable'] : (bool) $prefs['default_billable'],
            'billed'           => false,
            'notes'            => $validated['notes'] ?? null,
        ]);

        $project->load([
            'customer:id,display_name,company_name,email',
            'tasks',
            'users',
            'timeLogs' => fn ($q) => $q->with('task:id,name,rate_per_hour')->latest('date')->latest('id'),
        ]);

        return $this->success([
            'time_log' => $log->load('task:id,name'),
            'project'  => $this->appendComputedStats($project),
        ], 'Time entry logged successfully', 201);
    }

    /**
     * Delete a logged time entry.
     */
    public function destroyTimeLog($timeLogId): JsonResponse
    {
        $log = AccountsProjectTimeLog::find($timeLogId);
        if (!$log) {
            return $this->error('Time log not found', 404);
        }

        $projectId = $log->project_id;
        $log->delete();

        $project = AccountsProject::with([
            'customer:id,display_name,company_name,email',
            'tasks',
            'users',
            'timeLogs' => fn ($q) => $q->with('task:id,name,rate_per_hour')->latest('date')->latest('id'),
        ])->find($projectId);

        return $this->success([
            'deleted_id' => $timeLogId,
            'project'    => $project ? $this->appendComputedStats($project) : null,
        ], 'Time log deleted successfully');
    }

    // =========================================================================
    // ── Export (XLSX, CSV, PDF) ──────────────────────────────────────────────
    // =========================================================================

    /**
     * Unified Export for Accounts Projects (supports format=xlsx, csv, pdf).
     */
    public function export(Request $request)
    {
        $format = strtolower($request->input('format', 'xlsx'));
        if ($format === 'pdf') {
            return $this->exportPdf($request);
        }

        return $this->exportExcel($request);
    }

    /**
     * Export Accounts Projects to Excel or CSV.
     */
    public function exportExcel(Request $request)
    {
        $projects = $this->buildFilteredQuery($request)->get()->map(fn ($p) => $this->appendComputedStats($p));
        $rows = $this->prepareExportRows($projects);
        $filename = 'accounts_projects_' . now()->format('YmdHis');

        $format = strtolower($request->input('format', 'xlsx'));
        if ($format === 'csv') {
            return Excel::download(new AccountsProjectExport($rows), $filename . '.csv', \Maatwebsite\Excel\Excel::CSV);
        }

        return Excel::download(new AccountsProjectExport($rows), $filename . '.xlsx', \Maatwebsite\Excel\Excel::XLSX);
    }

    /**
     * Export Accounts Projects to PDF.
     */
    public function exportPdf(Request $request)
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $projects = $this->buildFilteredQuery($request)->get()->map(fn ($p) => $this->appendComputedStats($p));
        $export = new AccountsProjectExport($this->prepareExportRows($projects));

        $pdf = Pdf::loadView('reports.generic_pdf', [
            'data'     => $export->array(),
            'headings' => $export->headings(),
            'title'    => 'Accounts Projects Report',
        ])->setPaper('a4', 'landscape');

        return $pdf->download('accounts_projects_' . now()->format('YmdHis') . '.pdf');
    }

    // =========================================================================
    // ── Preferences ──────────────────────────────────────────────────────────
    // =========================================================================

    /**
     * Get project & time-tracking preferences for the current company.
     */
    public function getPreferences(): JsonResponse
    {
        $user = auth('api')->user();

        return $this->success($this->resolveCompanyPreferences($user));
    }

    /**
     * Update project & time-tracking preferences.
     */
    public function updatePreferences(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'default_billing_method' => 'nullable|in:Hourly Rate Per Project,Fixed Cost,Hourly Rate Per Task',
            'default_rate_per_hour'  => 'nullable|numeric|min:0',
            'default_billable'       => 'nullable|boolean',
            'round_time_to_minutes'  => 'nullable|integer|in:0,5,15,30,60',
            'auto_add_to_watchlist'  => 'nullable|boolean',
            'time_format'            => 'nullable|in:HH:MM,decimal',
        ]);

        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $pref = AccountsProjectPreference::updateOrCreate(
            ['company_id' => $companyId],
            [
                'default_billing_method' => $validated['default_billing_method'] ?? 'Hourly Rate Per Project',
                'default_rate_per_hour'  => (float) ($validated['default_rate_per_hour'] ?? 0),
                'default_billable'       => $validated['default_billable'] ?? true,
                'round_time_to_minutes'  => (int) ($validated['round_time_to_minutes'] ?? 0),
                'auto_add_to_watchlist'  => $validated['auto_add_to_watchlist'] ?? true,
                'time_format'            => $validated['time_format'] ?? 'HH:MM',
                'updated_by'             => $user?->id,
            ]
        );

        return $this->success($pref, 'Preferences saved successfully');
    }

    // =========================================================================
    // ── Private Helpers ──────────────────────────────────────────────────────
    // =========================================================================

    private function buildFilteredQuery(Request $request)
    {
        $query = AccountsProject::with([
            'customer:id,display_name,company_name,email',
            'tasks',
            'users',
            'timeLogs' => fn ($q) => $q->with('task:id,name,rate_per_hour')->latest('date')->latest('id'),
        ])->latest();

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
                $q->where('project_name', 'like', "%{$search}%")
                    ->orWhere('project_code', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('billing_method', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', strtolower($request->status));
        }

        if ($request->filled('billing_method')) {
            $query->where('billing_method', $request->billing_method);
        }

        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->customer_id);
        }

        if ($request->filled('watchlist')) {
            $watchlist = filter_var($request->watchlist, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($watchlist !== null) {
                $query->where('watchlist', $watchlist);
            }
        }

        return $query;
    }

    private function findScopedProject($id): ?AccountsProject
    {
        $user = auth('api')->user();

        return AccountsProject::query()
            ->when($user && $user->company_id, function ($query) use ($user) {
                $query->where(function ($q) use ($user) {
                    $q->where('company_id', $user->company_id)
                        ->orWhereNull('company_id');
                });
            })
            ->find($id);
    }

    private function resolveCompanyPreferences($user): array
    {
        $pref = AccountsProjectPreference::query()
            ->where('company_id', $user?->company_id)
            ->first();

        return [
            'default_billing_method' => $pref?->default_billing_method ?? 'Hourly Rate Per Project',
            'default_rate_per_hour'  => (float) ($pref?->default_rate_per_hour ?? 0),
            'default_billable'       => $pref ? (bool) $pref->default_billable : true,
            'round_time_to_minutes'  => (int) ($pref?->round_time_to_minutes ?? 0),
            'auto_add_to_watchlist'  => $pref ? (bool) $pref->auto_add_to_watchlist : true,
            'time_format'            => $pref?->time_format ?? 'HH:MM',
        ];
    }

    private function appendComputedStats(AccountsProject $project): AccountsProject
    {
        $logs = $project->relationLoaded('timeLogs')
            ? $project->timeLogs->where('is_running', false)
            : collect();

        $loggedSeconds = 0;
        $billableSeconds = 0;
        $billedSeconds = 0;
        $unbilledSeconds = 0;
        $unbilledAmount = 0.0;
        $loggedAmount = 0.0;
        $billableAmount = 0.0;
        $billedAmount = 0.0;

        $projectRate = (float) ($project->rate_per_hour ?? 0);
        $isHourlyProject = strtolower((string) $project->billing_method) === 'hourly rate per project';
        $isHourlyTask = strtolower((string) $project->billing_method) === 'hourly rate per task';

        foreach ($logs as $log) {
            $sec = (int) ($log->duration_seconds ?? 0);
            $hours = $sec / 3600;
            $rate = $isHourlyTask
                ? (float) ($log->task?->rate_per_hour ?? $projectRate)
                : ($isHourlyProject ? $projectRate : 0.0);
            $amt = $hours * $rate;

            $loggedSeconds += $sec;
            $loggedAmount += $amt;

            if ($log->billable) {
                $billableSeconds += $sec;
                $billableAmount += $amt;

                if ($log->billed) {
                    $billedSeconds += $sec;
                    $billedAmount += $amt;
                } else {
                    $unbilledSeconds += $sec;
                    $unbilledAmount += $amt;
                }
            }
        }

        $project->setAttribute('stats', [
            'loggedHours'    => $this->formatSeconds($loggedSeconds),
            'billableHours'  => $this->formatSeconds($billableSeconds),
            'billedHours'    => $this->formatSeconds($billedSeconds),
            'unbilledHours'  => $this->formatSeconds($unbilledSeconds),
            'loggedSeconds'  => $loggedSeconds,
            'loggedAmount'   => round($loggedAmount, 2),
            'billableAmount' => round($billableAmount, 2),
            'billedAmount'   => round($billedAmount, 2),
            'unbilledAmount' => round($unbilledAmount, 2),
        ]);

        return $project;
    }

    private function formatSeconds(int $seconds): string
    {
        $totalMinutes = (int) floor($seconds / 60);
        $hrs = (int) floor($totalMinutes / 60);
        $mins = $totalMinutes % 60;

        return sprintf('%02d:%02d', $hrs, $mins);
    }

    private function prepareExportRows($projects): array
    {
        $rows = [];
        foreach ($projects as $project) {
            $stats = $project->stats ?? [];
            $customerName = $project->customer_name
                ?? $project->customer?->display_name
                ?? $project->customer?->company_name
                ?? '-';

            $rows[] = [
                $project->project_name ?? '-',
                $project->project_code ?? '-',
                $customerName,
                $project->billing_method ?? '-',
                number_format((float) ($project->rate_per_hour ?? 0), 2),
                $project->cost_budget !== null ? number_format((float) $project->cost_budget, 2) : '-',
                $project->revenue_budget !== null ? number_format((float) $project->revenue_budget, 2) : '-',
                $stats['loggedHours'] ?? '00:00',
                $stats['billableHours'] ?? '00:00',
                number_format((float) ($stats['unbilledAmount'] ?? 0), 2),
                $project->watchlist ? 'Enabled' : 'Disabled',
                ucfirst((string) ($project->status ?? 'active')),
            ];
        }

        return $rows;
    }

    private function syncTasks(AccountsProject $project, array $tasks): void
    {
        foreach ($tasks as $task) {
            $name = trim($task['name'] ?? '');
            if ($name === '') {
                continue;
            }

            $project->tasks()->create([
                'name'          => $name,
                'description'   => $task['description'] ?? null,
                'billable'      => isset($task['billable']) ? (bool) $task['billable'] : true,
                'rate_per_hour' => isset($task['rate_per_hour']) ? (float) $task['rate_per_hour'] : null,
            ]);
        }
    }

    private function syncUsers(AccountsProject $project, array $users): void
    {
        foreach ($users as $member) {
            $name = trim($member['name'] ?? '');
            if ($name === '') {
                continue;
            }

            $project->users()->create([
                'user_id' => $member['user_id'] ?? null,
                'name'    => $name,
                'email'   => $member['email'] ?? null,
                'role'    => $member['role'] ?? 'Staff',
            ]);
        }
    }
}
