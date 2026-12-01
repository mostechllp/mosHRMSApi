<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountsProjectTimeLog extends Model
{
    use HasFactory;

    protected $table = 'accounts_project_time_logs';

    protected $fillable = [
        'company_id',
        'project_id',
        'task_id',
        'task_name',
        'user_id',
        'user_name',
        'date',
        'started_at',
        'ended_at',
        'duration_seconds',
        'is_running',
        'billable',
        'billed',
        'status',
        'notes',
    ];

    protected $casts = [
        'date'             => 'date:Y-m-d',
        'started_at'       => 'datetime',
        'ended_at'         => 'datetime',
        'duration_seconds' => 'integer',
        'is_running'       => 'boolean',
        'billable'         => 'boolean',
        'billed'           => 'boolean',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(AccountsProject::class, 'project_id');
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(AccountsProjectTask::class, 'task_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(AccountsTimesheetComment::class, 'time_log_id')->latest();
    }
}
