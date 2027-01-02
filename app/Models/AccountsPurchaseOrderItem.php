<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountsPurchaseOrderItem extends Model
{
    use HasFactory;

    protected $table = 'accounts_purchase_order_items';

    protected $fillable = [
        'purchase_order_id',
        'item_id',
        'name',
        'description',
        'account',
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
        'qty'        => 'decimal:2',
        'rate'       => 'decimal:2',
        'discount'   => 'decimal:2',
        'tax'        => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'amount'     => 'decimal:2',
        'sort_order' => 'integer',
    ];

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(AccountsPurchaseOrder::class, 'purchase_order_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(AccountsItem::class, 'item_id');
    }

    public function billItems(): HasMany
    {
        return $this->hasMany(AccountsBillItem::class, 'purchase_order_item_id')
            ->whereHas('bill');
    }
}
