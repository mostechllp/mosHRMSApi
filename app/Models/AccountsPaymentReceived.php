<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountsPaymentReceived extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'accounts_payments_received';

    protected $fillable = [
        'company_id',
        'payment_number',
        'customer_id',
        'customer_name',
        'customer_email',
        'payment_date',
        'payment_mode',
        'deposit_account_id',
        'deposit_to',
        'reference_number',
        'invoice_number',
        'currency_code',
        'exchange_rate',
        'amount_received',
        'base_amount',
        'unused_amount',
        'bank_charges',
        'tds_deducted',
        'tds_amount',
        'status',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'payment_date'    => 'date:Y-m-d',
        'exchange_rate'   => 'decimal:6',
        'amount_received' => 'decimal:2',
        'base_amount'     => 'decimal:2',
        'unused_amount'   => 'decimal:2',
        'bank_charges'    => 'decimal:2',
        'tds_deducted'    => 'boolean',
        'tds_amount'      => 'decimal:2',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(AccountsCustomer::class, 'customer_id');
    }

    public function depositAccount(): BelongsTo
    {
        return $this->belongsTo(AccountsChartOfAccount::class, 'deposit_account_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
