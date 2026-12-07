<?php

namespace App\Models;

use App\Models\Concerns\HasAccountsDocumentAttachments;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountsPurchaseOrder extends Model
{
    use HasFactory, SoftDeletes, HasAccountsDocumentAttachments;

    protected $table = 'accounts_purchase_orders';

    protected $fillable = [
        'company_id',
        'vendor_id',
        'vendor_name',
        'vendor_email',
        'delivery_address',
        'po_number',
        'reference_number',
        'po_date',
        'delivery_date',
        'payment_terms',
        'shipment_preference',
        'status',
        'currency',
        'source',
        'subtotal',
        'discount',
        'discount_type',
        'discount_amount',
        'tax_type',
        'tax_name',
        'tax_rate',
        'tax_total',
        'adjustment',
        'total',
        'notes',
        'terms',
        'share_token',
        'share_expires_at',
        'sent_at',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'po_date'          => 'date:Y-m-d',
        'delivery_date'    => 'date:Y-m-d',
        'share_expires_at' => 'datetime',
        'sent_at'          => 'datetime',
        'subtotal'         => 'decimal:2',
        'discount'        => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'tax_rate'        => 'decimal:2',
        'tax_total'       => 'decimal:2',
        'adjustment'      => 'decimal:2',
        'total'           => 'decimal:2',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(AccountsVendor::class, 'vendor_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(AccountsPurchaseOrderItem::class, 'purchase_order_id')->orderBy('sort_order');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(AccountsPurchaseOrderAttachment::class, 'purchase_order_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
