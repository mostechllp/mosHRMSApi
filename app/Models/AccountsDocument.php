<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

class AccountsDocument extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'accounts_documents';

    protected $fillable = [
        'company_id',
        'inbox_type',
        'folder_id',
        'file_name',
        'file_path',
        'file_extension',
        'file_category',
        'mime_type',
        'file_size',
        'source',
        'bank_account_id',
        'uploaded_by',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'file_size' => 'integer',
    ];

    protected $appends = ['url'];

    public function getUrlAttribute(): string
    {
        return Storage::disk('public')->url($this->file_path);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function folder(): BelongsTo
    {
        return $this->belongsTo(AccountsDocumentFolder::class, 'folder_id');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(AccountsBankAccount::class, 'bank_account_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function associations(): HasMany
    {
        return $this->hasMany(AccountsDocumentAssociation::class, 'document_id');
    }

    public function bankTransactions(): HasMany
    {
        return $this->hasMany(AccountsBankTransaction::class, 'document_id');
    }

    /**
     * Determine file category from extension and MIME type.
     */
    public static function resolveFileCategory(?string $extension, ?string $mimeType): string
    {
        $ext = strtolower((string) $extension);
        $mime = strtolower((string) $mimeType);

        if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true) || str_starts_with($mime, 'image/')) {
            return 'image';
        }

        if ($ext === 'pdf' || $mime === 'application/pdf') {
            return 'pdf';
        }

        if (in_array($ext, ['xls', 'xlsx', 'csv', 'ods'], true)
            || str_contains($mime, 'spreadsheet')
            || str_contains($mime, 'excel')
            || $mime === 'text/csv') {
            return 'spreadsheet';
        }

        if (in_array($ext, ['doc', 'docx', 'txt', 'rtf', 'odt'], true)
            || str_contains($mime, 'wordprocessingml')
            || $mime === 'application/msword'
            || $mime === 'text/plain') {
            return 'document';
        }

        return 'other';
    }
}
