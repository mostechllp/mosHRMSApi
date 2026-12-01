<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsTimesheetComment extends Model
{
    use HasFactory;

    protected $table = 'accounts_timesheet_comments';

    protected $fillable = [
        'time_log_id',
        'user_id',
        'user_name',
        'comment',
    ];

    public function timeLog(): BelongsTo
    {
        return $this->belongsTo(AccountsProjectTimeLog::class, 'time_log_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}