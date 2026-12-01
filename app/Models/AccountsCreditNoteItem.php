<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsCreditNoteItem extends Model
{
    use HasFactory;

    protected $table = 'accounts_credit_note_items';

    protected $fillable = [
        'credit_note_id',
        'item_id',
        'item_name',
        'description',
        'account',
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

    public function creditNote(): BelongsTo
    {
        return $this->belongsTo(AccountsCreditNote::class, 'credit_note_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(AccountsItem::class, 'item_id');
    }
}

