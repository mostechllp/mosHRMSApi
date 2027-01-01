<?php

namespace App\Modules\Subscriptions\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    public const METHODS = ['upi', 'bank_transfer', 'cash', 'card', 'cheque', 'other'];

    protected $table = 'subscription_payments';

    protected $fillable = [
        'subscription_id', 'client_id', 'plan_name', 'period_start', 'period_end', 'amount', 'method', 'reference',
        'screenshot_path', 'status', 'submitted_at', 'reviewed_by', 'reviewed_at', 'remarks',
    ];

    protected $hidden = ['screenshot_path'];

    protected $appends = ['has_screenshot'];

    protected $casts = [
        'period_start' => 'date:Y-m-d',
        'period_end' => 'date:Y-m-d',
        'amount' => 'float',
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    public function getHasScreenshotAttribute(): bool
    {
        return $this->screenshot_path !== null;
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by')->withTrashed();
    }
}
