<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsManualJournalLine extends Model
{
    use HasFactory;

    protected $table = 'accounts_manual_journal_lines';

    protected $fillable = [
        'journal_id',
        'line_order',
        'account_id',
        'account_name',
        'description',
        'contact_type',
        'contact_id',
        'contact_name',
        'debit',
        'credit',
        'base_debit',
        'base_credit',
    ];

    protected $casts = [
        'line_order'  => 'integer',
        'debit'       => 'decimal:2',
        'credit'      => 'decimal:2',
        'base_debit'  => 'decimal:2',
        'base_credit' => 'decimal:2',
    ];

    public function journal(): BelongsTo
    {
        return $this->belongsTo(AccountsManualJournal::class, 'journal_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(AccountsChartOfAccount::class, 'account_id');
    }
}
