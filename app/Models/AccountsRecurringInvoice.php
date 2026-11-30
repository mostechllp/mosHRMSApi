<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountsRecurringInvoice extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'accounts_recurring_invoices';

    protected $fillable = [
        'company_id',
        'customer_id',
        'customer_name',
        'customer_email',
        'profile_name',
        'order_number',
        'subject',
        'repeat_every',
        'start_date',
        'end_date',
        'never_expires',
        'next_invoice_date',
        'last_generated_at',
        'payment_terms',
        'accounts_receivable',
        'salesperson_id',
        'salesperson',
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
        'terms',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
        'next_invoice_date' => 'date:Y-m-d',
        'last_generated_at' => 'datetime',
        'never_expires' => 'boolean',
        'subtotal' => 'decimal:2',
        'discount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'tax_total' => 'decimal:2',
        'adjustment' => 'decimal:2',
        'total' => 'decimal:2',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(AccountsCustomer::class, 'customer_id');
    }

    public function salespersonEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'salesperson_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(AccountsRecurringInvoiceItem::class, 'recurring_invoice_id')->orderBy('sort_order');
    }

    public function childInvoices(): HasMany
    {
        return $this->hasMany(AccountsInvoice::class, 'recurring_invoice_id')->orderByDesc('invoice_date');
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
