<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class AccountsPurchaseOrderAttachment extends Model
{
    use HasFactory;

    protected $table = 'accounts_purchase_order_attachments';

    protected $fillable = [
        'purchase_order_id',
        'file_name',
        'file_path',
        'mime_type',
        'file_size',
        'uploaded_by',
    ];

    protected $casts = [
        'file_size' => 'integer',
    ];

    protected $appends = ['url'];

    public function getUrlAttribute(): string
    {
        return Storage::disk('public')->url($this->file_path);
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(AccountsPurchaseOrder::class, 'purchase_order_id');
    }
}
