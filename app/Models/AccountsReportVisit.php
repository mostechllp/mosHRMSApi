<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsReportVisit extends Model
{
    protected $table = 'accounts_report_visits';

    protected $fillable = [
        'company_id',
        'company_scope_id',
        'user_id',
        'report_type',
        'report_definition_id',
        'custom_report_id',
        'target_key',
        'last_visited_at',
        'visit_count',
    ];

    protected function casts(): array
    {
        return [
            'last_visited_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
