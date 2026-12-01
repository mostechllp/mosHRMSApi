<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentReceiptInvoice extends Model
{
    use HasFactory;

    protected $table = 'payment_receipt_invoices';

    protected $fillable = [
        'payment_receipt_id',
        'invoice_number',
        'invoice_date',
        'invoice_amount',
        'amount_due',
        'applied_amount',
    ];

    protected $casts = [
        'invoice_date'   => 'date:Y-m-d',
        'invoice_amount' => 'decimal:2',
        'amount_due'     => 'decimal:2',
        'applied_amount' => 'decimal:2',
    ];

    public function paymentReceipt(): BelongsTo
    {
        return $this->belongsTo(PaymentReceipt::class, 'payment_receipt_id');
    }
}
