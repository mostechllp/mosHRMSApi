<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsRecurringInvoiceItem extends Model
{
    use HasFactory;

    protected $table = 'accounts_recurring_invoice_items';

    protected $fillable = [
        'recurring_invoice_id',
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

    public function recurringInvoice(): BelongsTo
    {
        return $this->belongsTo(AccountsRecurringInvoice::class, 'recurring_invoice_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(AccountsItem::class, 'item_id');
    }
}
