<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsBillPayment extends Model
{
    use HasFactory;

    protected $table = 'accounts_bill_payments';

    protected $fillable = [
        'company_id',
        'bill_id',
        'vendor_id',
        'payment_number',
        'payment_date',
        'amount',
        'payment_mode',
        'reference_number',
        'paid_through',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'payment_date' => 'date:Y-m-d',
        'amount' => 'decimal:2',
    ];

    public function bill(): BelongsTo
    {
        return $this->belongsTo(AccountsBill::class, 'bill_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(AccountsVendor::class, 'vendor_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
