<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Http\Controllers\Api\ApiController;
use App\Models\AccountsTransactionLock;
use App\Models\AccountsTransactionLockLog;
use App\Models\AccountsTransactionLockSetting;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class TransactionLockingApiController extends ApiController
{
    private const MODULE_KEYS = ['sales', 'purchases', 'banking', 'accountant'];

    /**
     * Return current lock status for all modules, lock settings, and recent audit logs.
     */
    public function index(): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        return $this->success($this->buildStatePayload($companyId));
    }

    /**
     * Lock a single module or all modules up to a specified lock date.
     */
    public function lock(Request $request): JsonResponse
    {
        $normalized = [
            'target'    => strtolower(trim((string) $request->input('target', $request->input('module', '')))),
            'lock_date' => $request->input('lock_date', $request->input('lockDate')),
            'reason'    => trim((string) $request->input('reason', '')),
        ];

        $validated = validator($normalized, [
            'target'    => ['required', Rule::in(array_merge(['all'], self::MODULE_KEYS))],
            'lock_date' => 'required|date',
            'reason'    => 'required|string|max:500',
        ])->validate();

        $user = auth('api')->user();
        $companyId = $user?->company_id;
        $settings = $this->getOrCreateSettings($companyId);

        // Enforce negative stock restriction if enabled in settings.
        if ($settings->restrict_negative_stock && $this->hasNegativeStock($companyId)) {
            return $this->error(
                'Cannot lock transactions while one or more inventory items have negative stock. Resolve negative stock or update transaction locking settings first.',
                422
            );
        }

        $targetModules = $validated['target'] === 'all'
            ? self::MODULE_KEYS
            : [$validated['target']];

        DB::transaction(function () use ($targetModules, $validated, $settings, $user, $companyId) {
            foreach ($targetModules as $moduleKey) {
                $lock = $this->getOrCreateModuleLock($companyId, $moduleKey);
                $previousDate = $lock->lock_date?->toDateString();

                $lock->update([
                    'is_locked'             => true,
                    'lock_date'             => $validated['lock_date'],
                    'reason'                => $validated['reason'],
                    'partial_unlock_from'   => null,
                    'partial_unlock_to'     => null,
                    'partial_unlock_reason' => null,
                    'locked_by'             => $user?->id,
                    'locked_at'             => now(),
                    'updated_by'            => $user?->id,
                ]);

                if ($validated['target'] !== 'all') {
                    $this->recordLog(
                        $companyId,
                        $moduleKey,
                        'locked',
                        $validated['lock_date'],
                        $previousDate,
                        null,
                        null,
                        $validated['reason'],
                        $user?->id
                    );
                }
            }

            if ($validated['target'] === 'all') {
                $settings->update([
                    'lock_mode'  => 'all',
                    'updated_by' => $user?->id,
                ]);
                $this->recordLog(
                    $companyId,
                    'all',
                    'locked',
                    $validated['lock_date'],
                    null,
                    null,
                    null,
                    $validated['reason'],
                    $user?->id
                );
            }
        });

        $label = $validated['target'] === 'all'
            ? 'All transactions'
            : (AccountsTransactionLock::MODULES[$validated['target']] ?? ucfirst($validated['target']));

        return $this->success(
            $this->buildStatePayload($companyId),
            "{$label} locked up to {$validated['lock_date']}."
        );
    }

    /**
     * Edit the lock date and reason of an already-locked module or all modules.
     */
    public function edit(Request $request): JsonResponse
    {
        $normalized = [
            'target'    => strtolower(trim((string) $request->input('target', $request->input('module', '')))),
            'lock_date' => $request->input('lock_date', $request->input('lockDate')),
            'reason'    => trim((string) $request->input('reason', '')),
        ];

        $validated = validator($normalized, [
            'target'    => ['required', Rule::in(array_merge(['all'], self::MODULE_KEYS))],
            'lock_date' => 'required|date',
            'reason'    => 'required|string|max:500',
        ])->validate();

        $user = auth('api')->user();
        $companyId = $user?->company_id;
        $settings = $this->getOrCreateSettings($companyId);

        if ($settings->restrict_negative_stock && $this->hasNegativeStock($companyId)) {
            return $this->error(
                'Cannot update lock date while one or more inventory items have negative stock.',
                422
            );
        }

        $targetModules = $validated['target'] === 'all'
            ? self::MODULE_KEYS
            : [$validated['target']];

        // Verify at least one target module is currently locked.
        $existingLocks = AccountsTransactionLock::query()
            ->where('company_id', $companyId)
            ->whereIn('module', $targetModules)
            ->where('is_locked', true)
            ->get();

        if ($existingLocks->isEmpty()) {
            return $this->error('Selected module is not currently locked.', 422);
        }

        DB::transaction(function () use ($targetModules, $validated, $user, $companyId) {
            $newLockCarbon = Carbon::parse($validated['lock_date'])->startOfDay();
            $firstPreviousDate = null;

            foreach ($targetModules as $moduleKey) {
                $lock = $this->getOrCreateModuleLock($companyId, $moduleKey);
                $previousDate = $lock->lock_date?->toDateString();
                if ($firstPreviousDate === null) {
                    $firstPreviousDate = $previousDate;
                }

                // Clear partial unlock window if it now extends beyond the new lock date.
                $clearPartial = $lock->partial_unlock_to && Carbon::parse($lock->partial_unlock_to)->gt($newLockCarbon);

                $lock->update([
                    'is_locked'             => true,
                    'lock_date'             => $validated['lock_date'],
                    'reason'                => $validated['reason'],
                    'partial_unlock_from'   => $clearPartial ? null : $lock->partial_unlock_from,
                    'partial_unlock_to'     => $clearPartial ? null : $lock->partial_unlock_to,
                    'partial_unlock_reason' => $clearPartial ? null : $lock->partial_unlock_reason,
                    'updated_by'            => $user?->id,
                ]);

                if ($validated['target'] !== 'all') {
                    $this->recordLog(
                        $companyId,
                        $moduleKey,
                        'edited',
                        $validated['lock_date'],
                        $previousDate,
                        null,
                        null,
                        $validated['reason'],
                        $user?->id
                    );
                }
            }

            if ($validated['target'] === 'all') {
                $this->recordLog(
                    $companyId,
                    'all',
                    'edited',
                    $validated['lock_date'],
                    $firstPreviousDate,
                    null,
                    null,
                    $validated['reason'],
                    $user?->id
                );
            }
        });

        return $this->success(
            $this->buildStatePayload($companyId),
            'Lock date updated successfully.'
        );
    }

    /**
     * Permanently unlock a locked module or all modules.
     */
    public function unlock(Request $request): JsonResponse
    {
        $normalized = [
            'target' => strtolower(trim((string) $request->input('target', $request->input('module', '')))),
            'reason' => trim((string) $request->input('reason', '')),
        ];

        $validated = validator($normalized, [
            'target' => ['required', Rule::in(array_merge(['all'], self::MODULE_KEYS))],
            'reason' => 'required|string|max:500',
        ])->validate();

        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $targetModules = $validated['target'] === 'all'
            ? self::MODULE_KEYS
            : [$validated['target']];

        $existingLocked = AccountsTransactionLock::query()
            ->where('company_id', $companyId)
            ->whereIn('module', $targetModules)
            ->where('is_locked', true)
            ->get();

        if ($existingLocked->isEmpty()) {
            return $this->error('Selected module is already unlocked.', 422);
        }

        DB::transaction(function () use ($targetModules, $validated, $user, $companyId) {
            $firstPreviousDate = null;

            foreach ($targetModules as $moduleKey) {
                $lock = $this->getOrCreateModuleLock($companyId, $moduleKey);
                if (!$lock->is_locked) {
                    continue;
                }

                $previousDate = $lock->lock_date?->toDateString();
                if ($firstPreviousDate === null) {
                    $firstPreviousDate = $previousDate;
                }

                $lock->update([
                    'is_locked'             => false,
                    'lock_date'             => null,
                    'reason'                => null,
                    'partial_unlock_from'   => null,
                    'partial_unlock_to'     => null,
                    'partial_unlock_reason' => null,
                    'locked_by'             => null,
                    'locked_at'             => null,
                    'updated_by'            => $user?->id,
                ]);

                if ($validated['target'] !== 'all') {
                    $this->recordLog(
                        $companyId,
                        $moduleKey,
                        'unlocked',
                        null,
                        $previousDate,
                        null,
                        null,
                        $validated['reason'],
                        $user?->id
                    );
                }
            }

            if ($validated['target'] === 'all') {
                $this->recordLog(
                    $companyId,
                    'all',
                    'unlocked',
                    null,
                    $firstPreviousDate,
                    null,
                    null,
                    $validated['reason'],
                    $user?->id
                );
            }
        });

        $label = $validated['target'] === 'all'
            ? 'All transactions'
            : (AccountsTransactionLock::MODULES[$validated['target']] ?? ucfirst($validated['target']));

        return $this->success(
            $this->buildStatePayload($companyId),
            "{$label} unlocked successfully."
        );
    }

    /**
     * Temporarily unlock a date window [from_date, to_date] within an already-locked period.
     */
    public function partialUnlock(Request $request): JsonResponse
    {
        $normalized = [
            'target'    => strtolower(trim((string) $request->input('target', $request->input('module', '')))),
            'from_date' => $request->input('from_date', $request->input('fromDate')),
            'to_date'   => $request->input('to_date', $request->input('toDate')),
            'reason'    => trim((string) $request->input('reason', '')),
        ];

        $validated = validator($normalized, [
            'target'    => ['required', Rule::in(array_merge(['all'], self::MODULE_KEYS))],
            'from_date' => 'required|date',
            'to_date'   => 'required|date|after_or_equal:from_date',
            'reason'    => 'required|string|max:500',
        ])->validate();

        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $targetModules = $validated['target'] === 'all'
            ? self::MODULE_KEYS
            : [$validated['target']];

        $locks = AccountsTransactionLock::query()
            ->where('company_id', $companyId)
            ->whereIn('module', $targetModules)
            ->where('is_locked', true)
            ->whereNotNull('lock_date')
            ->get();

        if ($locks->isEmpty()) {
            return $this->error('Partial unlock can only be applied to a locked module.', 422);
        }

        $toDate = Carbon::parse($validated['to_date'])->startOfDay();
        foreach ($locks as $lock) {
            if ($toDate->gt(Carbon::parse($lock->lock_date)->startOfDay())) {
                $label = AccountsTransactionLock::MODULES[$lock->module] ?? ucfirst($lock->module);
                return $this->error(
                    "Partial unlock range must be on or before the {$label} lock date ({$lock->lock_date->toDateString()}).",
                    422
                );
            }
        }

        DB::transaction(function () use ($locks, $validated, $user, $companyId) {
            foreach ($locks as $lock) {
                $lock->update([
                    'partial_unlock_from'   => $validated['from_date'],
                    'partial_unlock_to'     => $validated['to_date'],
                    'partial_unlock_reason' => $validated['reason'],
                    'updated_by'            => $user?->id,
                ]);

                if ($validated['target'] !== 'all') {
                    $this->recordLog(
                        $companyId,
                        $lock->module,
                        'partial_unlocked',
                        $lock->lock_date?->toDateString(),
                        null,
                        $validated['from_date'],
                        $validated['to_date'],
                        $validated['reason'],
                        $user?->id
                    );
                }
            }

            if ($validated['target'] === 'all') {
                $this->recordLog(
                    $companyId,
                    'all',
                    'partial_unlocked',
                    $locks->first()?->lock_date?->toDateString(),
                    null,
                    $validated['from_date'],
                    $validated['to_date'],
                    $validated['reason'],
                    $user?->id
                );
            }
        });

        return $this->success(
            $this->buildStatePayload($companyId),
            "Partial unlock enabled from {$validated['from_date']} to {$validated['to_date']}."
        );
    }

    /**
     * Cancel an active partial unlock window and re-lock the full period up to lock_date.
     */
    public function cancelPartialUnlock(Request $request): JsonResponse
    {
        $normalized = [
            'target' => strtolower(trim((string) $request->input('target', $request->input('module', '')))),
            'reason' => trim((string) $request->input('reason', 'Partial unlock cancelled')),
        ];

        $validated = validator($normalized, [
            'target' => ['required', Rule::in(array_merge(['all'], self::MODULE_KEYS))],
            'reason' => 'nullable|string|max:500',
        ])->validate();

        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $targetModules = $validated['target'] === 'all'
            ? self::MODULE_KEYS
            : [$validated['target']];

        $locks = AccountsTransactionLock::query()
            ->where('company_id', $companyId)
            ->whereIn('module', $targetModules)
            ->whereNotNull('partial_unlock_from')
            ->get();

        if ($locks->isEmpty()) {
            return $this->error('No active partial unlock found for the selected module.', 422);
        }

        DB::transaction(function () use ($locks, $validated, $user, $companyId) {
            foreach ($locks as $lock) {
                $prevFrom = $lock->partial_unlock_from?->toDateString();
                $prevTo = $lock->partial_unlock_to?->toDateString();

                $lock->update([
                    'partial_unlock_from'   => null,
                    'partial_unlock_to'     => null,
                    'partial_unlock_reason' => null,
                    'updated_by'            => $user?->id,
                ]);

                if ($validated['target'] !== 'all') {
                    $this->recordLog(
                        $companyId,
                        $lock->module,
                        'partial_unlock_cancelled',
                        $lock->lock_date?->toDateString(),
                        null,
                        $prevFrom,
                        $prevTo,
                        $validated['reason'] ?: 'Partial unlock cancelled.',
                        $user?->id
                    );
                }
            }

            if ($validated['target'] === 'all') {
                $this->recordLog(
                    $companyId,
                    'all',
                    'partial_unlock_cancelled',
                    $locks->first()?->lock_date?->toDateString(),
                    null,
                    $locks->first()?->partial_unlock_from?->toDateString(),
                    $locks->first()?->partial_unlock_to?->toDateString(),
                    $validated['reason'] ?: 'Partial unlock cancelled.',
                    $user?->id
                );
            }
        });

        return $this->success(
            $this->buildStatePayload($companyId),
            'Partial unlock cancelled and period re-locked.'
        );
    }

    /**
     * Update transaction locking preferences (lock_mode & restrict_negative_stock).
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $normalized = [];
        if ($request->has('lock_mode') || $request->has('viewMode')) {
            $normalized['lock_mode'] = strtolower(trim((string) $request->input('lock_mode', $request->input('viewMode'))));
        }
        if ($request->has('restrict_negative_stock') || $request->has('restrictNegativeStock')) {
            $normalized['restrict_negative_stock'] = filter_var(
                $request->input('restrict_negative_stock', $request->input('restrictNegativeStock')),
                FILTER_VALIDATE_BOOLEAN
            );
        }

        $validated = validator($normalized, [
            'lock_mode'               => 'sometimes|in:individual,all',
            'restrict_negative_stock' => 'sometimes|boolean',
        ])->validate();

        $user = auth('api')->user();
        $companyId = $user?->company_id;
        $settings = $this->getOrCreateSettings($companyId);

        $settings->update(array_merge($validated, [
            'updated_by' => $user?->id,
        ]));

        $this->recordLog(
            $companyId,
            'all',
            'settings_updated',
            null,
            null,
            null,
            null,
            'Updated transaction locking settings.',
            $user?->id
        );

        return $this->success(
            $this->buildStatePayload($companyId),
            'Transaction locking settings updated.'
        );
    }

    /**
     * Check whether a given module and transaction date is currently locked.
     */
    public function check(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'module' => ['required', Rule::in(self::MODULE_KEYS)],
            'date'   => 'required|date',
        ]);

        $companyId = auth('api')->user()?->company_id;
        $message = AccountsTransactionLock::lockMessageForDate(
            $companyId,
            $validated['module'],
            $validated['date']
        );

        $lock = AccountsTransactionLock::query()
            ->where('company_id', $companyId)
            ->where('module', $validated['module'])
            ->first();

        return $this->success([
            'module'                => $validated['module'],
            'date'                  => $validated['date'],
            'locked'                => $message !== null,
            'lock_date'             => $lock?->lock_date?->toDateString(),
            'partial_unlock_active' => (bool) ($lock?->partial_unlock_from && $lock?->partial_unlock_to),
            'message'               => $message,
        ]);
    }

    /**
     * Paginated audit history for transaction locking actions.
     */
    public function history(Request $request): JsonResponse
    {
        $request->validate([
            'module'   => ['nullable', Rule::in(array_merge(['all'], self::MODULE_KEYS))],
            'action'   => 'nullable|string|max:40',
            'per_page' => 'nullable|integer|min:1|max:200',
        ]);

        $companyId = auth('api')->user()?->company_id;

        $query = AccountsTransactionLockLog::query()
            ->with('actor:id,username')
            ->latest('created_at')
            ->latest('id');

        if ($companyId) {
            $query->where(function ($q) use ($companyId) {
                $q->where('company_id', $companyId)->orWhereNull('company_id');
            });
        }

        if ($request->filled('module')) {
            $query->where('module', $request->module);
        }

        if ($request->filled('action')) {
            $query->where('action', $request->action);
        }

        $perPage = max(1, (int) $request->input('per_page', 30));
        $paginated = $query->paginate($perPage);

        $paginated->getCollection()->transform(fn (AccountsTransactionLockLog $log) => $this->formatLog($log));

        return $this->success([
            'logs'       => $paginated->items(),
            'pagination' => [
                'current_page' => $paginated->currentPage(),
                'last_page'    => $paginated->lastPage(),
                'per_page'     => $paginated->perPage(),
                'total'        => $paginated->total(),
            ],
        ]);
    }

    /* =====================================================================
     * Internal Helpers
     * ===================================================================== */

    private function buildStatePayload(?int $companyId): array
    {
        $settings = $this->getOrCreateSettings($companyId);

        $locks = AccountsTransactionLock::query()
            ->with('locker:id,username')
            ->where('company_id', $companyId)
            ->get()
            ->keyBy('module');

        $modulesPayload = [];
        $lockedCount = 0;

        foreach (self::MODULE_KEYS as $key) {
            /** @var AccountsTransactionLock|null $lock */
            $lock = $locks->get($key);
            $isLocked = (bool) ($lock?->is_locked ?? false);
            if ($isLocked) {
                $lockedCount++;
            }

            $partialActive = $isLocked && $lock?->partial_unlock_from && $lock?->partial_unlock_to;

            $modulesPayload[$key] = [
                'key'                   => $key,
                'name'                  => AccountsTransactionLock::MODULES[$key],
                'locked'                => $isLocked,
                'is_locked'             => $isLocked,
                'date'                  => $lock?->lock_date?->toDateString(),
                'lock_date'             => $lock?->lock_date?->toDateString(),
                'reason'                => $lock?->reason ?? '',
                'partial_unlock_active' => (bool) $partialActive,
                'partial_unlock_from'   => $lock?->partial_unlock_from?->toDateString(),
                'partial_unlock_to'     => $lock?->partial_unlock_to?->toDateString(),
                'partial_unlock_reason' => $lock?->partial_unlock_reason ?? '',
                'locked_by'             => $lock?->locker?->username,
                'locked_at'             => $lock?->locked_at?->toISOString(),
            ];
        }

        $recentLogs = AccountsTransactionLockLog::query()
            ->with('actor:id,username')
            ->when($companyId, function ($q) use ($companyId) {
                $q->where(function ($inner) use ($companyId) {
                    $inner->where('company_id', $companyId)->orWhereNull('company_id');
                });
            })
            ->latest('created_at')
            ->latest('id')
            ->limit(10)
            ->get()
            ->map(fn (AccountsTransactionLockLog $log) => $this->formatLog($log))
            ->values();

        return [
            'lock_mode'               => $settings->lock_mode,
            'viewMode'                => $settings->lock_mode,
            'restrict_negative_stock' => (bool) $settings->restrict_negative_stock,
            'restrictNegativeStock'   => (bool) $settings->restrict_negative_stock,
            'modules'                 => $modulesPayload,
            'all_locked'              => $lockedCount === count(self::MODULE_KEYS),
            'any_locked'              => $lockedCount > 0,
            'summary'                 => [
                'total_modules'  => count(self::MODULE_KEYS),
                'locked_count'   => $lockedCount,
                'unlocked_count' => count(self::MODULE_KEYS) - $lockedCount,
                'status'         => $lockedCount > 0 ? 'Secured' : 'Open',
            ],
            'recent_logs'             => $recentLogs,
        ];
    }

    private function getOrCreateModuleLock(?int $companyId, string $module): AccountsTransactionLock
    {
        return AccountsTransactionLock::firstOrCreate(
            ['company_id' => $companyId, 'module' => $module],
            ['is_locked' => false]
        );
    }

    private function getOrCreateSettings(?int $companyId): AccountsTransactionLockSetting
    {
        return AccountsTransactionLockSetting::firstOrCreate(
            ['company_id' => $companyId],
            [
                'lock_mode'               => 'individual',
                'restrict_negative_stock' => false,
            ]
        );
    }

    private function hasNegativeStock(?int $companyId): bool
    {
        if (!Schema::hasTable('accounts_items')) {
            return false;
        }

        $stockColumn = null;
        foreach (['stock_on_hand', 'opening_stock', 'current_stock'] as $col) {
            if (Schema::hasColumn('accounts_items', $col)) {
                $stockColumn = $col;
                break;
            }
        }

        if (!$stockColumn) {
            return false;
        }

        $query = DB::table('accounts_items')
            ->whereNull('deleted_at')
            ->where($stockColumn, '<', 0);

        if ($companyId && Schema::hasColumn('accounts_items', 'company_id')) {
            $query->where(function ($q) use ($companyId) {
                $q->where('company_id', $companyId)->orWhereNull('company_id');
            });
        }

        return $query->exists();
    }

    private function recordLog(
        ?int $companyId,
        string $module,
        string $action,
        ?string $lockDate,
        ?string $previousLockDate,
        ?string $partialFrom,
        ?string $partialTo,
        ?string $reason,
        ?int $userId
    ): void {
        AccountsTransactionLockLog::create([
            'company_id'          => $companyId,
            'module'              => $module,
            'action'              => $action,
            'lock_date'           => $lockDate,
            'previous_lock_date'  => $previousLockDate,
            'partial_unlock_from' => $partialFrom,
            'partial_unlock_to'   => $partialTo,
            'reason'              => $reason,
            'performed_by'        => $userId,
            'created_at'          => now(),
        ]);
    }

    private function formatLog(AccountsTransactionLockLog $log): array
    {
        return [
            'id'                  => $log->id,
            'module'              => $log->module,
            'module_label'        => $log->module === 'all'
                ? 'All Transactions'
                : (AccountsTransactionLock::MODULES[$log->module] ?? ucfirst($log->module)),
            'action'              => $log->action,
            'lock_date'           => $log->lock_date?->toDateString(),
            'previous_lock_date'  => $log->previous_lock_date?->toDateString(),
            'partial_unlock_from' => $log->partial_unlock_from?->toDateString(),
            'partial_unlock_to'   => $log->partial_unlock_to?->toDateString(),
            'reason'              => $log->reason,
            'performed_by'        => $log->relationLoaded('actor') ? ($log->actor?->username ?? 'System') : 'System',
            'created_at'          => $log->created_at?->toISOString(),
        ];
    }
}
