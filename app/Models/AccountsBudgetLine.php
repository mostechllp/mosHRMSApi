<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsBudgetLine extends Model
{
    use HasFactory;

    protected $table = 'accounts_budget_lines';

    protected $fillable = [
        'budget_id',
        'account_id',
        'account_name',
        'account_type',
        'account_category',
        'section_key',
        'period_amounts',
        'total_amount',
    ];

    protected $casts = [
        'period_amounts' => 'array',
        'total_amount'   => 'decimal:2',
    ];

    public function budget(): BelongsTo
    {
        return $this->belongsTo(AccountsBudget::class, 'budget_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(AccountsChartOfAccount::class, 'account_id');
    }
}
