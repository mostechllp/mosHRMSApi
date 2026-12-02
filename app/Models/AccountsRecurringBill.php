<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountsRecurringBill extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'accounts_recurring_bills';

    protected $fillable = [
        'company_id',
        'vendor_id',
        'vendor_name',
        'vendor_email',
        'profile_name',
        'repeat_every',
        'start_date',
        'end_date',
        'never_expires',
        'next_bill_date',
        'last_generated_at',
        'accounts_payable',
        'payment_terms',
        'status',
        'currency',
        'subtotal',
        'discount',
        'discount_type',
        'discount_amount',
        'tax_total',
        'adjustment',
        'total',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
        'next_bill_date' => 'date:Y-m-d',
        'last_generated_at' => 'datetime',
        'never_expires' => 'boolean',
        'subtotal' => 'decimal:2',
        'discount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'tax_total' => 'decimal:2',
        'adjustment' => 'decimal:2',
        'total' => 'decimal:2',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(AccountsVendor::class, 'vendor_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(AccountsRecurringBillItem::class, 'recurring_bill_id')->orderBy('sort_order');
    }

    public function childBills(): HasMany
    {
        return $this->hasMany(AccountsBill::class, 'recurring_bill_id')->orderByDesc('bill_date');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
