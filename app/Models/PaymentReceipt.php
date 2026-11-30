<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class PaymentReceipt extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'payment_receipts';

    protected $fillable = [
        'company_id',
        'customer_id',
        'customer_name',
        'payment_number',
        'payment_date',
        'amount_received',
        'currency',
        'bank_charges',
        'payment_mode',
        'deposit_to',
        'reference_number',
        'is_tds_deducted',
        'tds_amount',
        'applied_amount',
        'refunded_amount',
        'excess_amount',
        'internal_notes',
        'attachments',
        'status',
        'source',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'payment_date'    => 'date:Y-m-d',
        'amount_received' => 'decimal:2',
        'bank_charges'    => 'decimal:2',
        'is_tds_deducted' => 'boolean',
        'tds_amount'      => 'decimal:2',
        'applied_amount'  => 'decimal:2',
        'refunded_amount' => 'decimal:2',
        'excess_amount'   => 'decimal:2',
        'attachments'     => 'array',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(AccountsCustomer::class, 'customer_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(PaymentReceiptInvoice::class, 'payment_receipt_id');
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
