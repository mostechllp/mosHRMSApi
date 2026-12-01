<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeliveryChallanItem extends Model
{
    use HasFactory;

    protected $table = 'delivery_challan_items';

    protected $fillable = [
        'delivery_challan_id',
        'item_id',
        'item_name',
        'description',
        'quantity',
        'rate',
        'currency',
        'gst_rate',
        'gst_amount',
        'amount',
    ];

    protected $casts = [
        'quantity'   => 'decimal:2',
        'rate'       => 'decimal:2',
        'gst_rate'   => 'decimal:2',
        'gst_amount' => 'decimal:2',
        'amount'     => 'decimal:2',
    ];

    public function challan(): BelongsTo
    {
        return $this->belongsTo(DeliveryChallan::class, 'delivery_challan_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(AccountsItem::class, 'item_id');
    }
}
