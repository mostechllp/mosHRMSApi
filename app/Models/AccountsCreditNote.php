<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountsCreditNote extends Model
{
    use HasFactory, SoftDeletes;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_OPEN = 'open';
    public const STATUS_CLOSED = 'closed';
    public const STATUS_VOID = 'void';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_OPEN,
        self::STATUS_CLOSED,
        self::STATUS_VOID,
    ];

    /**
     * Allowed status transitions.
     */
    public const STATUS_TRANSITIONS = [
        self::STATUS_DRAFT  => [self::STATUS_OPEN, self::STATUS_VOID],
        self::STATUS_OPEN   => [self::STATUS_DRAFT, self::STATUS_CLOSED, self::STATUS_VOID],
        self::STATUS_CLOSED => [self::STATUS_OPEN],
        self::STATUS_VOID   => [],
    ];

    protected $table = 'accounts_credit_notes';

    protected $fillable = [
        'company_id',
        'customer_id',
        'customer_name',
        'credit_note_number',
        'reference_number',
        'subject',
        'credit_note_date',
        'accounts_receivable',
        'salesperson_id',
        'salesperson_name',
        'currency',
        'subtotal',
        'discount_type',
        'discount_value',
        'discount_amount',
        'gst_total',
        'adjustment',
        'total',
        'credits_used',
        'credits_remaining',
        'status',
        'customer_notes',
        'terms_and_conditions',
        'source',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'credit_note_date'  => 'date:Y-m-d',
        'subtotal'          => 'decimal:2',
        'discount_value'    => 'decimal:2',
        'discount_amount'   => 'decimal:2',
        'gst_total'         => 'decimal:2',
        'adjustment'        => 'decimal:2',
        'total'             => 'decimal:2',
        'credits_used'      => 'decimal:2',
        'credits_remaining' => 'decimal:2',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(AccountsCustomer::class, 'customer_id')->withTrashed();
    }

    public function salesperson(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'salesperson_id')->withInactive();
    }

    public function items(): HasMany
    {
        return $this->hasMany(AccountsCreditNoteItem::class, 'credit_note_id')->orderBy('sort_order');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function scopeForCompany(Builder $query, ?int $companyId): Builder
    {
        if (!$companyId) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($companyId) {
            $q->where('company_id', $companyId)
                ->orWhereNull('company_id');
        });
    }

    public function canTransitionTo(string $newStatus): bool
    {
        if ($this->status === $newStatus) {
            return true;
        }

        $allowed = self::STATUS_TRANSITIONS[$this->status] ?? [];
        return in_array($newStatus, $allowed, true);
    }

    public static function computeCreditsRemaining(string $status, float $total, float $creditsUsed): float
    {
        if (in_array($status, [self::STATUS_CLOSED, self::STATUS_VOID], true)) {
            return 0.00;
        }

        return round(max(0.00, $total - $creditsUsed), 2);
    }
}
