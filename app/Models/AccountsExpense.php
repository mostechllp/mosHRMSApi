<?php

namespace App\Models;

use App\Models\Concerns\HasAccountsDocumentAttachments;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountsExpense extends Model
{
    use HasFactory, SoftDeletes, HasAccountsDocumentAttachments;

    protected $table = 'accounts_expenses';

    protected $fillable = [
        'company_id',
        'vendor_id',
        'recurring_expense_id',
        'vendor_name',
        'customer_id',
        'customer_name',
        'employee_id',
        'employee_name',
        'expense_type',
        'expense_date',
        'expense_account',
        'paid_through',
        'amount',
        'currency',
        'invoice_number',
        'project',
        'is_billable',
        'status',
        'notes',
        'mileage_calculation_method',
        'distance',
        'rate_per_km',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'expense_date' => 'date:Y-m-d',
        'amount' => 'decimal:2',
        'is_billable' => 'boolean',
        'distance' => 'decimal:2',
        'rate_per_km' => 'decimal:2',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(AccountsVendor::class, 'vendor_id');
    }

    public function recurringExpense(): BelongsTo
    {
        return $this->belongsTo(AccountsRecurringExpense::class, 'recurring_expense_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(AccountsCustomer::class, 'customer_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(AccountsExpenseItem::class, 'expense_id')->orderBy('sort_order');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(AccountsExpenseAttachment::class, 'expense_id');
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
