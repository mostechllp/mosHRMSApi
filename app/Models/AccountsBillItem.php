<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsBillItem extends Model
{
    use HasFactory;

    protected $table = 'accounts_bill_items';

    protected $fillable = [
        'bill_id',
        'item_id',
        'purchase_order_item_id',
        'customer_id',
        'name',
        'description',
        'account',
        'customer',
        'qty',
        'rate',
        'discount',
        'currency',
        'tax',
        'tax_amount',
        'amount',
        'sort_order',
    ];

    protected $casts = [
        'qty' => 'decimal:2',
        'rate' => 'decimal:2',
        'discount' => 'decimal:2',
        'tax' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'amount' => 'decimal:2',
        'sort_order' => 'integer',
    ];

    public function bill(): BelongsTo
    {
        return $this->belongsTo(AccountsBill::class, 'bill_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(AccountsItem::class, 'item_id');
    }

    public function purchaseOrderItem(): BelongsTo
    {
        return $this->belongsTo(AccountsPurchaseOrderItem::class, 'purchase_order_item_id');
    }

    public function customerModel(): BelongsTo
    {
        return $this->belongsTo(AccountsCustomer::class, 'customer_id');
    }
}
