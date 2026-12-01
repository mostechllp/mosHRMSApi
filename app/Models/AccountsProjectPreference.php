<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsProjectPreference extends Model
{
    use HasFactory;

    protected $table = 'accounts_project_preferences';

    protected $fillable = [
        'company_id',
        'default_billing_method',
        'default_rate_per_hour',
        'default_billable',
        'round_time_to_minutes',
        'auto_add_to_watchlist',
        'time_format',
        'updated_by',
    ];

    protected $casts = [
        'default_rate_per_hour' => 'decimal:2',
        'default_billable'      => 'boolean',
        'round_time_to_minutes' => 'integer',
        'auto_add_to_watchlist' => 'boolean',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}

