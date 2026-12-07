<?php

namespace App\Models;

use App\Models\Concerns\HasAccountsDocumentAttachments;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountsQuote extends Model
{
    use HasFactory, SoftDeletes, HasAccountsDocumentAttachments;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_SENT = 'sent';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_DECLINED = 'declined';
    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_SENT,
        self::STATUS_ACCEPTED,
        self::STATUS_DECLINED,
        self::STATUS_EXPIRED,
    ];

    /**
     * Allowed status transitions.
     */
    public const STATUS_TRANSITIONS = [
        self::STATUS_DRAFT    => [self::STATUS_SENT, self::STATUS_ACCEPTED, self::STATUS_DECLINED, self::STATUS_EXPIRED],
        self::STATUS_SENT     => [self::STATUS_DRAFT, self::STATUS_ACCEPTED, self::STATUS_DECLINED, self::STATUS_EXPIRED],
        self::STATUS_EXPIRED  => [self::STATUS_DRAFT, self::STATUS_SENT],
        self::STATUS_ACCEPTED => [],
        self::STATUS_DECLINED => [self::STATUS_DRAFT],
    ];

    protected $table = 'accounts_quotes';

    protected $fillable = [
        'company_id',
        'customer_id',
        'customer_name',
        'quote_number',
        'reference_number',
        'quote_date',
        'expiry_date',
        'currency',
        'subtotal',
        'discount_type',
        'discount_value',
        'discount_amount',
        'gst_total',
        'adjustment',
        'total',
        'status',
        'customer_notes',
        'terms_and_conditions',
        'source',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'quote_date'      => 'date:Y-m-d',
        'expiry_date'     => 'date:Y-m-d',
        'subtotal'        => 'decimal:2',
        'discount_value'  => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'gst_total'       => 'decimal:2',
        'adjustment'      => 'decimal:2',
        'total'           => 'decimal:2',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(AccountsCustomer::class, 'customer_id')->withTrashed();
    }

    public function items(): HasMany
    {
        return $this->hasMany(AccountsQuoteItem::class, 'quote_id')->orderBy('sort_order');
    }

    public function salesOrders(): HasMany
    {
        return $this->hasMany(AccountsSalesOrder::class, 'quote_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(AccountsInvoice::class, 'quote_id');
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
}
