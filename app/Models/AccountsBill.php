<?php

namespace App\Models;

use App\Models\Concerns\HasAccountsDocumentAttachments;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountsBill extends Model
{
    use HasFactory, SoftDeletes, HasAccountsDocumentAttachments;

    protected $table = 'accounts_bills';

    protected $fillable = [
        'company_id',
        'vendor_id',
        'recurring_bill_id',
        'purchase_order_id',
        'vendor_name',
        'vendor_email',
        'bill_number',
        'order_number',
        'subject',
        'bill_date',
        'due_date',
        'payment_terms',
        'accounts_payable',
        'status',
        'currency',
        'subtotal',
        'discount',
        'discount_type',
        'discount_amount',
        'tax_type',
        'tax_name',
        'tax_rate',
        'tax_total',
        'adjustment',
        'total',
        'amount_paid',
        'balance_due',
        'notes',
        'terms',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'bill_date' => 'date:Y-m-d',
        'due_date' => 'date:Y-m-d',
        'subtotal' => 'decimal:2',
        'discount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'tax_rate' => 'decimal:2',
        'tax_total' => 'decimal:2',
        'adjustment' => 'decimal:2',
        'total' => 'decimal:2',
        'amount_paid' => 'decimal:2',
        'balance_due' => 'decimal:2',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(AccountsVendor::class, 'vendor_id');
    }

    public function recurringBill(): BelongsTo
    {
        return $this->belongsTo(AccountsRecurringBill::class, 'recurring_bill_id');
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(AccountsPurchaseOrder::class, 'purchase_order_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(AccountsBillItem::class, 'bill_id')->orderBy('sort_order');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(AccountsBillAttachment::class, 'bill_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(AccountsBillPayment::class, 'bill_id')->orderByDesc('payment_date');
    }

    public function vendorCreditAllocations(): HasMany
    {
        return $this->hasMany(AccountsVendorCreditBill::class, 'bill_id')->orderByDesc('applied_date');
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
