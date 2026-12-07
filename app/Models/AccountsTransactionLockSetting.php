<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsTransactionLockSetting extends Model
{
    use HasFactory;

    protected $table = 'accounts_transaction_lock_settings';

    protected $fillable = [
        'company_id',
        'lock_mode',
        'restrict_negative_stock',
        'updated_by',
    ];

    protected $casts = [
        'restrict_negative_stock' => 'boolean',
    ];

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
