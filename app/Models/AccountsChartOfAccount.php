<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountsChartOfAccount extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'accounts_chart_of_accounts';

    protected $fillable = [
        'company_id',
        'account_name',
        'account_code',
        'account_type',
        'account_category',
        'parent_id',
        'description',
        'currency',
        'balance',
        'watchlist',
        'is_system',
        'status',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'balance'   => 'decimal:2',
        'watchlist' => 'boolean',
        'is_system' => 'boolean',
    ];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }
}
