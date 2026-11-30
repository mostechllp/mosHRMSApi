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
        'name',
        'description',
        'qty',
        'rate',
        'currency',
        'tax',
        'tax_amount',
        'amount',
        'sort_order',
    ];

    protected $casts = [
        'qty' => 'decimal:2',
        'rate' => 'decimal:2',
        'tax' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'amount' => 'decimal:2',
        'sort_order' => 'integer',
    ];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(AccountsInvoice::class, 'invoice_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(AccountsItem::class, 'item_id');
    }
};
