<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountsBudget extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'accounts_budgets';

    protected $fillable = [
        'company_id',
        'name',
        'fiscal_year',
        'start_date',
        'end_date',
        'budget_period',
        'include_balance_sheet',
        'currency_code',
        'total_income',
        'total_expense',
        'net_profit_loss',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'start_date'            => 'date:Y-m-d',
        'end_date'              => 'date:Y-m-d',
        'include_balance_sheet' => 'boolean',
        'total_income'          => 'decimal:2',
        'total_expense'         => 'decimal:2',
        'net_profit_loss'       => 'decimal:2',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(AccountsBudgetLine::class, 'budget_id')->orderBy('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
