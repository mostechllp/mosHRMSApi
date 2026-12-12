<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsCustomReportShare extends Model
{
    protected $table = 'accounts_custom_report_shares';

    protected $fillable = [
        'company_id',
        'company_scope_id',
        'custom_report_id',
        'shared_by',
        'target_type',
        'target_id',
        'permission_level',
    ];

    public function customReport(): BelongsTo
    {
        return $this->belongsTo(AccountsCustomReport::class, 'custom_report_id');
    }

    public function sharer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shared_by');
    }
}
