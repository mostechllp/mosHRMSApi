<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsBulkUpdateLogItem extends Model
{
    use HasFactory;

    protected $table = 'accounts_bulk_update_log_items';

    protected $fillable = [
        'bulk_update_log_id',
        'transaction_type',
        'transaction_id',
        'line_id',
        'transaction_number',
        'transaction_date',
        'contact_name',
        'amount',
        'base_debit',
        'base_credit',
    ];

    protected $casts = [
        'transaction_date' => 'date:Y-m-d',
        'amount'           => 'decimal:2',
        'base_debit'       => 'decimal:2',
        'base_credit'      => 'decimal:2',
    ];

    public function log(): BelongsTo
    {
        return $this->belongsTo(AccountsBulkUpdateLog::class, 'bulk_update_log_id');
    }
}
