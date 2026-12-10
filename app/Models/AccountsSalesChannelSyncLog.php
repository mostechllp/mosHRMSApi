<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsSalesChannelSyncLog extends Model
{
    use HasFactory;

    protected $table = 'accounts_sales_channel_sync_logs';

    protected $fillable = [
        'company_id',
        'integration_id',
        'sync_started_at',
        'sync_completed_at',
        'sync_type',
        'status',
        'orders_synced',
        'invoices_synced',
        'items_synced',
        'customers_synced',
        'failed_count',
        'error_message',
    ];

    protected $casts = [
        'sync_started_at'   => 'datetime',
        'sync_completed_at' => 'datetime',
        'orders_synced'     => 'integer',
        'invoices_synced'   => 'integer',
        'items_synced'      => 'integer',
        'customers_synced'  => 'integer',
        'failed_count'      => 'integer',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(AccountsSalesChannelIntegration::class, 'integration_id');
    }
}
