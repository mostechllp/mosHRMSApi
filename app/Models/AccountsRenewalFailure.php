<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountsRenewalFailure extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'accounts_renewal_failures';

    protected $fillable = [
        'company_id',
        'recurring_invoice_id',
        'customer_id',
        'customer_name',
        'customer_email',
        'profile_name',
        'error_message',
        'error_code',
        'user_notified_on',
        'renewal_date',
        'amount',
        'currency',
        'status',
        'resolved_at',
    ];

    protected $casts = [
        'renewal_date'     => 'date:Y-m-d',
        'user_notified_on' => 'datetime',
        'resolved_at'      => 'datetime',
        'amount'           => 'decimal:2',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function recurringInvoice(): BelongsTo
    {
        return $this->belongsTo(AccountsRecurringInvoice::class, 'recurring_invoice_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(AccountsCustomer::class, 'customer_id');
    }
}
