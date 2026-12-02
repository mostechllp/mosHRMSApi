<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsVendorCreditItem extends Model
{
    use HasFactory;

    protected $table = 'accounts_vendor_credit_items';

    protected $fillable = [
        'vendor_credit_id',
        'item_id',
        'name',
        'description',
        'account',
        'qty',
        'rate',
        'currency',
        'amount',
        'sort_order',
    ];

    protected $casts = [
        'qty' => 'decimal:2',
        'rate' => 'decimal:2',
        'amount' => 'decimal:2',
        'sort_order' => 'integer',
    ];

    public function vendorCredit(): BelongsTo
    {
        return $this->belongsTo(AccountsVendorCredit::class, 'vendor_credit_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(AccountsItem::class, 'item_id');
    }
}
