<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsInvoiceItem extends Model
{
    use HasFactory;

    protected $table = 'accounts_invoice_items';

    protected $fillable = [
        'invoice_id',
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

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(AccountsInvoice::class, 'invoice_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(AccountsItem::class, 'item_id');
    }
}
