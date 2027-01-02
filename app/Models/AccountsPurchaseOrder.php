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

    public function bills(): HasMany
    {
        return $this->hasMany(AccountsBill::class, 'purchase_order_id');
    }

    /**
     * Compute billing summary (billing_status, bills, and per-item billed/remaining qty).
     */
    public function syncBillingStatus(?int $updatedBy = null): string
    {
        $this->loadMissing(['items.billItems']);

        $totalBilled = 0.0;
        $allBilled = $this->items->isNotEmpty();

        foreach ($this->items as $item) {
            $qty = (float) $item->qty;
            $billedQty = (float) $item->billItems->sum('qty');
            $remainingQty = max(0.0, $qty - $billedQty);

            $totalBilled += $billedQty;
            if ($remainingQty > 0.0001) {
                $allBilled = false;
            }
        }

        $billingStatus = 'not_billed';
        if ($totalBilled > 0.0001) {
            $billingStatus = $allBilled ? 'billed' : 'partially_billed';
        }

        if ($billingStatus === 'billed' && $this->status !== 'Billed') {
            $this->update([
                'status'     => 'Billed',
                'updated_by' => $updatedBy ?? $this->updated_by,
            ]);
        } elseif ($billingStatus !== 'billed' && $this->status === 'Billed') {
            $this->update([
                'status'     => 'Issued',
                'updated_by' => $updatedBy ?? $this->updated_by,
            ]);
        }

        return $billingStatus;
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
