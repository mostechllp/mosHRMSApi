<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsTransactionLock extends Model
{
    use HasFactory;

    public const MODULES = [
        'sales'      => 'Sales',
        'purchases'  => 'Purchases',
        'banking'    => 'Banking',
        'accountant' => 'Accountant',
    ];

    protected $table = 'accounts_transaction_locks';

    protected $fillable = [
        'company_id',
        'module',
        'is_locked',
        'lock_date',
        'reason',
        'partial_unlock_from',
        'partial_unlock_to',
        'partial_unlock_reason',
        'locked_by',
        'locked_at',
        'updated_by',
    ];

    protected $casts = [
        'is_locked'           => 'boolean',
        'lock_date'           => 'date:Y-m-d',
        'partial_unlock_from' => 'date:Y-m-d',
        'partial_unlock_to'   => 'date:Y-m-d',
        'locked_at'           => 'datetime',
    ];

    public function locker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'locked_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Check whether a transaction on a given date is blocked by a lock on the specified module.
     *
     * Rules:
     * - If module is not locked or has no lock_date: allowed (false).
     * - If transaction date is after lock_date: allowed (false).
     * - If transaction date is on or before lock_date:
     *     - If a partial unlock window [partial_unlock_from, partial_unlock_to] is active
     *       and transaction date falls within that window (inclusive): allowed (false).
     *     - Otherwise: locked (true).
     */
    public static function isDateLocked(?int $companyId, string $module, string $date): bool
    {
        return self::lockMessageForDate($companyId, $module, $date) !== null;
    }

    /**
     * Return a human-readable error message if the date is locked for the module, or null if unlocked.
     */
    public static function lockMessageForDate(?int $companyId, string $module, string $date): ?string
    {
        $query = self::query()
            ->where('module', $module)
            ->where('is_locked', true)
            ->whereNotNull('lock_date');

        if ($companyId) {
            $query->where(function ($q) use ($companyId) {
                $q->where('company_id', $companyId)->orWhereNull('company_id');
            });
        }

        $lock = $query->first();
        if (!$lock || !$lock->lock_date) {
            return null;
        }

        $txDate = Carbon::parse($date)->startOfDay();
        $lockDate = Carbon::parse($lock->lock_date)->startOfDay();

        if ($txDate->gt($lockDate)) {
            return null;
        }

        // Check active partial unlock window.
        if ($lock->partial_unlock_from && $lock->partial_unlock_to) {
            $from = Carbon::parse($lock->partial_unlock_from)->startOfDay();
            $to = Carbon::parse($lock->partial_unlock_to)->startOfDay();
            if ($txDate->betweenIncluded($from, $to)) {
                return null;
            }
        }

        $label = self::MODULES[$module] ?? ucfirst($module);

        return "Transactions in the {$label} module are locked up to {$lockDate->toDateString()}.";
    }
}
