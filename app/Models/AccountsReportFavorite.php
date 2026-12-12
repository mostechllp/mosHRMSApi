<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsReportFavorite extends Model
{
    protected $table = 'accounts_report_favorites';

    protected $fillable = [
        'company_id',
        'company_scope_id',
        'user_id',
        'report_type',
        'report_definition_id',
        'custom_report_id',
        'target_key',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reportDefinition(): BelongsTo
    {
        return $this->belongsTo(AccountsReportDefinition::class, 'report_definition_id');
    }

    public function customReport(): BelongsTo
    {
        return $this->belongsTo(AccountsCustomReport::class, 'custom_report_id');
    }
}
