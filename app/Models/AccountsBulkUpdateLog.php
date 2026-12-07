<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountsBulkUpdateLog extends Model
{
    use HasFactory;

    protected $table = 'accounts_bulk_update_logs';

    protected $fillable = [
        'company_id',
        'source_account_id',
        'source_account_name',
        'destination_account_id',
        'destination_account_name',
        'filters',
        'affected_count',
        'total_amount',
        'status',
        'performed_by',
    ];

    protected $casts = [
        'filters'        => 'array',
        'affected_count' => 'integer',
        'total_amount'   => 'decimal:2',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(AccountsBulkUpdateLogItem::class, 'bulk_update_log_id')->orderBy('id');
    }

    public function sourceAccount(): BelongsTo
    {
        return $this->belongsTo(AccountsChartOfAccount::class, 'source_account_id');
    }

    public function destinationAccount(): BelongsTo
    {
        return $this->belongsTo(AccountsChartOfAccount::class, 'destination_account_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by');
    }
}
