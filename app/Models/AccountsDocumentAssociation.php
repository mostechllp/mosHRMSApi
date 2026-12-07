<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class AccountsDocumentAssociation extends Model
{
    use HasFactory;

    protected $table = 'accounts_document_associations';

    protected $fillable = [
        'document_id',
        'associable_type',
        'associable_id',
        'created_by',
    ];

    /**
     * Supported transaction entity aliases mapped to Eloquent model classes.
     */
    public const ENTITY_MAP = [
        'expense' => AccountsExpense::class,
        'bill' => AccountsBill::class,
        'invoice' => AccountsInvoice::class,
        'quote' => AccountsQuote::class,
        'sales_order' => AccountsSalesOrder::class,
        'purchase_order' => AccountsPurchaseOrder::class,
        'credit_note' => AccountsCreditNote::class,
        'vendor_credit' => AccountsVendorCredit::class,
        'payment_made' => AccountsPaymentMade::class,
        'payment_receipt' => AccountsPaymentReceipt::class,
        'customer' => AccountsCustomer::class,
        'vendor' => AccountsVendor::class,
    ];

    public function document(): BelongsTo
    {
        return $this->belongsTo(AccountsDocument::class, 'document_id');
    }

    public function associable(): MorphTo
    {
        return $this->morphTo();
    }

    public static function resolveModelClass(string $entityType): ?string
    {
        $normalized = strtolower(trim($entityType));

        return self::ENTITY_MAP[$normalized] ?? null;
    }
}
