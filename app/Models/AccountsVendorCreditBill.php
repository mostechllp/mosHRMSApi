<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsVendorCreditBill extends Model
{
    use HasFactory;

    protected $table = 'accounts_vendor_credit_bills';

    protected $fillable = [
        'company_id',
        'vendor_credit_id',
        'bill_id',
        'bill_number',
        'bill_date',
        'applied_date',
        'amount_applied',
        'created_by',
    ];

    protected $casts = [
        'bill_date' => 'date:Y-m-d',
        'applied_date' => 'date:Y-m-d',
        'amount_applied' => 'decimal:2',
    ];

    public function vendorCredit(): BelongsTo
    {
        return $this->belongsTo(AccountsVendorCredit::class, 'vendor_credit_id');
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(AccountsBill::class, 'bill_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
