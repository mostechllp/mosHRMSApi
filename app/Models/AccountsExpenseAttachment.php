<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class AccountsExpenseAttachment extends Model
{
    use HasFactory;

    protected $table = 'accounts_expense_attachments';

    protected $fillable = [
        'expense_id',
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

    public function expense(): BelongsTo
    {
        return $this->belongsTo(AccountsExpense::class, 'expense_id');
    }
}
