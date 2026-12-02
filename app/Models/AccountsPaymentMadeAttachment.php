<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class AccountsPaymentMadeAttachment extends Model
{
    use HasFactory;

    protected $table = 'accounts_payment_made_attachments';

    protected $fillable = [
        'payment_made_id',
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

    public function payment(): BelongsTo
    {
        return $this->belongsTo(AccountsPaymentMade::class, 'payment_made_id');
    }
}
