<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountsManualJournal extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'accounts_manual_journals';

    protected $fillable = [
        'company_id',
        'journal_number',
        'journal_date',
        'reverse_date',
        'publish_reverse_only',
        'reversed_from_id',
        'reverse_journal_id',
        'reference_number',
        'notes',
        'reporting_method',
        'currency_code',
        'currency_label',
        'exchange_rate',
        'sub_total',
        'total_debit',
        'total_credit',
        'total',
        'base_total',
        'status',
        'published_at',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'journal_date'         => 'date:Y-m-d',
        'reverse_date'         => 'date:Y-m-d',
        'publish_reverse_only' => 'boolean',
        'exchange_rate'        => 'decimal:6',
        'sub_total'            => 'decimal:2',
        'total_debit'          => 'decimal:2',
        'total_credit'         => 'decimal:2',
        'total'                => 'decimal:2',
        'base_total'           => 'decimal:2',
        'published_at'         => 'datetime',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(AccountsManualJournalLine::class, 'journal_id')
            ->orderBy('line_order')
            ->orderBy('id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(AccountsManualJournalAttachment::class, 'journal_id')
            ->latest('id');
    }

    public function activityLogs(): HasMany
    {
        return $this->hasMany(AccountsManualJournalActivityLog::class, 'journal_id')
            ->latest('created_at')
            ->latest('id');
    }

    public function reversedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversed_from_id');
    }

    public function reverseJournal(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverse_journal_id');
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
