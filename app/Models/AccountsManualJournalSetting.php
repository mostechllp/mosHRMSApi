<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsManualJournalSetting extends Model
{
    use HasFactory;

    protected $table = 'accounts_manual_journal_settings';

    protected $fillable = [
        'company_id',
        'auto_generate',
        'prefix',
        'next_number',
        'padding',
        'restart_fiscal_year',
        'updated_by',
    ];

    protected $casts = [
        'auto_generate'       => 'boolean',
        'next_number'         => 'integer',
        'padding'             => 'integer',
        'restart_fiscal_year' => 'boolean',
    ];

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
