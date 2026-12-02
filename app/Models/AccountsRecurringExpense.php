<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountsRecurringExpense extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'accounts_recurring_expenses';

    protected $fillable = [
        'company_id',
        'vendor_id',
        'vendor_name',
        'customer_id',
        'customer_name',
        'profile_name',
        'repeat_every',
        'start_date',
        'end_date',
        'never_expires',
        'next_expense_date',
        'last_generated_at',
        'expense_account',
        'paid_through',
        'amount',
        'currency',
        'is_billable',
        'status',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
        'next_expense_date' => 'date:Y-m-d',
        'last_generated_at' => 'datetime',
        'never_expires' => 'boolean',
        'is_billable' => 'boolean',
        'amount' => 'decimal:2',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(AccountsVendor::class, 'vendor_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(AccountsCustomer::class, 'customer_id');
    }

    public function childExpenses(): HasMany
    {
        return $this->hasMany(AccountsExpense::class, 'recurring_expense_id')->orderByDesc('expense_date');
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
