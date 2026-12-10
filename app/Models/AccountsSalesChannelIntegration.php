<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountsSalesChannelIntegration extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'accounts_sales_channel_integrations';

    protected $fillable = [
        'company_id',
        'channel_name',
        'channel_type',
        'store_name',
        'store_url',
        'status',
        'last_synced_at',
        'last_sync_status',
        'sync_frequency',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'last_synced_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function syncLogs(): HasMany
    {
        return $this->hasMany(AccountsSalesChannelSyncLog::class, 'integration_id');
    }
}
