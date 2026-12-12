<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountsCurrencyAdjustment extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'accounts_currency_adjustments';

    protected $fillable = [
        'company_id',
        'adjustment_date',
        'base_currency',
        'currency_code',
        'currency_name',
        'exchange_rate',
        'gain_loss',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'adjustment_date' => 'date:Y-m-d',
        'exchange_rate'   => 'decimal:6',
        'gain_loss'       => 'decimal:2',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
