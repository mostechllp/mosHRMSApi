<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountsBill extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'accounts_bills';

    protected $fillable = [
        'company_id',
        'vendor_id',
        'recurring_bill_id',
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

    public function items(): HasMany
    {
        return $this->hasMany(AccountsBillItem::class, 'bill_id')->orderBy('sort_order');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(AccountsBillAttachment::class, 'bill_id');
    }

    public function documentAssociations(): MorphMany
    {
        return $this->morphMany(AccountsDocumentAssociation::class, 'associable');
    }

    public function documents(): MorphToMany
    {
        return $this->morphToMany(
            AccountsDocument::class,
            'associable',
            'accounts_document_associations',
            'associable_id',
            'document_id'
        )->withTimestamps();
    }

    public function toArray(): array
    {
        $data = parent::toArray();

        if ($this->relationLoaded('attachments') || $this->relationLoaded('documents')) {
            $billAttachments = $this->relationLoaded('attachments')
                ? $this->attachments->map(fn (AccountsBillAttachment $attachment) => [
                    'id' => $attachment->id,
                    'bill_id' => $attachment->bill_id,
                    'document_id' => null,
                    'type' => 'upload',
                    'file_name' => $attachment->file_name,
                    'file_path' => $attachment->file_path,
                    'mime_type' => $attachment->mime_type,
                    'file_size' => $attachment->file_size,
                    'url' => $attachment->url,
                    'uploaded_by' => $attachment->uploaded_by,
                    'created_at' => $attachment->created_at?->toISOString(),
                ])->values()->all()
                : [];

            $linkedDocuments = $this->relationLoaded('documents')
                ? $this->documents->map(fn (AccountsDocument $doc) => [
                    'id' => $doc->id,
                    'bill_id' => $this->id,
                    'document_id' => $doc->id,
                    'type' => 'document',
                    'file_name' => $doc->file_name,
                    'file_path' => $doc->file_path,
                    'file_extension' => $doc->file_extension,
                    'file_category' => $doc->file_category,
                    'mime_type' => $doc->mime_type,
                    'file_size' => $doc->file_size,
                    'url' => $doc->url,
                    'source' => $doc->source,
                    'inbox_type' => $doc->inbox_type,
                    'folder_id' => $doc->folder_id,
                    'uploaded_by' => $doc->uploaded_by,
                    'created_at' => $doc->created_at?->toISOString(),
                ])->values()->all()
                : [];

            $data['attachments'] = array_merge($billAttachments, $linkedDocuments);
        }

        return $data;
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
