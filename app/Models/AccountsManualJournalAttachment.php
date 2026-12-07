<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsManualJournalAttachment extends Model
{
    use HasFactory;

    protected $table = 'accounts_manual_journal_attachments';

    protected $fillable = [
        'journal_id',
        'file_name',
        'file_path',
        'mime_type',
        'file_size',
        'uploaded_by',
    ];

    protected $casts = [
        'file_size' => 'integer',
    ];

    public function journal(): BelongsTo
    {
        return $this->belongsTo(AccountsManualJournal::class, 'journal_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
