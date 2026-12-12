<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsReportScheduleLog extends Model
{
    protected $table = 'accounts_report_schedule_logs';

    protected $fillable = [
        'schedule_id',
        'triggered_by',
        'triggered_by_user_id',
        'status',
        'recipient_emails',
        'file_format',
        'file_size_bytes',
        'duration_ms',
        'error_message',
        'started_at',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'recipient_emails' => 'array',
            'started_at'       => 'datetime',
            'finished_at'      => 'datetime',
        ];
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(AccountsReportSchedule::class, 'schedule_id');
    }
}
