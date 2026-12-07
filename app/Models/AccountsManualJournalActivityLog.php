<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsManualJournalActivityLog extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $table = 'accounts_manual_journal_activity_logs';

    protected $fillable = [
        'journal_id',
        'action',
        'description',
        'performed_by',
        'created_at',
    ];

    protected $casts = [
        'created_at' => 'datetime',
    ];

    public function journal(): BelongsTo
    {
        return $this->belongsTo(AccountsManualJournal::class, 'journal_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by');
    }
}
