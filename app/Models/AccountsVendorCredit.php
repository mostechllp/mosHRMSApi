<?php

namespace App\Models;

use App\Models\Concerns\HasAccountsDocumentAttachments;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountsVendorCredit extends Model
{
    use HasFactory, SoftDeletes, HasAccountsDocumentAttachments;

    public const STATUS_DRAFT = 'Draft';
    public const STATUS_OPEN = 'Open';
    public const STATUS_CLOSED = 'Closed';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_OPEN,
        self::STATUS_CLOSED,
    ];

    public const STATUS_TRANSITIONS = [
        self::STATUS_DRAFT => [self::STATUS_OPEN],
        self::STATUS_OPEN => [self::STATUS_DRAFT, self::STATUS_CLOSED],
        self::STATUS_CLOSED => [self::STATUS_OPEN],
    ];

    protected $table = 'accounts_vendor_credits';

    protected $fillable = [
        'company_id',
        'vendor_id',
        'vendor_name',
        'vendor_email',
        'credit_note_number',
        'order_number',
        'subject',
        'vendor_credit_date',
        'accounts_payable',
        'status',
        'currency',
        'subtotal',
        'discount',
        'discount_type',
        'discount_amount',
        'tax_type',
        'tax_name',
        'tax_rate',
        'tax_amount',
        'adjustment',
        'total',
        'credits_used',
        'credits_remaining',
        'internal_notes',
        'source',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'vendor_credit_date' => 'date:Y-m-d',
        'subtotal' => 'decimal:2',
        'discount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'tax_rate' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'adjustment' => 'decimal:2',
        'total' => 'decimal:2',
        'credits_used' => 'decimal:2',
        'credits_remaining' => 'decimal:2',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(AccountsVendor::class, 'vendor_id')->withTrashed();
    }

    public function items(): HasMany
    {
        return $this->hasMany(AccountsVendorCreditItem::class, 'vendor_credit_id')->orderBy('sort_order');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(AccountsVendorCreditAttachment::class, 'vendor_credit_id');
    }

    public function appliedBills(): HasMany
    {
        return $this->hasMany(AccountsVendorCreditBill::class, 'vendor_credit_id')->orderByDesc('applied_date')->orderByDesc('id');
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
        if ($status === self::STATUS_CLOSED) {
            return 0.00;
        }

        return round(max(0.00, $total - $creditsUsed), 2);
    }
}
