<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsSalesOrderItem extends Model
{
    use HasFactory;

    protected $table = 'accounts_sales_order_items';

    protected $fillable = [
        'sales_order_id',
        'item_id',
        'item_name',
        'description',
        'quantity',
        'rate',
        'currency',
        'gst_percent',
        'gst_amount',
        'amount',
        'sort_order',
    ];

    protected $casts = [
        'quantity'    => 'decimal:2',
        'rate'        => 'decimal:2',
        'gst_percent' => 'decimal:2',
        'gst_amount'  => 'decimal:2',
        'amount'      => 'decimal:2',
        'sort_order'  => 'integer',
    ];

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(AccountsSalesOrder::class, 'sales_order_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(AccountsItem::class, 'item_id');
    }
}
