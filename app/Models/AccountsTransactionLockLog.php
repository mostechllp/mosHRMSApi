<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsTransactionLockLog extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $table = 'accounts_transaction_lock_logs';

    protected $fillable = [
        'company_id',
        'module',
        'action',
        'lock_date',
        'previous_lock_date',
        'partial_unlock_from',
        'partial_unlock_to',
        'reason',
        'performed_by',
        'created_at',
    ];

    protected $casts = [
        'lock_date'           => 'date:Y-m-d',
        'previous_lock_date'  => 'date:Y-m-d',
        'partial_unlock_from' => 'date:Y-m-d',
        'partial_unlock_to'   => 'date:Y-m-d',
        'created_at'          => 'datetime',
    ];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by');
    }
}
