<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsPaymentMadeBill extends Model
{
    use HasFactory;

    protected $table = 'accounts_payment_made_bills';

    protected $fillable = [
        'payment_made_id',
        'bill_id',
        'bill_number',
        'po_number',
        'bill_date',
        'bill_amount',
        'amount_due',
        'payment_made_on',
        'applied_amount',
    ];

    protected $casts = [
        'bill_date' => 'date:Y-m-d',
        'payment_made_on' => 'date:Y-m-d',
        'bill_amount' => 'decimal:2',
        'amount_due' => 'decimal:2',
        'applied_amount' => 'decimal:2',
    ];

    public function payment(): BelongsTo
    {
        return $this->belongsTo(AccountsPaymentMade::class, 'payment_made_id');
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(AccountsBill::class, 'bill_id');
    }
}
