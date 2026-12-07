<?php

namespace App\Models;

use App\Models\Concerns\HasAccountsDocumentAttachments;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountsSalesOrder extends Model
{
    use HasFactory, SoftDeletes, HasAccountsDocumentAttachments;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_INVOICED = 'invoiced';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_CONFIRMED,
        self::STATUS_INVOICED,
    ];

    /**
     * Allowed status transitions.
     */
    public const STATUS_TRANSITIONS = [
        self::STATUS_DRAFT     => [self::STATUS_CONFIRMED, self::STATUS_INVOICED],
        self::STATUS_CONFIRMED => [self::STATUS_DRAFT, self::STATUS_INVOICED],
        self::STATUS_INVOICED  => [],
    ];

    protected $table = 'accounts_sales_orders';

    protected $fillable = [
        'company_id',
        'customer_id',
        'customer_name',
        'quote_id',
        'sales_order_number',
        'reference_number',
        'order_date',
        'shipment_date',
        'payment_terms',
        'delivery_method',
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
        'status',
        'customer_notes',
        'terms_and_conditions',
        'source',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'order_date'      => 'date:Y-m-d',
        'shipment_date'   => 'date:Y-m-d',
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

    public function quote(): BelongsTo
    {
        return $this->belongsTo(AccountsQuote::class, 'quote_id');
    }

    public function salesperson(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'salesperson_id')->withInactive();
    }

    public function items(): HasMany
    {
        return $this->hasMany(AccountsSalesOrderItem::class, 'sales_order_id')->orderBy('sort_order');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(AccountsSalesOrderAttachment::class, 'sales_order_id')->orderBy('id');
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
