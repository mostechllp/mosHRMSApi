<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountsReportSchedule extends Model
{
    use SoftDeletes;

    protected $table = 'accounts_report_schedules';

    protected $fillable = [
        'company_id',
        'company_scope_id',
        'scheduled_by',
        'report_type',
        'report_definition_id',
        'custom_report_id',
        'schedule_name',
        'frequency',
        'recurrence_config',
        'timezone',
        'starts_at',
        'ends_at',
        'next_run_at',
        'last_run_at',
        'recipient_user_ids',
        'external_emails',
        'email_subject',
        'email_body',
        'file_format',
        'report_filters',
        'status',
        'consecutive_failures',
    ];

    protected function casts(): array
    {
        return [
            'recurrence_config'  => 'array',
            'starts_at'          => 'datetime',
            'ends_at'            => 'datetime',
            'next_run_at'        => 'datetime',
            'last_run_at'        => 'datetime',
            'recipient_user_ids' => 'array',
            'external_emails'    => 'array',
            'report_filters'     => 'array',
        ];
    }

    public function scheduledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'scheduled_by');
    }

    public function reportDefinition(): BelongsTo
    {
        return $this->belongsTo(AccountsReportDefinition::class, 'report_definition_id');
    }

    public function customReport(): BelongsTo
    {
        return $this->belongsTo(AccountsCustomReport::class, 'custom_report_id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(AccountsReportScheduleLog::class, 'schedule_id');
    }
}
