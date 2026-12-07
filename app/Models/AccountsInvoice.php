<?php

namespace App\Models;

use App\Models\Concerns\HasAccountsDocumentAttachments;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountsInvoice extends Model
{
    use HasFactory, SoftDeletes, HasAccountsDocumentAttachments;

    protected $table = 'accounts_invoices';

    protected $fillable = [
        'company_id',
        'customer_id',
        'quote_id',
        'recurring_invoice_id',
        'customer_name',
        'customer_email',
        'invoice_number',
        'order_number',
        'subject',
        'invoice_date',
        'due_date',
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
        'amount_paid',
        'balance_due',
        'notes',
        'terms',
        'sent_at',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'invoice_date' => 'date:Y-m-d',
        'due_date' => 'date:Y-m-d',
        'sent_at' => 'datetime',
        'subtotal' => 'decimal:2',
        'discount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'tax_total' => 'decimal:2',
        'adjustment' => 'decimal:2',
        'total' => 'decimal:2',
        'amount_paid' => 'decimal:2',
        'balance_due' => 'decimal:2',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(AccountsCustomer::class, 'customer_id');
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(AccountsQuote::class, 'quote_id');
    }

    public function recurringInvoice(): BelongsTo
    {
        return $this->belongsTo(AccountsRecurringInvoice::class, 'recurring_invoice_id');
    }

    public function salespersonEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'salesperson_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(AccountsInvoiceItem::class, 'invoice_id')->orderBy('sort_order');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(AccountsInvoiceAttachment::class, 'invoice_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(AccountsInvoicePayment::class, 'invoice_id')->orderByDesc('payment_date');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
};
